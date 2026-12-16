#!/usr/bin/env bash
# 只读挂载开发依赖，测试生成物和人为损坏的缓存均随容器销毁。
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"

docker run --rm -i --network none --read-only \
    --tmpfs /tmp \
    --tmpfs /var/www/vendor/pestphp/pest-plugin-mutate/.temp \
    -v "$PWD/backend/vendor:/var/www/vendor:ro" \
    -v "$PWD/backend/app:/var/www/app:ro" \
    -v "$PWD/backend/scripts:/var/www/scripts:ro" \
    -w /var/www -e MUTATE_PROCESSES=4 --entrypoint php \
    "ssl-manager-app:php${PHP_VERSION:-8.4}" <<'PHP'
<?php
use Pest\Mutate\Cache\FileStore;
use Pest\Mutate\Mutators\Sets\DefaultSet;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Support\Container;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Finder\SplFileInfo;

require 'scripts/mutation-generation.php';

$temp = getcwd().'/vendor/pestphp/pest-plugin-mutate/.temp';
mkdir($temp.'/mutations');
$cache = new FileStore($temp.'/pest-mutate-cache');
Container::getInstance()->add(CacheInterface::class, $cache);
$file = new SplFileInfo(realpath('app/Models/Fund.php'), '', '');
$args = [$file, DefaultSet::mutators(), range(15, 100), [App\Models\Fund::class]];
$serial = (new MutationGenerator)->generate(...$args);
$cache->clear();
$parallel = Container::getInstance()->get(MutationGenerator::class);
$actual = $parallel->generate(...$args);
if (!$serial || serialize($serial) !== serialize($actual)) {
    throw new RuntimeException('并行生成结果与原生 Pest 不一致');
}
echo '与原生 Pest 完全一致的变异数：'.count($actual).PHP_EOL;

file_put_contents($actual[0]->modifiedSourcePath, 'corrupt');
try {
    $parallel->generate(...$args);
} catch (RuntimeException $e) {
    if (str_contains($e->getMessage(), '源码与 ID 不一致')) {
        echo "已拒绝损坏的变异源码\n";
        exit(0);
    }
    throw $e;
}
throw new RuntimeException('未拦截损坏的变异源码');
PHP
