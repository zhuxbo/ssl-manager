<?php

declare(strict_types=1);

/*
 * mutation 专用：在 mutant 子进程之间复用已验证干净的测试库，省掉每个子进程的
 * migrate:fresh（约 70 张表的 DROP/CREATE，是 mutation 期间 MySQL 的主要开销）。
 *
 * 两种用法：
 *   1. `php scripts/mutation-db-reuse.php reference <phpunit.xml>`：由 scripts/test-mutate.sh
 *      在 Pest 之前调用。用真实 Laravel 应用、phpunit.xml 的 env 和 RefreshDatabase 相同的
 *      migrate:fresh 参数在随机参考库中迁移两次；两次指纹一致才启用复用并写出参考指纹。
 *   2. 作为正式 mutation 配置的 PHPUnit bootstrap：只在 Pest mutant 子进程
 *      （PEST_MUTATION_TESTING）里检查本进程独占的 `<DB_DATABASE>_test_<TEST_TOKEN>`。
 *      表集合、表结构、精确行数、CHECKSUM TABLE、AUTO_INCREMENT 与参考完全一致时，标记
 *      RefreshDatabaseState::$migrated 跳过 migrate:fresh；仅 AUTO_INCREMENT 漂移（回滚
 *      不回收自增值）时先重置并 ANALYZE，再完整复核。其余任何差异、残留数据或异常都不
 *      复用，交给 RefreshDatabase 照常 migrate:fresh。
 *
 * 同一 TEST_TOKEN 的进程由 Pest 串行复用槽位，测试库不会被并发进程共享。每个子进程都追加
 * 一条决策记录；test-mutate.sh 汇总为 MUTATION_DB_REUSE 标记，编排器要求记录数等于实际
 * 启动的 mutant 数，缺失即视为跳过检查并拒绝本轮证据。
 */

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/../vendor/autoload.php';

const MUTATION_DB_REUSE_REFERENCE = 'reference.json';
const MUTATION_DB_REUSE_DECISIONS = 'decisions.log';

/**
 * @return array{tables: array<string, string>, auto_increment: array<string, int|null>, counts: array<string, int>, checksums: array<string, string>, objects: string}
 */
function mutationDbFingerprint(PDO $pdo, string $database): array
{
    $pdo->exec('SET SESSION information_schema_stats_expiry = 0');
    $quoted = '`'.str_replace('`', '``', $database).'`';
    $normalize = static fn (string $sql): string => str_replace([$quoted.'.', $database], ['', '<db>'], $sql);

    $statement = $pdo->prepare(
        'SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION, AUTO_INCREMENT, CREATE_OPTIONS '
        .'FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME'
    );
    $statement->execute([$database]);
    // 有自增列但计数器尚未初始化的空表，information_schema 报 NULL；初始化后报 1。
    // 两者下一次插入都取 1，按 1 归一，避免把同一状态误判为漂移。无自增列的表保持 NULL。
    $columns = $pdo->prepare(
        "SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND EXTRA LIKE '%auto_increment%'"
    );
    $columns->execute([$database]);
    $hasAutoIncrement = array_flip(array_map('strval', $columns->fetchAll(PDO::FETCH_COLUMN)));
    $tables = [];
    $autoIncrement = [];
    $baseTables = [];
    foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$name, $type, $engine, $collation, $increment, $options]) {
        $name = (string) $name;
        $isView = $type === 'VIEW';
        $create = $pdo->query(($isView ? 'SHOW CREATE VIEW ' : 'SHOW CREATE TABLE ').$quoted.'.`'.str_replace('`', '``', $name).'`')
            ->fetch(PDO::FETCH_NUM)[1];
        $create = (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $create);
        $create = (string) preg_replace('/ DEFINER=`[^`]*`@`[^`]*`/', '', $create);
        $tables[$name] = sha1(implode("\0", [$type, $engine, $collation, $options, $normalize($create)]));
        if (! $isView) {
            $baseTables[] = $name;
            $autoIncrement[$name] = isset($hasAutoIncrement[$name])
                ? ($increment === null ? 1 : (int) $increment)
                : null;
        }
    }

    $counts = [];
    $checksums = [];
    foreach (array_chunk($baseTables, 50) as $chunk) {
        $union = implode(' UNION ALL ', array_map(
            static fn (string $table): string => 'SELECT '.$pdo->quote($table).', COUNT(*) FROM '.$quoted.'.`'.str_replace('`', '``', $table).'`',
            $chunk,
        ));
        foreach ($pdo->query($union)->fetchAll(PDO::FETCH_NUM) as [$table, $count]) {
            $counts[(string) $table] = (int) $count;
        }
        $list = implode(', ', array_map(
            static fn (string $table): string => $quoted.'.`'.str_replace('`', '``', $table).'`',
            $chunk,
        ));
        foreach ($pdo->query('CHECKSUM TABLE '.$list)->fetchAll(PDO::FETCH_NUM) as [$table, $checksum]) {
            $checksums[substr((string) $table, strlen($database) + 1)] = (string) $checksum;
        }
    }

    $objects = [];
    foreach ([
        'SELECT TRIGGER_NAME, EVENT_MANIPULATION, EVENT_OBJECT_TABLE, ACTION_TIMING, ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = ? ORDER BY TRIGGER_NAME',
        'SELECT ROUTINE_NAME, ROUTINE_TYPE, ROUTINE_DEFINITION FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY ROUTINE_NAME',
        'SELECT EVENT_NAME, EVENT_DEFINITION, STATUS FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY EVENT_NAME',
    ] as $sql) {
        $statement = $pdo->prepare($sql);
        $statement->execute([$database]);
        $objects[] = $normalize(json_encode($statement->fetchAll(PDO::FETCH_NUM), JSON_THROW_ON_ERROR));
    }

    return [
        'tables' => $tables,
        'auto_increment' => $autoIncrement,
        'counts' => $counts,
        'checksums' => $checksums,
        'objects' => sha1(implode("\0", $objects)),
    ];
}

/**
 * @param  array<string, mixed>  $reference
 * @param  array<string, mixed>  $current
 * @return list<string>
 */
function mutationDbDifferences(array $reference, array $current): array
{
    $differences = [];
    foreach (['tables', 'objects', 'counts', 'checksums', 'auto_increment'] as $key) {
        if (($reference[$key] ?? null) !== ($current[$key] ?? null)) {
            $differences[] = $key;
        }
    }

    return $differences;
}

function mutationDbPdo(?string $database = null): PDO
{
    $dsn = sprintf(
        'mysql:host=%s;port=%s;charset=utf8mb4%s',
        (string) getenv('DB_HOST'),
        getenv('DB_PORT') ?: '3306',
        $database === null ? '' : ';dbname='.$database,
    );

    return new PDO($dsn, (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
    ]);
}

function mutationDbApplyPhpunitEnv(string $phpunitConfig): void
{
    $xml = simplexml_load_file($phpunitConfig);
    if ($xml === false) {
        throw new RuntimeException("无法读取 {$phpunitConfig}");
    }
    foreach ($xml->xpath('/phpunit/php/env') ?: [] as $env) {
        $name = (string) $env['name'];
        $value = (string) $env['value'];
        if ((string) $env['force'] === 'true' || getenv($name) === false) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }
}

function mutationDbReference(string $directory, string $phpunitConfig): int
{
    mutationDbApplyPhpunitEnv($phpunitConfig);
    $app = require __DIR__.'/../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    $connection = (string) config('database.default');
    $original = (string) config("database.connections.{$connection}.database");
    if (! str_contains($original, '_test')) {
        throw new RuntimeException("测试库名 {$original} 不含 _test");
    }
    $reference = $original.'_ref_'.bin2hex(random_bytes(4));
    Schema::createDatabase($reference);
    $state = ['enabled' => false, 'reason' => 'unverified'];
    try {
        config()->set("database.connections.{$connection}.database", $reference);
        DB::purge($connection);
        $options = ['--force' => true, '--drop-views' => false, '--drop-types' => false, '--seed' => false];
        $fingerprints = [];
        foreach ([1, 2] as $attempt) {
            if (Artisan::call('migrate:fresh', $options) !== 0) {
                throw new RuntimeException("参考库 migrate:fresh 第 {$attempt} 次失败");
            }
            $fingerprints[] = mutationDbFingerprint(DB::connection($connection)->getPdo(), $reference);
        }
        $differences = mutationDbDifferences($fingerprints[0], $fingerprints[1]);
        $state = $differences === []
            ? ['enabled' => true, 'reason' => 'verified', 'fingerprint' => $fingerprints[1]]
            : ['enabled' => false, 'reason' => 'nondeterministic:'.implode(',', $differences)];
    } finally {
        config()->set("database.connections.{$connection}.database", $original);
        DB::purge($connection);
        Schema::dropDatabaseIfExists($reference);
    }

    file_put_contents($directory.'/'.MUTATION_DB_REUSE_REFERENCE, json_encode($state, JSON_THROW_ON_ERROR));
    fwrite(STDOUT, sprintf("mutation 测试库复用参考：enabled=%d reason=%s\n", $state['enabled'] ? 1 : 0, $state['reason']));

    return 0;
}

function mutationDbSummary(string $directory): int
{
    $reference = json_decode((string) @file_get_contents($directory.'/'.MUTATION_DB_REUSE_REFERENCE), true);
    $enabled = is_array($reference) && ($reference['enabled'] ?? false) === true;
    $checked = $reused = $fresh = $errors = $resets = 0;
    $milliseconds = 0.0;
    $reasons = [];
    foreach (file($directory.'/'.MUTATION_DB_REUSE_DECISIONS, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $record = json_decode($line, true);
        if (! is_array($record)) {
            $errors++;

            continue;
        }
        $checked++;
        $record['decision'] === 'reused' ? $reused++ : $fresh++;
        $errors += (int) $record['error'];
        $resets += (int) $record['reset'];
        $milliseconds += (float) $record['ms'];
        $reason = (string) $record['reason'].(isset($record['detail']) ? ' '.$record['detail'] : '');
        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
    }
    ksort($reasons);
    fwrite(STDOUT, sprintf(
        "\nMUTATION_DB_REUSE enabled=%d checked=%d reused=%d fresh=%d errors=%d reset=%d check_ms=%.1f\n",
        $enabled ? 1 : 0,
        $checked,
        $reused,
        $fresh,
        $errors,
        $resets,
        $checked > 0 ? $milliseconds / $checked : 0,
    ));
    fwrite(STDOUT, 'MUTATION_DB_REUSE_REASONS '.json_encode($reasons, JSON_UNESCAPED_UNICODE)."\n");

    return 0;
}

function mutationDbBootstrap(): void
{
    $directory = getenv('MUTATE_DB_REUSE_DIR');
    if (getenv('PEST_MUTATION_TESTING') === false || $directory === false || $directory === '') {
        return;
    }

    $started = hrtime(true);
    $record = ['pid' => getmypid(), 'token' => null, 'decision' => 'fresh', 'reason' => '', 'reset' => 0, 'error' => 0];
    try {
        $reference = json_decode((string) file_get_contents($directory.'/'.MUTATION_DB_REUSE_REFERENCE), true, 512, JSON_THROW_ON_ERROR);
        $token = $_SERVER['TEST_TOKEN'] ?? getenv('TEST_TOKEN');
        $record['token'] = $token;
        if (($reference['enabled'] ?? false) !== true) {
            $record['reason'] = 'disabled';
        } elseif (empty($_SERVER['LARAVEL_PARALLEL_TESTING']) || ! is_string($token) || preg_match('/^\d+$/', $token) !== 1) {
            $record['reason'] = 'not-parallel';
        } else {
            $database = getenv('DB_DATABASE').'_test_'.$token;
            $pdo = mutationDbPdo();
            $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $exists->execute([$database]);
            if ((int) $exists->fetchColumn() !== 1) {
                $record['reason'] = 'missing';
            } else {
                $expected = $reference['fingerprint'];
                $current = mutationDbFingerprint($pdo, $database);
                $differences = mutationDbDifferences($expected, $current);
                if ($differences === ['auto_increment']) {
                    // 事务回滚不回收自增值：数据与结构已一致时只把计数器恢复到迁移后状态。
                    $quoted = '`'.str_replace('`', '``', $database).'`';
                    foreach ($expected['auto_increment'] as $table => $value) {
                        if ($value !== null && ($current['auto_increment'][$table] ?? null) !== $value) {
                            $target = $quoted.'.`'.str_replace('`', '``', (string) $table).'`';
                            $pdo->exec("ALTER TABLE {$target} AUTO_INCREMENT = ".(int) $value);
                            $pdo->query("ANALYZE TABLE {$target}")->fetchAll();
                            $record['reset']++;
                        }
                    }
                    $current = mutationDbFingerprint($pdo, $database);
                    $differences = mutationDbDifferences($expected, $current);
                    if ($differences === ['auto_increment']) {
                        $detail = [];
                        foreach ($expected['auto_increment'] as $table => $value) {
                            if (($current['auto_increment'][$table] ?? null) !== $value) {
                                $detail[] = $table.'='.var_export($value, true).'/'.var_export($current['auto_increment'][$table] ?? null, true);
                            }
                        }
                        $record['detail'] = implode(' ', array_slice($detail, 0, 4));
                    }
                }
                if ($differences === []) {
                    RefreshDatabaseState::$migrated = true;
                    $record['decision'] = 'reused';
                    $record['reason'] = 'verified';
                } else {
                    $record['reason'] = 'mismatch:'.implode(',', $differences);
                }
            }
        }
    } catch (Throwable $exception) {
        RefreshDatabaseState::$migrated = false;
        $record['decision'] = 'fresh';
        $record['reason'] = 'error:'.$exception::class;
        $record['error'] = 1;
    }
    $record['ms'] = round((hrtime(true) - $started) / 1e6, 1);
    file_put_contents(
        $directory.'/'.MUTATION_DB_REUSE_DECISIONS,
        json_encode($record, JSON_THROW_ON_ERROR)."\n",
        FILE_APPEND | LOCK_EX,
    );
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $command = $argv[1] ?? '';
    $directory = (string) getenv('MUTATE_DB_REUSE_DIR');
    if ($directory === '' || ! is_dir($directory)) {
        fwrite(STDERR, "MUTATE_DB_REUSE_DIR 必须指向已存在的目录\n");
        exit(2);
    }
    try {
        exit(match ($command) {
            'reference' => mutationDbReference($directory, $argv[2] ?? 'phpunit.xml'),
            'summary' => mutationDbSummary($directory),
            default => throw new InvalidArgumentException('用法: reference <phpunit.xml> | summary'),
        });
    } catch (Throwable $exception) {
        fwrite(STDERR, 'mutation 测试库复用参考构建失败：'.$exception->getMessage()."\n");
        // 参考失败只关闭复用（全部子进程照常 migrate:fresh），不影响 mutation 本身。
        file_put_contents($directory.'/'.MUTATION_DB_REUSE_REFERENCE, json_encode(['enabled' => false, 'reason' => 'reference-error'], JSON_THROW_ON_ERROR));
        exit(0);
    }
}

mutationDbBootstrap();
