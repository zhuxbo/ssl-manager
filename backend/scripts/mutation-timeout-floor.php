<?php

declare(strict_types=1);
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Support\Container;

/*
 * 只由 scripts/test-mutate.sh 通过 auto_prepend_file 注入外层 Pest 进程（不进入覆盖
 * 基线 worker，也不进入 mutant 子进程）。
 *
 * Pest mutate 以覆盖基线墙钟时长 B 推导每个 mutant 的超时：B + max(5, 0.2B)。窄测试集
 * 的并行基线只有十几秒，会制造假 timeout，因此需要一个保守下限。这里把 B 换成
 * max(B, MUTATE_TIMEOUT_FLOOR_SECONDS)：与“基线里放一个 sleep(下限) 的测试”保证同一
 * 下限（90 秒时 mutant 超时至少 108 秒），但不再让整个容器空等下限时长。下限只影响何时
 * 判 timeout，正式汇总仍要求 timeout=0，所以它不会把存活 mutant 变成击杀。
 *
 * 实现依赖 pest-plugin-mutate 的 TelemetryRepository 容器绑定（版本由 composer.lock
 * 固定）。为防升级后悄然失效：外层进程跑完覆盖基线后，退出时输出 MUTATION_TIMEOUT_FLOOR 标记，
 * applied=1 表示 mutant 超时确实读取了本下限；编排器对正式结果强制校验该标记。
 */

$floorValue = getenv('MUTATE_TIMEOUT_FLOOR_SECONDS');
if ($floorValue === false || preg_match('/^[1-9][0-9]{0,3}$/', $floorValue) !== 1) {
    fwrite(STDERR, "MUTATE_TIMEOUT_FLOOR_SECONDS 必须是 1-9999 的正整数\n");
    exit(2);
}

require_once __DIR__.'/../vendor/autoload.php';

if (getenv('MUTATION_FORMAL_SCOPE') === '1') {
    require __DIR__.'/mutation-generation.php';
}

if (! class_exists(TelemetryRepository::class)
    || ! class_exists(Container::class)) {
    fwrite(STDERR, "pest-plugin-mutate 缺少 TelemetryRepository，无法设置 mutation 超时下限\n");
    exit(2);
}

$mutationTimeoutFloor = new class((float) $floorValue) extends TelemetryRepository
{
    private ?float $measured = null;

    private bool $applied = false;

    public function __construct(private readonly float $floor) {}

    public function initialTestSuiteDuration(float $duration): void
    {
        $this->measured = $duration;
    }

    public function getInitialTestSuiteDuration(): float
    {
        if ($this->measured === null) {
            throw new LogicException('mutation 覆盖基线时长尚未记录');
        }
        $this->applied = true;

        return max($this->measured, $this->floor);
    }

    public function report(): ?string
    {
        if ($this->measured === null) {
            return null;
        }
        $effective = max($this->measured, $this->floor);

        return sprintf(
            'MUTATION_TIMEOUT_FLOOR floor=%d baseline=%.2f timeout=%d applied=%d',
            (int) $this->floor,
            $this->measured,
            (int) ($effective + max(5, $effective * 0.2)),
            $this->applied ? 1 : 0,
        );
    }
};

Container::getInstance()->add(
    TelemetryRepository::class,
    $mutationTimeoutFloor,
);

register_shutdown_function(static function () use ($mutationTimeoutFloor): void {
    $report = $mutationTimeoutFloor->report();
    if ($report !== null) {
        fwrite(STDOUT, PHP_EOL.$report.PHP_EOL);
    }
});
