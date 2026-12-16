<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
use Dotenv\Parser\Lines;
use Dotenv\Parser\Parser;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

final class BackupSettings
{
    private const UTF8_BOM = "\xEF\xBB\xBF";

    private const ENV_KEYS = [
        'keep_days' => 'DB_BACKUP_KEEP_DAYS',
        'min_keep' => 'DB_BACKUP_MIN_KEEP',
        'cos_keep_days' => 'DB_BACKUP_COS_KEEP_DAYS',
        'cos_min_keep' => 'DB_BACKUP_COS_MIN_KEEP',
        'cos_keep_local' => 'DB_BACKUP_COS_KEEP_LOCAL',
        'cos_enabled' => 'DB_BACKUP_COS_ENABLED',
        'cos_region' => 'DB_BACKUP_COS_REGION',
        'cos_bucket' => 'DB_BACKUP_COS_BUCKET',
        'cos_prefix' => 'DB_BACKUP_COS_PREFIX',
        'cos_secret_id' => 'DB_BACKUP_COS_SECRET_ID',
        'cos_secret_key' => 'DB_BACKUP_COS_SECRET_KEY',
    ];

    public function read(): array
    {
        return $this->settingsFrom($this->readFile(app()->environmentFilePath()));
    }

    public function forDisplay(): array
    {
        $settings = $this->read();
        $settings['cos_configured'] = $settings['cos_secret_id'] !== '' && $settings['cos_secret_key'] !== '';

        return Arr::except($settings, ['cos_secret_id', 'cos_secret_key']);
    }

    public function update(#[\SensitiveParameter] array $input): void
    {
        $lock = @fopen(storage_path('framework/backup-settings.lock'), 'c');
        if ($lock === false) {
            throw new RuntimeException('无法锁定数据库备份设置');
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new RuntimeException('无法锁定数据库备份设置');
            }

            $path = app()->environmentFilePath();
            $path = realpath($path) ?: $path;
            $content = $this->readFile($path);
            $settings = $this->validate($this->mergeInput($this->settingsFrom($content), $input));

            $values = [];
            foreach (self::ENV_KEYS as $field => $key) {
                $value = $settings[$field] ?? '';
                $values[$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            }

            $updated = $this->replaceSettings($content, $values);
            if ($updated !== $content) {
                $this->replaceFile($path, $updated);
            }
        } finally {
            fclose($lock);
        }
    }

    public function connectionSettings(#[\SensitiveParameter] array $input): array
    {
        return $this->validateCos($this->mergeInput($this->read(), $input));
    }

    public function cosListSettings(): ?array
    {
        $settings = $this->read();
        if (! $settings['cos_enabled'] && in_array('', [
            $settings['cos_region'], $settings['cos_bucket'], $settings['cos_secret_id'], $settings['cos_secret_key'],
        ], true)) {
            return null;
        }

        return $this->validateCos($settings);
    }

    public function validateCos(#[\SensitiveParameter] array $settings): array
    {
        $settings['cos_enabled'] = true;

        return $this->validate(Arr::except($settings, ['keep_days', 'min_keep']));
    }

    private function mergeInput(#[\SensitiveParameter] array $settings, #[\SensitiveParameter] array $input): array
    {
        $input = Arr::only($input, array_keys(self::ENV_KEYS));
        foreach (['cos_secret_id', 'cos_secret_key'] as $field) {
            if (($input[$field] ?? '') === '') {
                unset($input[$field]);
            }
        }

        return array_replace($settings, $input);
    }

    private function validate(#[\SensitiveParameter] array $settings): array
    {
        $prefix = $settings['cos_prefix'] ?? null;
        if (is_string($prefix) && preg_match('~\A[/\s]*\z~u', $prefix)) {
            $settings['cos_prefix'] = null;
        }

        $requiredForCos = 'required_if_accepted:cos_enabled';
        $rules = [
            'keep_days' => ['required', 'integer', 'between:0,36500'],
            'min_keep' => ['required', 'integer', 'between:0,36500'],
            'cos_keep_days' => ['required', 'integer', 'between:0,36500'],
            'cos_min_keep' => ['required', 'integer', 'between:0,36500'],
            'cos_keep_local' => ['required', 'boolean'],
            'cos_enabled' => ['required', 'boolean'],
            'cos_region' => [$requiredForCos, 'nullable', 'string', 'max:40', 'regex:/\A[a-z]{2}(?:-[a-z0-9]+)+\z/'],
            'cos_bucket' => [$requiredForCos, 'nullable', 'string', 'max:63', 'regex:/\A[a-z0-9][a-z0-9-]*-\d+\z/'],
            'cos_prefix' => [$requiredForCos, 'nullable', 'string', 'max:192', 'not_regex:~[\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)~u'],
            'cos_secret_id' => [$requiredForCos, 'nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9]+\z/'],
            'cos_secret_key' => [$requiredForCos, 'nullable', 'string', 'max:128', 'regex:/\A[A-Za-z0-9]+\z/'],
        ];

        return Validator::make($settings, Arr::only($rules, array_keys($settings)), attributes: [
            'keep_days' => '本地保留天数',
            'min_keep' => '本地最少保留份数',
            'cos_keep_days' => 'COS 保留天数',
            'cos_min_keep' => 'COS 最少保留份数',
            'cos_keep_local' => '保留本地副本',
            'cos_enabled' => '腾讯云 COS',
            'cos_region' => '存储桶地域',
            'cos_bucket' => '存储桶名称',
            'cos_prefix' => '对象前缀',
            'cos_secret_id' => 'SecretId',
            'cos_secret_key' => 'SecretKey',
        ])->validate();
    }

    private function readFile(string $path): string
    {
        if (! file_exists($path) && ! is_link($path)) {
            return '';
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            throw new RuntimeException('无法读取备份设置，请检查 .env 文件权限');
        }

        return $content;
    }

    private function settingsFrom(#[\SensitiveParameter] string $content): array
    {
        if (str_starts_with($content, self::UTF8_BOM)) {
            $content = substr($content, strlen(self::UTF8_BOM));
        }

        try {
            $env = Dotenv::parse($content);
        } catch (InvalidFileException) {
            throw new RuntimeException('无法解析 .env 文件中的备份设置');
        }

        $settings = [];
        foreach (self::ENV_KEYS as $field => $key) {
            $settings[$field] = $env[$key] ?? '';
        }

        $settings['keep_days'] = $this->retentionNumber($env['DB_BACKUP_KEEP_DAYS'] ?? config('database.backup.keep_days', 30), 30);
        $settings['min_keep'] = $this->retentionNumber($env['DB_BACKUP_MIN_KEEP'] ?? config('database.backup.min_keep', 3), 3);
        $settings['cos_keep_days'] = $this->retentionNumber($env['DB_BACKUP_COS_KEEP_DAYS'] ?? 30, 30);
        $settings['cos_min_keep'] = $this->retentionNumber($env['DB_BACKUP_COS_MIN_KEEP'] ?? 3, 3);
        $keepLocal = $env['DB_BACKUP_COS_KEEP_LOCAL'] ?? '';
        $settings['cos_keep_local'] = $keepLocal === '' || (filter_var($keepLocal, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true);
        $settings['cos_enabled'] = filter_var($settings['cos_enabled'], FILTER_VALIDATE_BOOLEAN);

        return $settings;
    }

    /** 保留天数和份数的统一解析：空值或非法值返回 null，由调用方决定回退值。 */
    public static function parseRetention(mixed $value): ?int
    {
        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 36500]]);

        return $count === false ? null : $count;
    }

    private function retentionNumber(mixed $value, int $default): int
    {
        return self::parseRetention($value) ?? $default;
    }

    /** @param array<string, string> $values */
    private function replaceSettings(#[\SensitiveParameter] string $content, #[\SensitiveParameter] array $values): string
    {
        $bom = str_starts_with($content, self::UTF8_BOM) ? self::UTF8_BOM : '';
        $content = substr($content, strlen($bom));
        preg_match('/\r\n|\r|\n/', $content, $lineEnding);
        $newline = $lineEnding[0] ?? "\n";
        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $updated = '';
        $offset = 0;
        $seen = [];
        // 按 dotenv 的逻辑行定位，保护其它配置中的多行值。
        foreach (Lines::process($lines) as $raw) {
            $key = (new Parser)->parse($raw)[0]->getName();
            $pattern = str_replace("\n", '(?:\r\n|\r|\n)', preg_quote($raw, '/'));
            if (! preg_match('/(?:\A|(?<=[\r\n]))'.$pattern.'(?=[\r\n]|\z)/', $content, $match, PREG_OFFSET_CAPTURE, $offset)) {
                throw new RuntimeException('无法定位 .env 中的备份设置');
            }
            [$original, $position] = $match[0];
            $updated .= substr($content, $offset, $position - $offset);
            $offset = $position + strlen($original);
            if (! isset($values[$key])) {
                $updated .= $original;
            } elseif (! isset($seen[$key])) {
                $updated .= $this->formatEntry($key, $values[$key]);
                $seen[$key] = true;
            } elseif (preg_match('/\G(?:\r\n|\r|\n)/', $content, $ending, 0, $offset)) {
                $offset += strlen($ending[0]);
            }
        }

        $updated .= substr($content, $offset);
        foreach (array_diff_key($values, $seen) as $key => $value) {
            if ($updated !== '' && ! str_ends_with($updated, "\n") && ! str_ends_with($updated, "\r")) {
                $updated .= $newline;
            }
            $updated .= $this->formatEntry($key, $value).$newline;
        }

        // 错误信息可能包含原 .env 内容，始终由 settingsFrom 返回脱敏错误。
        $this->settingsFrom($updated);

        return $bom.$updated;
    }

    private function formatEntry(string $key, #[\SensitiveParameter] string $value): string
    {
        return $key.'="'.addcslashes($value, '\\"$').'"';
    }

    private function replaceFile(string $path, #[\SensitiveParameter] string $content): void
    {
        $directory = dirname($path);
        $temp = @tempnam($directory, '.backup-env-');
        if ($temp === false) {
            throw new RuntimeException('无法保存备份设置，请检查 .env 所在目录的权限');
        }

        try {
            if (dirname($temp) !== realpath($directory)
                || ! @chmod($temp, 0600)
                || @file_put_contents($temp, $content) !== strlen($content)
                || ! @rename($temp, $path)) {
                throw new RuntimeException('无法保存备份设置，请检查 .env 所在目录的权限');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }
}
