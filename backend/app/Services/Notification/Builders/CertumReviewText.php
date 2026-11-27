<?php

declare(strict_types=1);

namespace App\Services\Notification\Builders;

use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/**
 * Certum 审核事件文本的渲染边界包装。
 *
 * 同时实现 Htmlable 与 Stringable 并返回单次 HTML 转义结果：
 * 无论邮件模板采用 `{{ $review_action }}` 还是 `{!! $review_action !!}`，
 * 均保证恰好转义一次，既不执行外部标记也不产生双重转义。
 */
final readonly class CertumReviewText implements Htmlable, Stringable
{
    private string $escaped;

    public function __construct(private string $raw)
    {
        $this->escaped = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', true);
    }

    public function toHtml(): string
    {
        return $this->escaped;
    }

    public function __toString(): string
    {
        return $this->escaped;
    }

    /**
     * 按换行拆分为逐行安全文本对象，供默认补件模板逐行输出。
     *
     * @return list<self>
     */
    public function lines(): array
    {
        $parts = preg_split('/\r\n|\r|\n/', $this->raw);
        if (! is_array($parts)) {
            return [new self($this->raw)];
        }

        return array_map(static fn (string $line): self => new self($line), $parts);
    }
}
