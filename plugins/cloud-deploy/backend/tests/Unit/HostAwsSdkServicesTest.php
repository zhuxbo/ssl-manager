<?php

use Tests\TestCase;

uses(TestCase::class);

/*
 * 主系统 vendor 的 AWS SDK 会按 composer.json extra.aws/aws-sdk-php 裁剪未列出的服务。
 * 插件 vendor 挂在 SPL 栈尾，Aws 共享类和服务模型都优先来自主系统；插件新用到的
 * AWS 服务若未列入主系统保留列表，裁剪后的环境会无法加载该服务客户端。
 */
test('插件用到的 AWS 服务客户端都在主系统 AWS SDK 保留列表中', function () {
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true);
    $listed = $composer['extra']['aws/aws-sdk-php'] ?? null;
    if (! is_array($listed)) {
        $this->markTestSkipped('主系统未裁剪 AWS SDK');
    }

    $used = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if ($file->getExtension() !== 'php' || preg_match('~/(?:vendor|tests)/~', $path)) {
            continue;
        }
        preg_match_all('/\bAws\\\\(\w+)\\\\\1Client\b/', (string) file_get_contents($path), $matches);
        foreach ($matches[1] as $service) {
            $used[$service] = true;
        }
    }

    expect($used)->not->toBeEmpty()
        ->and(array_values(array_diff(array_keys($used), $listed)))->toBe([]);

    foreach (array_keys($used) as $service) {
        $class = "Aws\\$service\\{$service}Client";
        $client = new $class(['version' => 'latest', 'region' => 'us-east-1', 'credentials' => false]);
        expect($client->getApi()->getOperations())->not->toBeEmpty();
    }
});
