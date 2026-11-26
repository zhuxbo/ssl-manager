<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Order\Document\ReviewEvent;
use App\Services\Order\Document\ReviewSource;
use App\Services\Order\Document\ReviewSourceRebind;
use Illuminate\Console\Command;

final class CertumReviewSourceRebind extends Command
{
    protected $signature = 'certum:review-source-rebind {--from=} {--to-url=} {--apply} {--actor=} {--confirm=} {--detach}';

    protected $description = '演练或执行 Certum 审核上游身份迁移';

    public function handle(ReviewSourceRebind $service): int
    {
        $from = (string) $this->option('from');
        $detach = (bool) $this->option('detach');
        $to = ReviewSource::identityForUrl((string) $this->option('to-url'));
        if (! preg_match('/^[a-f0-9]{64}$/D', $from) || $to === null || ($detach && ($to !== $from || $to !== ReviewSource::identity()))) {
            $this->error('请提供正确的来源摘要及不带凭据、查询参数或片段的地址。');

            return self::INVALID;
        }
        if ($detach) {
            $to = ReviewEvent::hash(['detached', $from]);
        }
        $actor = (string) $this->option('actor');
        $confirmation = (string) $this->option('confirm');
        if ($this->option('apply')) {
            if ($actor === '' && $this->input->isInteractive()) {
                $actor = (string) $this->ask('请输入管理员标识');
            }
            if ($confirmation === '' && $this->input->isInteractive()) {
                $confirmation = (string) $this->ask($detach
                    ? '确认已停用审核消费者并准备更换实际账户后，输入演练指纹'
                    : '核实两端为同一账户并核对稳定申请绑定后，输入演练指纹');
            }
            if (! preg_match('/^[\w.@-]{1,120}$/Du', $actor) || ! preg_match('/^[a-f0-9]{64}$/D', $confirmation)) {
                $this->error('执行改绑需要管理员标识和已核对的演练指纹。');

                return self::INVALID;
            }
        }
        $report = $service->run($from, $to, $actor, $this->option('apply') ? $confirmation : null, detach: $detach);
        $this->line(json_encode($report, JSON_THROW_ON_ERROR));

        return in_array($report['result'], ['applied', 'unchanged', 'dry_run'], true) ? self::SUCCESS : self::FAILURE;
    }
}
