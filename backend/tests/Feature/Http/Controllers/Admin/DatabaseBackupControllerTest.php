<?php

use App\Jobs\CreateBackupJob;
use App\Jobs\PrepareCosRestoreJob;
use App\Jobs\RestoreBackupJob;
use App\Models\Admin;
use App\Models\AdminLog;
use App\Services\Backup\BackupService;
use App\Services\Backup\CosBackupUploader;
use App\Services\Backup\CosCrc64;
use App\Services\Backup\CosRestorePreparation;
use App\Services\Backup\Restore\RestorePreflight;
use App\Services\Backup\Restore\RestoreRequest;
use App\Services\Binary\BinaryLocator;
use App\Services\Binary\Exceptions\BinaryNotFoundException;
use Aws\S3\S3Client;
use Carbon\Carbon;
use Dotenv\Dotenv;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Tests\Traits\ActsAsAdmin;

uses(ActsAsAdmin::class);
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = Admin::factory()->create();

    // 独立目录避免测试互相污染
    $this->testDir = storage_path('databak_test_'.uniqid());
    mkdir($this->testDir, 0755, true);

    // 劫持 BackupService basePath
    $this->service = new class($this->testDir) extends BackupService
    {
        public function __construct(private string $dir) {}

        public function basePath(): string
        {
            return $this->dir;
        }
    };
    $this->app->instance(BackupService::class, $this->service);
});

afterEach(function () {
    if (isset($this->testDir) && is_dir($this->testDir)) {
        array_map('unlink', glob($this->testDir.'/*') ?: []);
        rmdir($this->testDir);
    }
});

function createFakeBackup(string $dir, string $id, bool $withSchema = true): void
{
    $sql = $dir.'/'.$id.'.sql.gz';
    $gz = gzopen($sql, 'wb');
    gzwrite($gz, "-- fake\n");
    gzclose($gz);

    if ($withSchema) {
        file_put_contents($dir.'/'.$id.'.schema.json', json_encode(['tables' => []]));
    }
}

function fakeMysqlToolchainBinary(string $tool): string
{
    $path = sys_get_temp_dir().'/fake_'.$tool.'_'.uniqid().'.sh';
    if ($tool === 'gzip') {
        $output = 'gzip 1.12';
    } else {
        $version = (string) DB::selectOne('SELECT VERSION() AS version')->version;
        preg_match('/(\d+\.\d+)/', $version, $matches);
        $output = "$tool  Ver {$matches[1]}.99 for Linux on x86_64 (MySQL Community Server - GPL)";
    }
    file_put_contents($path, "#!/bin/sh\nprintf '%s\\n' ".escapeshellarg($output)."\n");
    chmod($path, 0700);
    register_shutdown_function(static fn () => @unlink($path));

    return $path;
}

test('列表返回所有备份及配套 schema 标记', function () {
    createFakeBackup($this->testDir, 'backup_20260424_120000', true);
    createFakeBackup($this->testDir, 'pre_restore_20260424_130000', false);

    $resp = $this->actingAsAdmin($this->admin)->getJson('/api/admin/database/backups');

    $resp->assertOk();
    $data = $resp->json('data');
    expect($data['total'])->toBe(2);

    $byId = collect($data['items'])->keyBy('id');
    expect($byId['backup_20260424_120000']['has_schema'])->toBeTrue()
        ->and($byId['backup_20260424_120000']['prefix'])->toBe('backup')
        ->and($byId['pre_restore_20260424_130000']['has_schema'])->toBeFalse()
        ->and($byId['pre_restore_20260424_130000']['prefix'])->toBe('pre_restore');
});

test('COS 列表分页读取配置前缀，按同一目录配对 Schema', function () {
    app()->useEnvironmentPath($this->testDir)->loadEnvironmentFrom('backup.env');
    $path = app()->environmentFilePath();
    file_put_contents($path, implode("\n", [
        'DB_BACKUP_COS_ENABLED=false',
        'DB_BACKUP_COS_REGION=ap-guangzhou',
        'DB_BACKUP_COS_BUCKET=archive-1250000000',
        'DB_BACKUP_COS_PREFIX=备份',
        'DB_BACKUP_COS_SECRET_ID=sampleid',
        'DB_BACKUP_COS_SECRET_KEY=samplekey',
    ]));
    $queries = [];
    $denied = false;
    $id = 'backup_20260424_120000';
    $stem = "备份/$id-0123456789abcdef/$id";
    app()->bind(S3Client::class, function ($app, array $parameters) use (&$queries, &$denied, $id, $stem): S3Client {
        return new S3Client($parameters['args'] + [
            'http_handler' => function (RequestInterface $request) use (&$queries, &$denied, $id, $stem) {
                parse_str($request->getUri()->getQuery(), $query);
                $queries[] = [$request->getMethod(), $request->getUri()->getHost(), $query];
                if ($denied) {
                    return Create::rejectionFor([
                        'response' => new Response(403, [], '<Error><Code>AccessDenied</Code><Message>内部错误正文</Message></Error>'),
                        'exception' => new RuntimeException('内部连接详情'),
                    ]);
                }

                $object = static function (string $key, int $size): string {
                    $key = rawurlencode($key);

                    return "<Contents><Key>$key</Key><LastModified>2026-04-24T12:01:02Z</LastModified><Size>$size</Size></Contents>";
                };
                $contents = isset($query['marker'])
                    ? '<IsTruncated>false</IsTruncated>'
                        .$object("$stem.sql.gz", 4096)
                        .$object("备份/$id.sql.gz", 1024)
                        .$object("其它/$id.sql.gz", 512)
                        .$object('备份/backup_20260424_130000.schema.json', 8)
                    : '<IsTruncated>true</IsTruncated><NextMarker>'.rawurlencode("$stem.schema.json").'</NextMarker>'
                        .$object("$stem.schema.json", 128);

                return new Response(200, ['Content-Type' => 'application/xml'], '<ListBucketResult><EncodingType>url</EncodingType>'.$contents.'</ListBucketResult>');
            },
        ]);
    });

    $url = '/api/admin/database/backups/cos';
    $this->actingAsAdmin($this->admin);
    $response = $this->getJson($url)->assertJsonPath('data.total', 2);
    $items = collect($response->json('data.items'))->keyBy('path');
    expect($items["$stem.sql.gz"]['filename'])->toBe("$id.sql.gz")
        ->and($items["$stem.sql.gz"]['has_schema'])->toBeTrue()
        ->and($items["$stem.sql.gz"]['schema_size'])->toBe(128)
        ->and($items["备份/$id.sql.gz"]['has_schema'])->toBeFalse()
        ->and($items["$stem.sql.gz"]['id'])->not->toBe($items["备份/$id.sql.gz"]['id'])
        ->and($queries)->toHaveCount(2)
        ->and($queries[0][0])->toBe('GET')
        ->and($queries[0][1])->toBe('archive-1250000000.cos.ap-guangzhou.myqcloud.com')
        ->and($queries[0][2]['prefix'])->toBe('备份/')
        ->and($queries[1][2]['marker'])->toBe("$stem.schema.json");

    $denied = true;
    $this->getJson($url)->assertJsonPath('code', 0)
        ->assertJsonPath('msg', '无法列出 COS 备份，请检查密钥及 cos:GetBucket 权限')
        ->assertDontSee('内部错误正文');
    file_put_contents($path, 'DB_BACKUP_COS_ENABLED=false');
    $this->getJson($url)->assertJsonPath('data.total', 0);
    expect($queries)->toHaveCount(3);
});

test('管理员可保存备份设置，保留其它 env 配置和已有密钥', function () {
    app()->useEnvironmentPath($this->testDir)->loadEnvironmentFrom('backup.env');
    $path = app()->environmentFilePath();
    $unrelated = "OTHER=\"line1\r\nDB_BACKUP_KEEP_DAYS=818\r\nline3\"\r\n# 保留注释\r\n";
    $bom = "\xEF\xBB\xBF";
    file_put_contents($path, $bom.$unrelated."DB_BACKUP_KEEP_DAYS=7\r\nexport DB_BACKUP_KEEP_DAYS = 9\r\n");
    $url = '/api/admin/database/backup-settings';
    $this->actingAsAdmin($this->admin);

    $prefix = '备份/环境-$${OTHER}-"A"';
    $this->patchJson($url, [
        'keep_days' => 21,
        'min_keep' => 2,
        'cos_keep_days' => 25,
        'cos_min_keep' => 4,
        'cos_keep_local' => false,
        'cos_enabled' => true,
        'cos_region' => 'ap-guangzhou',
        'cos_bucket' => 'archive-1250000000',
        'cos_prefix' => $prefix,
        'cos_secret_id' => 'sampleid',
        'cos_secret_key' => 'samplekey',
    ])->assertJsonPath('code', 1);
    $this->patchJson($url, ['cos_secret_id' => '', 'cos_secret_key' => '', 'keep_days' => 15, 'APP_KEY' => 'ignored'])
        ->assertJsonPath('code', 1);
    $saved = file_get_contents($path);
    foreach ([
        'cos_bucket' => null, 'cos_prefix' => ' / / ', 'cos_region' => '',
        'keep_days' => null, 'min_keep' => -1, 'cos_min_keep' => -1, 'cos_enabled' => 'yes',
        'cos_secret_id' => 'invalid id', 'cos_secret_key' => 'invalid key',
    ] as $field => $value) {
        $this->patchJson($url, [$field => $value])->assertJsonPath('code', 0)
            ->assertJsonStructure(['errors' => [$field]]);
    }
    expect(file_get_contents($path))->toBe($saved);

    $this->getJson($url)->assertJsonPath('data.cos_enabled', true)
        ->assertJsonPath('data.keep_days', 15)
        ->assertJsonPath('data.min_keep', 2)
        ->assertJsonPath('data.cos_keep_days', 25)
        ->assertJsonPath('data.cos_min_keep', 4)
        ->assertJsonPath('data.cos_keep_local', false)
        ->assertJsonPath('data.cos_prefix', $prefix)
        ->assertJsonPath('data.cos_configured', true)
        ->assertJsonMissingPath('data.cos_secret_id')
        ->assertJsonMissingPath('data.cos_secret_key');

    $content = file_get_contents($path);
    $env = Dotenv::parse(substr($content, strlen($bom)));
    expect($content)->toStartWith($bom.$unrelated)->not->toContain('export DB_BACKUP_KEEP_DAYS', 'ignored')
        ->and($env['DB_BACKUP_COS_SECRET_ID'])->toBe('sampleid')
        ->and($env['DB_BACKUP_COS_SECRET_KEY'])->toBe('samplekey')
        ->and(fileperms($path) & 0777)->toBe(0600);
    $audit = AdminLog::query()->where('url', 'like', '%/database/backup-settings')->pluck('params')->toJson();
    expect($audit)->toContain('******')->not->toContain('sampleid', 'samplekey');
});

test('从 COS 准备恢复副本并仅删除选定的云端对象', function () {
    app()->useEnvironmentPath($this->testDir)->loadEnvironmentFrom('backup.env');
    $env = implode("\n", [
        'DB_BACKUP_COS_ENABLED=true', 'DB_BACKUP_COS_REGION=ap-guangzhou', 'DB_BACKUP_COS_BUCKET=archive-1250000000',
        'DB_BACKUP_COS_PREFIX=archive', 'DB_BACKUP_COS_SECRET_ID=sampleid', 'DB_BACKUP_COS_SECRET_KEY=samplekey',
    ]);
    file_put_contents(app()->environmentFilePath(), $env);

    $name = 'backup_20260424_120000';
    $key = "archive/$name-0123456789abcdef/$name.sql.gz";
    $schemaKey = substr($key, 0, -strlen('.sql.gz')).'.schema.json';
    $cloudId = 'cos:'.hash('sha256', "ap-guangzhou\0archive-1250000000\0".$key);
    $base = '/api/admin/database/backups/cos/'.rawurlencode($cloudId);
    $this->actingAsAdmin($this->admin);
    config(['queue.default' => 'database']);
    Queue::fake();
    createFakeBackup($this->testDir, $name);
    $remoteSql = gzencode("-- 云端副本\n");
    $requests = [];
    $schemaDeleteStatus = 204;
    $downloadBody = $remoteSql;
    app()->bind(S3Client::class, function ($app, array $parameters) use (&$requests, &$schemaDeleteStatus, &$downloadBody, $schemaKey): S3Client {
        return new S3Client($parameters['args'] + [
            'http_handler' => function (RequestInterface $request, array $options) use (&$requests, &$schemaDeleteStatus, &$downloadBody, $schemaKey): Response {
                $method = $request->getMethod();
                $key = ltrim($request->getUri()->getPath(), '/');
                $requests[] = [$method, $key];
                if ($method === 'DELETE') {
                    return new Response($key === $schemaKey ? $schemaDeleteStatus : 204);
                }

                $body = $key === $schemaKey ? '{"tables":[]}' : $downloadBody;
                file_put_contents($options['sink'], $body);

                return new Response(200, ['Content-Length' => strlen($body)], $body);
            },
        ]);
    });

    $prepare = function () use ($base, $key): array {
        $response = $this->postJson($base.'/prepare-restore', ['path' => $key])->assertJsonPath('code', 1);
        $token = $response->json('data.token');
        $job = Queue::pushed(PrepareCosRestoreJob::class, fn (PrepareCosRestoreJob $job) => $job->token === $token)->sole();
        $this->getJson('/api/admin/database/jobs/'.$token)->assertJsonPath('data.progress.status', 'queued');
        $job->handle(app(CosRestorePreparation::class));

        return $this->getJson('/api/admin/database/jobs/'.$token)->json('data.progress');
    };
    $firstToken = $this->postJson($base.'/prepare-restore', ['path' => $key])->assertJsonPath('code', 1)->json('data.token');
    $this->postJson($base.'/prepare-restore', ['path' => $schemaKey])
        ->assertJsonPath('code', 0)
        ->assertJsonPath('msg', 'COS 备份位置已变更，请刷新列表')
        ->assertJsonMissingPath('data.token');
    $schemaId = 'cos:'.hash('sha256', "ap-guangzhou\0archive-1250000000\0".$schemaKey);
    $this->postJson('/api/admin/database/backups/cos/'.rawurlencode($schemaId).'/prepare-restore', ['path' => $schemaKey])
        ->assertJsonPath('code', 0)
        ->assertJsonPath('msg', 'COS 备份对象无效，请刷新列表');
    file_put_contents(app()->environmentFilePath(), 'DB_BACKUP_COS_ENABLED=true');
    $this->postJson($base.'/prepare-restore', ['path' => $key])
        ->assertJsonPath('code', 0)
        ->assertJsonPath('msg', '请检查备份设置');
    Queue::assertPushed(PrepareCosRestoreJob::class, 1);
    expect($requests)->toBe([]);
    file_put_contents(app()->environmentFilePath(), $env);

    Queue::pushed(PrepareCosRestoreJob::class, fn (PrepareCosRestoreJob $job) => $job->token === $firstToken)
        ->sole()->handle(app(CosRestorePreparation::class));
    $localId = $this->getJson('/api/admin/database/jobs/'.$firstToken)
        ->assertJsonPath('data.progress.status', 'completed')->json('data.progress.backup_id');
    expect($localId)->toStartWith('backup_cos_')
        ->and(file_get_contents($this->testDir.'/'.$localId.'.sql.gz'))->toBe($remoteSql)
        ->and(gzdecode(file_get_contents($this->testDir.'/'.$name.'.sql.gz')))->toBe("-- fake\n")
        ->and(glob($this->testDir.'/.cos-restore-*'))->toBe([]);
    Queue::assertNotPushed(RestoreBackupJob::class);
    expect($prepare()['backup_id'])->toBe($localId);
    $downloadBody = '损坏的压缩文件';
    expect($prepare()['status'])->toBe('failed');
    expect(glob($this->testDir.'/.cos-restore-*'))->toBe([])
        ->and(glob($this->testDir.'/backup_cos_*.sql.gz'))->toHaveCount(1);

    $preflight = new Task11RestorePreflightFake;
    app()->instance(RestorePreflight::class, $preflight);
    $this->getJson("/api/admin/database/backups/$localId/restore-preflight")
        ->assertJsonPath('data.artifact.id', $localId);
    $this->postJson("/api/admin/database/backups/$localId/restore", ['allow_schema_difference' => false])
        ->assertJsonPath('code', 1);
    Queue::assertPushed(RestoreBackupJob::class, fn (RestoreBackupJob $job) => $job->backupId === $localId);
    expect(array_column($preflight->requests, 'backupId'))->toBe([$localId, $localId]);

    $this->deleteJson($base, ['path' => $key])->assertJsonPath('code', 1);
    expect(array_slice($requests, -2))->toBe([['DELETE', $key], ['DELETE', $schemaKey]]);
    $schemaDeleteStatus = 403;
    $this->deleteJson($base, ['path' => $key])->assertJsonPath('code', 0)
        ->assertJsonPath('msg', 'COS 已删除 SQL 备份，Schema 删除未获确认，请重试');
    $count = count($requests);
    $this->deleteJson($base, ['path' => str_replace('archive/', 'elsewhere/', $key)])->assertJsonPath('code', 0);
    file_put_contents(app()->environmentFilePath(), str_replace('archive-1250000000', 'other-1250000000', $env));
    $this->deleteJson($base, ['path' => $key])->assertJsonPath('code', 0);
    expect($requests)->toHaveCount($count)
        ->and(is_file($this->testDir.'/'.$name.'.sql.gz'))->toBeTrue()
        ->and(is_file($this->testDir.'/'.$localId.'.sql.gz'))->toBeTrue();
});

test('保存前使用表单配置测试 COS，沿用空白密钥且不写入 env', function () {
    app()->useEnvironmentPath($this->testDir)->loadEnvironmentFrom('backup.env');
    $path = app()->environmentFilePath();
    $saved = "DB_BACKUP_COS_ENABLED=false\nDB_BACKUP_COS_SECRET_ID=savedid\nDB_BACKUP_COS_SECRET_KEY=savedkey\n";
    file_put_contents($path, $saved);
    $calls = [];
    $status = 200;
    $listStatus = 200;
    app()->bind(S3Client::class, function ($app, array $parameters) use (&$calls, &$status, &$listStatus): S3Client {
        return new S3Client($parameters['args'] + [
            'http_handler' => function (RequestInterface $request) use (&$calls, &$status, &$listStatus): Response {
                $calls[] = [$request->getMethod(), (string) $request->getUri(), $request->getHeaderLine('Authorization')];
                if ($request->getMethod() === 'GET') {
                    parse_str($request->getUri()->getQuery(), $query);
                    expect($query['max-keys'])->toBe('1')->and($query['prefix'])->toBe('draft/');

                    return $listStatus === 200
                        ? new Response(200, [], '<ListBucketResult><IsTruncated>false</IsTruncated></ListBucketResult>')
                        : new Response(403, [], '内部错误敏感信息');
                }

                return new Response($status, [], $status === 200 ? '' : '内部错误敏感信息');
            },
        ]);
    });

    $url = '/api/admin/database/backup-settings/test-connection';
    $this->actingAsAdmin($this->admin);
    $draft = ['cos_region' => 'ap-shanghai', 'cos_bucket' => 'draft-1250000000', 'cos_prefix' => 'draft', 'cos_secret_id' => 'draftid', 'cos_secret_key' => ''];
    $this->postJson($url, $draft)->assertJsonPath('code', 1);
    $listStatus = 403;
    $this->postJson($url, $draft + ['cos_keep_days' => 1])->assertJsonPath('code', 0)
        ->assertJsonPath('msg', '启用云端轮转需要 cos:GetBucket 权限')
        ->assertDontSee('内部错误敏感信息');
    $this->postJson($url, $draft + ['cos_keep_days' => 0])->assertJsonPath('code', 1);
    $status = 403;
    $this->postJson($url, $draft)->assertJsonPath('code', 0)
        ->assertJsonPath('msg', '腾讯云 COS 拒绝访问，请核对密钥和 cos:HeadBucket 权限')
        ->assertDontSee('内部错误敏感信息');
    $this->postJson($url, array_replace($draft, ['cos_region' => 'https://example.com']))
        ->assertJsonPath('code', 0)->assertJsonStructure(['errors' => ['cos_region']]);
    $this->postJson($url, array_replace($draft, ['cos_prefix' => '///']))
        ->assertJsonPath('code', 0)->assertJsonStructure(['errors' => ['cos_prefix']]);
    expect(array_column($calls, 0))->toBe(['HEAD', 'GET', 'HEAD', 'GET', 'HEAD', 'HEAD'])
        ->and($calls[0][0])->toBe('HEAD')
        ->and($calls[0][1])->toBe('https://draft-1250000000.cos.ap-shanghai.myqcloud.com/')
        ->and($calls[0][2])->toContain('Credential=draftid/')
        ->and(file_get_contents($path))->toBe($saved)
        ->and(AdminLog::query()->where('url', 'like', '%/test-connection')->pluck('params')->toJson())
        ->toContain('******')->not->toContain('draftid', 'savedkey');
});

test('备份保留设置的空值和非法值回到默认值，显式零仍生效', function () {
    app()->useEnvironmentPath($this->testDir)->loadEnvironmentFrom('backup.env');
    $path = app()->environmentFilePath();
    file_put_contents($path, "DB_BACKUP_KEEP_DAYS=\nDB_BACKUP_MIN_KEEP=oops\nDB_BACKUP_COS_KEEP_DAYS=-1\nDB_BACKUP_COS_MIN_KEEP=36501");
    $url = '/api/admin/database/backup-settings';
    $this->actingAsAdmin($this->admin)->getJson($url)
        ->assertJsonPath('data.keep_days', 30)->assertJsonPath('data.min_keep', 3)
        ->assertJsonPath('data.cos_keep_days', 30)->assertJsonPath('data.cos_min_keep', 3);
    file_put_contents($path, "DB_BACKUP_KEEP_DAYS=0\nDB_BACKUP_MIN_KEEP=0\nDB_BACKUP_COS_KEEP_DAYS=0\nDB_BACKUP_COS_MIN_KEEP=0");
    $this->getJson($url)->assertJsonPath('data.keep_days', 0)->assertJsonPath('data.min_keep', 0)
        ->assertJsonPath('data.cos_keep_days', 0)->assertJsonPath('data.cos_min_keep', 0);
});

test('store 入队 CreateBackupJob 并返回 token', function () {
    Queue::fake();

    // 检查器从 BinaryLocator 获取绝对路径，并在测试脚本上执行 --version。
    $mock = Mockery::mock(BinaryLocator::class);
    $mock->shouldReceive('mysqldump')->andReturn(fakeMysqlToolchainBinary('mysqldump'));
    $mock->shouldReceive('gzip')->andReturn(fakeMysqlToolchainBinary('gzip'));
    $this->app->instance(BinaryLocator::class, $mock);

    $resp = $this->actingAsAdmin($this->admin)->postJson('/api/admin/database/backups');

    $resp->assertOk();
    expect($resp->json('data.token'))->toBeString()
        ->and(strlen($resp->json('data.token')))->toBeGreaterThanOrEqual(32);

    Queue::assertPushed(CreateBackupJob::class);
});

test('未认证访问管理 API 返回 401', function () {
    $this->getJson('/api/admin/database/backups')->assertStatus(401);
});

test('恢复请求禁止旧 mode 且只接受布尔 Schema 确认', function () {
    createFakeBackup($this->testDir, 'backup_20260424_120000');

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/restore', ['mode' => 'full'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['mode', 'allow_schema_difference']);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/restore', [
            'allow_schema_difference' => 'yes',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['allow_schema_difference']);
});

test('恢复入队 RestoreBackupJob 并返回 token', function () {
    expectsBreakingChange('atomic-restore-2026-08: restore body removes mode and adds allow_schema_difference');
    Queue::fake();
    createFakeBackup($this->testDir, 'backup_20260424_120000');
    $preflight = new Task11RestorePreflightFake;
    $this->app->instance(RestorePreflight::class, $preflight);

    $resp = $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/restore', [
            'allow_schema_difference' => false,
        ]);

    $resp->assertOk();
    expect($resp->json('data.token'))->toBeString();
    Queue::assertPushed(RestoreBackupJob::class, function (RestoreBackupJob $job): bool {
        return $job->backupId === 'backup_20260424_120000'
            && $job->allowSchemaDifference === false
            && $job->actor === 'admin:'.$this->admin->id;
    });
    expect($preflight->requests)->toHaveCount(1)
        ->and($preflight->requests[0]->allowSchemaDifference)->toBeFalse();
});

test('恢复不存在的备份返回错误', function () {
    expectsBreakingChange('atomic-restore-2026-08: restore body removes mode and adds allow_schema_difference');
    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_19990101_000000/restore', [
            'allow_schema_difference' => false,
        ])
        ->assertOk()
        ->assertJson(['code' => 0]); // error() 在 ApiResponse 里返回 code=0
});

test('删除移除 sql.gz 与 schema.json', function () {
    createFakeBackup($this->testDir, 'backup_20260424_120000');

    expect(is_file($this->testDir.'/backup_20260424_120000.sql.gz'))->toBeTrue()
        ->and(is_file($this->testDir.'/backup_20260424_120000.schema.json'))->toBeTrue();

    $resp = $this->actingAsAdmin($this->admin)
        ->deleteJson('/api/admin/database/backups/backup_20260424_120000');

    $resp->assertOk();
    expect($resp->json('data.deleted'))->toBe(2);
    expect(is_file($this->testDir.'/backup_20260424_120000.sql.gz'))->toBeFalse()
        ->and(is_file($this->testDir.'/backup_20260424_120000.schema.json'))->toBeFalse();
});

test('下载 token 签发后可一次性消费', function () {
    Cache::flush();
    createFakeBackup($this->testDir, 'backup_20260424_120000');

    $resp = $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/download-token');

    $resp->assertOk();
    $token = $resp->json('data.token');
    expect($token)->toBeString()->and(strlen($token))->toBe(40);

    // 第一次下载成功
    $dl = $this->get('/api/admin/database/backups/download?token='.$token);
    $dl->assertOk();
    expect($dl->headers->get('Content-Disposition'))->toContain('backup_20260424_120000.sql.gz');

    // 第二次下载同 token 应 404（已核销）
    $this->get('/api/admin/database/backups/download?token='.$token)->assertNotFound();
});

test('COS 下载先核对本地副本，缺失或不匹配时后台准备', function () {
    app()->useEnvironmentPath($this->testDir)->loadEnvironmentFrom('backup.env');
    file_put_contents(app()->environmentFilePath(), implode("\n", [
        'DB_BACKUP_COS_ENABLED=true', 'DB_BACKUP_COS_REGION=ap-guangzhou', 'DB_BACKUP_COS_BUCKET=archive-1250000000',
        'DB_BACKUP_COS_PREFIX=archive', 'DB_BACKUP_COS_SECRET_ID=sampleid', 'DB_BACKUP_COS_SECRET_KEY=samplekey',
    ]));
    config(['queue.default' => 'database']);
    Queue::fake();
    $this->actingAsAdmin($this->admin);

    $name = 'backup_20260424_120000';
    $key = "archive/$name-0123456789abcdef/$name.sql.gz";
    $cloudId = 'cos:'.hash('sha256', "ap-guangzhou\0archive-1250000000\0".$key);
    $url = '/api/admin/database/backups/cos/'.rawurlencode($cloudId).'/download-token';
    $sql = $this->testDir.'/'.$name.'.sql.gz';
    $contents = gzencode("-- 备份 A\n");
    file_put_contents($sql, $contents);
    $crc = CosCrc64::file($sql);
    $downloadCrc = $crc;
    $requests = [];
    app()->bind(S3Client::class, function ($app, array $parameters) use (&$requests, $contents, $crc, &$downloadCrc): S3Client {
        return new S3Client($parameters['args'] + [
            'http_handler' => function (RequestInterface $request, array $options) use (&$requests, $contents, $crc, &$downloadCrc): Response {
                $method = $request->getMethod();
                $requests[] = $method;
                $headers = ['Content-Length' => (string) strlen($contents), 'x-amz-hash-crc64ecma' => $method === 'HEAD' ? $crc : $downloadCrc];
                if ($method === 'HEAD') {
                    return new Response(200, $headers);
                }
                if (str_ends_with($request->getUri()->getPath(), '.schema.json')) {
                    return new Response(404);
                }

                file_put_contents($options['sink'], $contents);

                return new Response(200, $headers, $contents);
            },
        ]);
    });

    $response = $this->postJson($url, ['path' => $key])->assertJsonPath('code', 1);
    $token = $response->json('data.token');
    expect($requests)->toBe(['HEAD']);
    Queue::assertNotPushed(PrepareCosRestoreJob::class);
    $download = $this->get('/api/admin/database/backups/download?token='.$token)->assertOk();
    expect($download->baseResponse->getFile()->getPathname())->toBe($sql);
    $this->get('/api/admin/database/backups/download?token='.$token)->assertNotFound();

    $different = gzencode("-- 备份 B\n");
    expect(strlen($different))->toBe(strlen($contents));
    file_put_contents($sql, $different);
    $response = $this->postJson($url, ['path' => $key])->assertJsonPath('code', 1);
    expect($requests)->toBe(['HEAD', 'HEAD']);
    $preparationToken = $response->json('data.preparation_token');
    $job = Queue::pushed(PrepareCosRestoreJob::class)->sole();
    expect($job->token)->toBe($preparationToken)->and($job->forDownload)->toBeTrue();
    $job->handle(app(CosRestorePreparation::class));
    $status = $this->getJson('/api/admin/database/jobs/'.$preparationToken)
        ->assertJsonPath('data.progress.status', 'completed');
    $localId = $status->json('data.progress.backup_id');
    expect($localId)->not->toBe($name);
    $localPath = $this->testDir.'/'.$localId.'.sql.gz';
    expect(file_get_contents($localPath))->toBe($contents)
        ->and(file_get_contents($sql))->toBe($different)
        ->and($requests)->toBe(['HEAD', 'HEAD', 'GET', 'GET']);

    $cached = $this->postJson($url, ['path' => $key])->assertJsonPath('code', 1);
    $download = $this->get('/api/admin/database/backups/download?token='.$cached->json('data.token'))->assertOk();
    expect($download->baseResponse->getFile()->getPathname())->toBe($localPath);
    Queue::assertPushed(PrepareCosRestoreJob::class, 1);

    // 位置无效时与恢复接口返回同样的提示，且不访问 COS、不入队。
    $requestCount = count($requests);
    $this->postJson($url, ['path' => "archive/$name-fedcba9876543210/$name.sql.gz"])
        ->assertJsonPath('code', 0)
        ->assertJsonPath('msg', 'COS 备份位置已变更，请刷新列表');
    expect($requests)->toHaveCount($requestCount);
    Queue::assertPushed(PrepareCosRestoreJob::class, 1);

    $downloadCrc = '0';
    expect(fn () => app(CosBackupUploader::class)->downloadBackup($cloudId, $key, $this->testDir, allowMissingSchema: true))
        ->toThrow(RuntimeException::class, 'COS 下载文件 CRC64 校验未通过');
});

test('非法/过期下载 token 返回 404', function () {
    Cache::flush();
    $this->get('/api/admin/database/backups/download?token=invalid_token')->assertNotFound();
    $this->get('/api/admin/database/backups/download?token='.str_repeat('a', 40))->assertNotFound();
});

test('jobStatus 无需管理员认证即可凭 token 返回脱敏进度', function () {
    Cache::flush();
    /** @var BackupService $svc */
    $svc = app(BackupService::class);
    $token = $svc->newJobToken();
    $svc->setJobProgress($token, [
        'status' => 'running',
        'stage' => 'import',
        'message' => 'password is database-secret',
        'error' => 'SQLSTATE[42000]: GRANT ALL ON *.* TO attacker',
        'admin_id' => $this->admin->id,
        'sql' => 'GRANT ALL ON *.* TO attacker',
        'password' => 'database-secret',
        'dump_path' => '/var/lib/mysql/backup.sql.gz',
        'output' => 'mysql --password=database-secret < /tmp/backup.sql',
        'mode' => 'full',
        'progress' => 45,
    ]);

    expect(AdminLog::count())->toBe(0);
    $response = $this->getJson('/api/admin/database/jobs/'.$token)
        ->assertOk()
        ->assertJsonPath('data.progress.status', 'running')
        ->assertJsonPath('data.progress.stage', 'import')
        ->assertJsonPath('data.progress.message', '正在导入备份')
        ->assertJsonPath('data.progress.progress', 45);

    expect($response->getContent())
        ->not->toContain('GRANT ALL')
        ->not->toContain('SQLSTATE')
        ->not->toContain('password is')
        ->not->toContain('database-secret')
        ->not->toContain('/var/lib/mysql')
        ->not->toContain('/tmp/backup.sql');
    expect($response->json('data.progress'))->not->toHaveKeys([
        'admin_id',
        'error',
        'sql',
        'password',
        'dump_path',
        'output',
        'mode',
    ]);
    expect(AdminLog::count())->toBe(0);
});

test('jobStatus 只保留原子恢复的固定阶段', function () {
    /** @var BackupService $svc */
    $svc = app(BackupService::class);
    $stages = [
        'preflight',
        'freeze',
        'create_shadow',
        'import',
        'prepare_structure',
        'validate',
        'wait_metadata_lock',
        'cutover',
        'runtime_cleanup',
        'complete',
    ];

    foreach ($stages as $stage) {
        $token = $svc->newJobToken();
        $svc->setJobProgress($token, ['status' => 'running', 'stage' => $stage]);
        $this->getJson('/api/admin/database/jobs/'.$token)
            ->assertOk()
            ->assertJsonPath('data.progress.stage', $stage);
    }
});

test('jobStatus 对未知状态码和越界数值 fail closed', function () {
    /** @var BackupService $svc */
    $svc = app(BackupService::class);
    $token = $svc->newJobToken();
    $svc->setJobProgress($token, [
        'status' => '/var/lib/mysql',
        'stage' => 'GRANT ALL',
        'message' => 'password is leaked',
        'progress' => 101,
    ]);

    $response = $this->getJson('/api/admin/database/jobs/'.$token)
        ->assertOk()
        ->assertJsonPath('data.progress.status', 'unknown')
        ->assertJsonPath('data.progress.message', '任务状态暂不可用');

    expect($response->json('data.progress'))->not->toHaveKeys([
        'stage',
        'progress',
    ]);
    expect($response->getContent())
        ->not->toContain('/var/lib/mysql')
        ->not->toContain('GRANT ALL')
        ->not->toContain('password is leaked');
});

test('jobStatus 在非冻结时显式拒绝 HEAD', function () {
    /** @var BackupService $svc */
    $svc = app(BackupService::class);
    $token = $svc->newJobToken();
    $svc->setJobProgress($token, ['status' => 'running', 'stage' => 'import']);

    $this->call('HEAD', '/api/admin/database/jobs/'.$token)->assertStatus(405);
});

test('jobStatus 任意 method 都不会把 bearer token 写入 AdminLog', function () {
    /** @var BackupService $svc */
    $svc = app(BackupService::class);
    $token = $svc->newJobToken();
    $svc->setJobProgress($token, ['status' => 'running', 'stage' => 'import']);
    $path = '/api/admin/database/jobs/'.$token;

    expect(AdminLog::count())->toBe(0);
    foreach (['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
        $response = $this->call($method, $path);
        if ($method === 'GET') {
            $response->assertOk();
        } elseif ($method !== 'OPTIONS') {
            $response->assertStatus(405);
        }
    }

    expect(AdminLog::count())->toBe(0);
});

test('jobStatus 未知 token 返回 404', function () {
    Cache::flush();
    Carbon::setTestNow(Carbon::createFromTimestamp(1800000020));

    try {
        $this->getJson('/api/admin/database/jobs/'.str_repeat('c', 32))->assertNotFound();

        for ($i = 0; $i < 119; $i++) {
            $token = str_pad(base_convert((string) $i, 10, 36), 32, 'a');
            $this->getJson('/api/admin/database/jobs/'.$token)->assertNotFound();
        }

        $this->getJson('/api/admin/database/jobs/'.str_repeat('z', 32))
            ->assertOk()
            ->assertJsonPath('code', 0)
            ->assertJsonPath('errors.error_code', 'rate_limited')
            ->assertJsonPath('errors.retry_after', 100);
    } finally {
        Carbon::setTestNow();
        Cache::flush();
    }
});

test('恢复预检只返回公开事实且不泄露内部上下文路径密码或 SQL', function () {
    $preflight = new Task11RestorePreflightFake;
    $this->app->instance(RestorePreflight::class, $preflight);

    $response = $this->actingAsAdmin($this->admin)
        ->getJson('/api/admin/database/backups/backup_20260424_120000/restore-preflight');

    $response->assertOk()
        ->assertJsonPath('data.runnable', true)
        ->assertJsonPath('data.artifact.integrity.verified', true)
        ->assertJsonPath('data.versions.backup_application.version', '1.2.3')
        ->assertJsonPath('data.versions.current_application.version', '2.0.0')
        ->assertJsonPath('data.schema.diff.has_difference', false)
        ->assertJsonMissingPath('data.context');
    expect($response->getContent())
        ->not->toContain('/var/lib/mysql/private.sql.gz')
        ->not->toContain('database-secret')
        ->not->toContain('INSERT INTO');
});

test('Schema 差异未确认时恢复返回 422 且不入队', function () {
    Queue::fake();
    createFakeBackup($this->testDir, 'backup_20260424_120000');
    $preflight = new Task11RestorePreflightFake;
    $preflight->confirmations = [[
        'code' => 'schema_difference',
        'message' => '备份 Schema 与当前数据库结构存在语义差异。',
    ]];
    $preflight->schemaDifference = true;
    $this->app->instance(RestorePreflight::class, $preflight);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/restore', [
            'allow_schema_difference' => false,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('data.schema.diff.has_difference', true)
        ->assertJsonPath('data.confirmations.0.code', 'schema_difference');

    Queue::assertNotPushed(RestoreBackupJob::class);
});

test('Schema 差异明确确认后允许入队', function () {
    Queue::fake();
    createFakeBackup($this->testDir, 'backup_20260424_120000');
    $preflight = new Task11RestorePreflightFake;
    $preflight->confirmations = [[
        'code' => 'schema_difference',
        'message' => '备份 Schema 与当前数据库结构存在语义差异。',
    ]];
    $preflight->schemaDifference = true;
    $this->app->instance(RestorePreflight::class, $preflight);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/restore', [
            'allow_schema_difference' => true,
        ])
        ->assertOk();

    Queue::assertPushed(RestoreBackupJob::class, fn (RestoreBackupJob $job): bool => $job->allowSchemaDifference);
});

test('硬阻断即使确认 Schema 差异也返回 422 且不入队', function () {
    Queue::fake();
    createFakeBackup($this->testDir, 'backup_20260424_120000');
    $preflight = new Task11RestorePreflightFake;
    $preflight->hardBlockers = [[
        'code' => 'toolchain_unsupported',
        'message' => 'MySQL 客户端与服务端系列不一致。',
        'facts' => [],
    ]];
    $this->app->instance(RestorePreflight::class, $preflight);

    $this->actingAsAdmin($this->admin)
        ->postJson('/api/admin/database/backups/backup_20260424_120000/restore', [
            'allow_schema_difference' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('data.hard_blockers.0.code', 'toolchain_unsupported');

    Queue::assertNotPushed(RestoreBackupJob::class);
});

test('store 在工具链不受支持时立即返回错误，不入队 Job', function () {
    Queue::fake();
    $mock = Mockery::mock(BinaryLocator::class);
    $mock->shouldReceive('mysqldump')->andThrow(new BinaryNotFoundException(
        tool: 'mysqldump',
        triedPaths: ['/nonexistent'],
    ));
    $mock->shouldReceive('gzip')->andReturn(fakeMysqlToolchainBinary('gzip'));
    $this->app->instance(BinaryLocator::class, $mock);

    $resp = $this->actingAsAdmin($this->admin)->postJson('/api/admin/database/backups');

    $resp->assertOk()->assertJson(['code' => 0]);
    expect($resp->json('msg'))->toContain('MySQL 工具链不受支持')
        ->and($resp->json('msg'))->not->toContain('mysql-client');
    expect($resp->json('errors'))->toBeArray()
        ->and(implode("\n", $resp->json('errors')))->toContain('/www/server/mysql/bin/mysqldump')
        ->toContain('apt-get install -y mysql-client')
        ->toContain('dnf install -y mysql-community-client')
        ->not->toContain('/nonexistent');

    Queue::assertNotPushed(CreateBackupJob::class);
});

final class Task11RestorePreflightFake
{
    /** @var list<RestoreRequest> */
    public array $requests = [];

    /** @var list<array<string, mixed>> */
    public array $hardBlockers = [];

    /** @var list<array<string, mixed>> */
    public array $confirmations = [];

    public bool $schemaDifference = false;

    /** @return array<string, mixed> */
    public function inspect(RestoreRequest $request): array
    {
        $this->requests[] = $request;
        $runnable = $this->hardBlockers === []
            && ($this->confirmations === [] || $request->allowSchemaDifference);

        return [
            'runnable' => $runnable,
            'hard_blockers' => $this->hardBlockers,
            'confirmations' => $this->confirmations,
            'warnings' => [['code' => 'fixture_warning', 'message' => '测试告警']],
            'artifact' => [
                'id' => $request->backupId,
                'legacy' => false,
                'sql' => 'backup_20260424_120000.sql.gz',
                'schema' => 'backup_20260424_120000.schema.json',
                'integrity' => [
                    'verified' => true,
                    'compressed_bytes' => 1024,
                    'sha256' => str_repeat('a', 64),
                    'gzip_eof' => true,
                ],
            ],
            'toolchain' => [
                'supported' => $this->hardBlockers === [],
                'errors' => [],
                'warnings' => [],
                'server' => ['vendor' => 'mysql', 'version' => '8.4.6', 'series' => '8.4'],
                'mysql' => ['vendor' => 'mysql', 'version' => '8.4.6', 'series' => '8.4'],
                'gzip' => ['version' => '1.13'],
            ],
            'versions' => [
                'backup_application' => ['version' => '1.2.3', 'channel' => 'main'],
                'current_application' => ['version' => '2.0.0', 'channel' => 'main'],
                'backup_toolchain' => ['server_version' => '8.0.40', 'client_version' => '8.0.40'],
                'current_server' => ['vendor' => 'mysql', 'version' => '8.4.6', 'series' => '8.4'],
                'current_mysql_client' => ['vendor' => 'mysql', 'version' => '8.4.6', 'series' => '8.4'],
            ],
            'schema' => [
                'authoritative' => true,
                'diff' => [
                    'has_difference' => $this->schemaDifference,
                    'missing_tables' => $this->schemaDifference ? ['orders'] : [],
                    'extra_tables' => [],
                    'changed_tables' => [],
                ],
            ],
            'space' => [
                'backup_data_and_indexes_bytes' => 2048,
                'current_tables_retained_bytes' => 4096,
                'streaming_temp_bytes' => 0,
                'total_estimated_footprint_bytes' => 6144,
                'available_bytes' => null,
                'verified' => false,
                'note' => '未测量远程 MySQL 主机的可用磁盘空间。',
            ],
            'state' => ['state' => 'clean'],
            'context' => [
                'dump_path' => '/var/lib/mysql/private.sql.gz',
                'password' => 'database-secret',
                'sql' => 'INSERT INTO admins VALUES (1)',
            ],
        ];
    }
}
