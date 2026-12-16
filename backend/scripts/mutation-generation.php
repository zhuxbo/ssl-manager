<?php

declare(strict_types=1);

use Pest\Mutate\Cache\FileStore;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Finder\SplFileInfo;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../vendor/autoload.php';

// 仅预热本轮隔离容器的生成缓存。将算子分组交给独立 PHP 进程，
// 沿用 Pest 的类、覆盖行和 ignore 过滤，不读取或写入任何击杀结果。
if (realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    [$path, $mutators, $lines, $classes] = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    Container::getInstance()->add(CacheInterface::class, new FileStore(
        __DIR__.'/../vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache'
    ));
    $file = new SplFileInfo($path, dirname($path), basename($path));
    $generated = (new MutationGenerator)->generate($file, $mutators, $lines, $classes);
    echo json_encode(array_column($generated, 'id'), JSON_THROW_ON_ERROR);
    exit(0);
}

Container::getInstance()->add(MutationGenerator::class, new class extends MutationGenerator
{
    public function generate(SplFileInfo $file, array $mutators, array $linesToMutate = [], array $classesToMutate = []): array
    {
        $workers = min((int) getenv('MUTATE_PROCESSES'), count($mutators));
        if ($workers < 2) {
            return parent::generate($file, $mutators, $linesToMutate, $classesToMutate);
        }

        $started = hrtime(true);
        $groups = [];
        foreach (array_values($mutators) as $index => $mutator) {
            $groups[$index % $workers][] = $mutator;
        }
        $processes = [];
        $expected = [];
        try {
            foreach ($groups as $group) {
                $input = json_encode([$file->getRealPath(), $group, $linesToMutate, $classesToMutate], JSON_THROW_ON_ERROR);
                $process = new Process([PHP_BINARY, __FILE__], input: $input, timeout: null);
                $process->start();
                $processes[] = $process;
            }
            foreach ($processes as $process) {
                if ($process->wait() !== 0) {
                    throw new RuntimeException('变异生成失败：'.$process->getErrorOutput());
                }
                $ids = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
                array_push($expected, ...$ids);
            }
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }

        // 仍由原生成器按原顺序合并、排序。复核 ID 多重集和实际文件，禁止部分生成冒充成功。
        $generated = parent::generate($file, $mutators, $linesToMutate, $classesToMutate);
        $actual = [];
        foreach ($generated as $mutation) {
            $id = hash('xxh3', $file->getRealPath().$mutation->mutator.$mutation->modifiedSource());
            if ($id !== $mutation->id) {
                throw new RuntimeException('Pest 生成的变异源码与 ID 不一致');
            }
            $actual[] = $id;
        }
        sort($expected, SORT_STRING);
        sort($actual, SORT_STRING);
        if ($expected !== $actual) {
            throw new RuntimeException('并行生成的变异 ID 与 Pest 汇总不一致');
        }
        printf("\nMUTATION_GENERATION workers=%d generated=%d seconds=%.2f\n", $workers, count($generated), (hrtime(true) - $started) / 1e9);

        return $generated;
    }
});
