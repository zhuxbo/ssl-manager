<?php

declare(strict_types=1);

namespace App\Services\Backup;

use Aws\Exception\AwsException;
use Aws\Exception\MultipartUploadException;
use Aws\ResultInterface;
use Aws\S3\ObjectUploader;
use Aws\S3\S3Client;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final class CosBackupUploader
{
    public function __construct(private readonly BackupSettings $backupSettings) {}

    public function upload(#[\SensitiveParameter] array $settings, string $schemaPath, string $sqlPath): void
    {
        $settings = $this->backupSettings->validateCos($settings);
        $client = $this->makeClient($settings);

        $backupId = basename($sqlPath, '.sql.gz');
        $directory = $this->objectPrefix($settings['cos_prefix']).$backupId.'-'.bin2hex(random_bytes(8));
        $bucket = $settings['cos_bucket'];
        $attempted = $uploaded = [];
        try {
            foreach ([$schemaPath, $sqlPath] as $path) {
                $key = $directory.'/'.basename($path);
                $attempted[] = $key;
                $uploaded[$key] = [$path, $this->uploadObject($client, $bucket, $key, $path)];
            }

            foreach ($uploaded as $key => [$path, $etag]) {
                if (! $this->matchesLocalFile($client, $bucket, $key, $path, $etag)) {
                    throw new RuntimeException('无法确认 COS 对象与本地备份一致');
                }
            }
        } catch (Throwable $e) {
            // 本次上传使用独立目录，响应丢失时也可安全清理已尝试上传的对象。
            foreach (array_reverse($attempted) as $key) {
                try {
                    $this->deleteObject($client, $bucket, $key);
                } catch (Throwable $cleanupError) {
                    $this->logCleanupFailure('COS 上传失败后未能清理对象', $cleanupError);
                }
            }
            throw $e;
        }
    }

    private function uploadObject(S3Client $client, string $bucket, string $key, string $path): string
    {
        $body = @fopen($path, 'rb');
        if ($body === false) {
            throw new RuntimeException('无法读取本地备份文件');
        }
        try {
            $uploader = new ObjectUploader($client, $bucket, $key, $body, 'private', [
                'concurrency' => 2,
                'mup_threshold' => 8 * 1024 * 1024,
            ]);
            $result = $uploader->upload();
            if (($result['@metadata']['statusCode'] ?? null) !== 200 || empty($result['ETag'])) {
                throw new RuntimeException('未收到 COS 上传完成确认');
            }

            return $result['ETag'];
        } catch (MultipartUploadException $e) {
            $id = $e->getState()->getId();
            if (! empty($id['UploadId'])) {
                $this->abortMultipartUpload($client, $id['Bucket'], $id['Key'], $id['UploadId']);
            }
            throw $e;
        } finally {
            if (is_resource($body)) {
                fclose($body);
            }
        }
    }

    public function hasMatchingBackup(#[\SensitiveParameter] array $settings, string $key, string $sqlPath, string $schemaPath): bool
    {
        $client = $this->makeClient($settings, interactive: true);
        $schemaKey = substr($key, 0, -strlen('.sql.gz')).'.schema.json';

        return $this->matchesLocalFile($client, $settings['cos_bucket'], $key, $sqlPath)
            && $this->matchesLocalFile($client, $settings['cos_bucket'], $schemaKey, $schemaPath);
    }

    public function hasMatchingCopy(#[\SensitiveParameter] array $settings, array $byFilename, string $sqlPath, ?string $schemaPath): bool
    {
        if ($schemaPath === null || ! is_file($schemaPath)) {
            return false;
        }

        foreach ($this->cloudFilenames($sqlPath) as $name) {
            foreach ($byFilename[$name] ?? [] as $item) {
                if ($item['has_schema'] && $this->hasMatchingBackup($settings, $item['path'], $sqlPath, $schemaPath)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 本地文件在云端可能对应的文件名；COS 恢复副本对应同一时间戳的原备份。 @return list<string> */
    public function cloudFilenames(string $sqlPath): array
    {
        $filename = basename($sqlPath);
        if (preg_match('/\Abackup_cos_[a-p]{32}_(\d{8}_\d{6})\.sql\.gz\z/', $filename, $match)) {
            return ['backup_'.$match[1].'.sql.gz', 'pre_restore_'.$match[1].'.sql.gz'];
        }

        return [$filename];
    }

    private function matchesLocalFile(S3Client $client, string $bucket, string $key, string $path, ?string $etag = null): bool
    {
        $size = @filesize($path);
        if ($size === false || $size <= 0) {
            return false;
        }
        try {
            $object = $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 404) {
                return false;
            }
            throw $e;
        }

        return ($object['@metadata']['statusCode'] ?? null) === 200 && $object['ContentLength'] === $size
            && ($etag === null || trim((string) $object['ETag'], '"') === trim($etag, '"'))
            && $this->responseCrc64($object) === CosCrc64::file($path);
    }

    private function responseCrc64(ResultInterface $result): ?string
    {
        $headers = $result['@metadata']['headers'] ?? [];

        return $headers['x-cos-hash-crc64ecma'] ?? $headers['x-amz-hash-crc64ecma'] ?? null;
    }

    public function testConnection(#[\SensitiveParameter] array $settings): void
    {
        $client = null;
        try {
            $client = $this->makeClient($settings, interactive: true);
            $result = $client->headBucket(['Bucket' => $settings['cos_bucket']]);
            $status = $result['@metadata']['statusCode'] ?? null;
        } catch (AwsException $e) {
            $status = $e->getStatusCode();
        } catch (Throwable) {
            $status = null;
        }

        if ($status !== 200) {
            throw new RuntimeException(match ($status) {
                301, 307 => '存储桶地域不匹配，请核对地域',
                400 => '腾讯云 COS 拒绝了请求，请核对桶名和地域',
                401, 403 => '腾讯云 COS 拒绝访问，请核对密钥和 cos:HeadBucket 权限',
                404 => '未找到存储桶，请核对桶名中的 APPID 和地域',
                default => '无法连接腾讯云 COS，请检查服务器网络和存储桶配置',
            });
        }

        if ($client !== null && $settings['cos_keep_days'] > 0) {
            try {
                $result = $client->listObjects([
                    'Bucket' => $settings['cos_bucket'],
                    'Prefix' => $this->objectPrefix($settings['cos_prefix']),
                    'MaxKeys' => 1,
                ]);
                $status = $result['@metadata']['statusCode'] ?? null;
            } catch (AwsException $e) {
                $status = $e->getStatusCode();
            } catch (Throwable) {
                $status = null;
            }
            if ($status !== 200) {
                throw new RuntimeException($status === 403
                    ? '启用云端轮转需要 cos:GetBucket 权限'
                    : '无法读取 COS 对象列表，请检查存储桶配置和服务器网络');
            }
        }
    }

    public function listBackups(#[\SensitiveParameter] array $settings): array
    {
        return $this->scanBackups($settings)[0];
    }

    /** @return array{array, array<string, int>} 备份列表与孤立 Schema 的对象键及修改时间 */
    public function scanBackups(#[\SensitiveParameter] array $settings): array
    {
        $prefix = $this->objectPrefix($settings['cos_prefix']);
        $client = $this->makeClient($settings, interactive: true);
        $args = ['Bucket' => $settings['cos_bucket'], 'Prefix' => $prefix];
        $deadline = hrtime(true) + 20_000_000_000;
        $items = $schemas = $sqlStems = [];

        do {
            $page = $client->listObjects($args);
            if (($page['@metadata']['statusCode'] ?? null) !== 200 || ! is_bool($page['IsTruncated'])) {
                throw new RuntimeException('无法读取 COS 对象列表');
            }
            $objects = $page['Contents'] ?? [];
            foreach ($objects as $object) {
                $key = $object['Key'] ?? '';
                $match = $this->matchObject($prefix, $key);
                if ($match === null) {
                    continue;
                }

                $stem = substr($key, 0, -strlen($match['extension']));
                $modified = $object['LastModified'] ?? null;
                if ($match['extension'] === 'schema.json') {
                    $schemas[$stem] = [
                        'key' => $key,
                        'size' => (int) ($object['Size'] ?? 0),
                        'modified_at' => $modified instanceof DateTimeInterface ? $modified->getTimestamp() : null,
                    ];

                    continue;
                }

                $sqlStems[$stem] = true;
                if ($modified instanceof DateTimeInterface) {
                    $items[$stem] = [
                        'id' => $this->objectId($settings, $key),
                        'prefix' => $match['type'],
                        'filename' => $match['id'].'.sql.gz',
                        'path' => $key,
                        'size' => (int) ($object['Size'] ?? 0),
                        'created_at' => date('Y-m-d H:i:s', $modified->getTimestamp()),
                    ];
                }
            }

            if (! $page['IsTruncated']) {
                break;
            }

            $marker = $page['NextMarker'] ?? end($objects)['Key'] ?? '';
            if (strcmp($marker, $args['Marker'] ?? '') <= 0 || hrtime(true) >= $deadline) {
                throw new RuntimeException('无法继续读取 COS 对象列表');
            }
            $args['Marker'] = $marker;
        } while (true);

        foreach ($items as $stem => &$item) {
            $item['has_schema'] = isset($schemas[$stem]);
            $item['schema_size'] = $schemas[$stem]['size'] ?? 0;
        }
        unset($item);
        usort($items, fn (array $a, array $b): int => strcmp($b['created_at'], $a['created_at']));

        $orphans = [];
        foreach (array_diff_key($schemas, $sqlStems) as $schema) {
            if ($schema['modified_at'] !== null) {
                $orphans[$schema['key']] = $schema['modified_at'];
            }
        }

        return [$items, $orphans];
    }

    /** @param array<string, int> $orphans */
    public function cleanOrphans(#[\SensitiveParameter] array $settings, array $orphans, int $cutoff): void
    {
        $client = $this->makeClient($settings, interactive: true);
        $bucket = $settings['cos_bucket'];
        foreach ($orphans as $key => $modifiedAt) {
            if ($modifiedAt >= $cutoff) {
                continue;
            }
            try {
                $this->deleteObject($client, $bucket, $key);
            } catch (Throwable $e) {
                // 孤立 Schema 不影响备份可用性，清理失败只记录，下次轮转重试。
                $this->logCleanupFailure('COS 孤立 Schema 清理未确认', $e);
            }
        }
    }

    public function cleanMultipartUploads(#[\SensitiveParameter] array $settings): void
    {
        $prefix = $this->objectPrefix($settings['cos_prefix']);
        $bucket = $settings['cos_bucket'];
        $cutoff = time() - 86400;
        $deadline = hrtime(true) + 20_000_000_000;
        try {
            $client = $this->makeClient($settings, interactive: true);
            foreach ($client->getPaginator('ListMultipartUploads', ['Bucket' => $bucket, 'Prefix' => $prefix]) as $page) {
                if (($page['@metadata']['statusCode'] ?? null) !== 200 || ! is_bool($page['IsTruncated'])) {
                    throw new RuntimeException('无法读取 COS 分块上传列表');
                }
                foreach ($page['Uploads'] ?? [] as $upload) {
                    $key = $upload['Key'] ?? '';
                    $id = $upload['UploadId'] ?? '';
                    $initiated = $upload['Initiated'] ?? null;
                    if ($id !== '' && $initiated instanceof DateTimeInterface
                        && $initiated->getTimestamp() < $cutoff && $this->matchObject($prefix, $key) !== null) {
                        $this->abortMultipartUpload($client, $bucket, $key, $id);
                    }
                }
                if ($page['IsTruncated'] && (hrtime(true) >= $deadline || empty($page['NextKeyMarker']))) {
                    throw new RuntimeException('无法继续读取 COS 分块上传列表');
                }
            }
        } catch (Throwable $e) {
            $this->logCleanupFailure('COS 未完成分块上传清理未确认', $e);
        }
    }

    private function abortMultipartUpload(S3Client $client, string $bucket, string $key, string $id): void
    {
        try {
            $result = $client->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $key, 'UploadId' => $id]);
            if (($result['@metadata']['statusCode'] ?? null) !== 204) {
                throw new RuntimeException('COS 未确认中止分块上传');
            }
        } catch (Throwable $e) {
            if (! ($e instanceof AwsException && $e->getStatusCode() === 404)) {
                $this->logCleanupFailure('COS 未能中止分块上传', $e);
            }
        }
    }

    private function deleteObject(S3Client $client, string $bucket, string $key): void
    {
        $result = $client->deleteObject(['Bucket' => $bucket, 'Key' => $key]);
        if (($result['@metadata']['statusCode'] ?? null) !== 204) {
            throw new RuntimeException('COS 未确认删除对象');
        }
    }

    private function logCleanupFailure(string $message, Throwable $e): void
    {
        Log::warning($message, [
            'exception' => $e::class,
            'http_status' => $e instanceof AwsException ? $e->getStatusCode() : null,
        ]);
    }

    public function findLocalDownload(string $id, string $key, BackupService $backups): ?string
    {
        [$settings, $name] = $this->resolveTarget($id, $key);
        $timestamp = substr($name, -15);
        $candidates = glob($backups->basePath().'/backup_cos_*_'.$timestamp.'.sql.gz') ?: [];
        $candidates = [$name, ...array_map(fn (string $path): string => basename($path, '.sql.gz'), $candidates)];
        $client = null;
        foreach ($candidates as $candidate) {
            $backup = $backups->resolveBackup($candidate);
            if ($backup === null) {
                continue;
            }
            $client ??= $this->makeClient($settings, interactive: true);
            if ($this->matchesLocalFile($client, $settings['cos_bucket'], $key, $backup['sql'])) {
                return $candidate;
            }
        }

        return null;
    }

    public function downloadBackup(string $id, string $key, string $directory, bool $allowMissingSchema = false): string
    {
        [$settings, $name] = $this->resolveTarget($id, $key);
        $client = $this->makeClient($settings, retries: 1);
        $stem = substr($key, 0, -strlen('.sql.gz'));
        foreach (['.schema.json', '.sql.gz'] as $extension) {
            $path = $directory.'/'.$name.$extension;
            $result = null;
            try {
                $result = $client->getObject([
                    'Bucket' => $settings['cos_bucket'],
                    'Key' => $stem.$extension,
                    'SaveAs' => $path,
                    '@http' => ['timeout' => 300],
                ]);
                $status = $result['@metadata']['statusCode'] ?? null;
            } catch (AwsException $e) {
                if (! $allowMissingSchema || $extension !== '.schema.json' || $e->getStatusCode() !== 404) {
                    throw $e;
                }
                $status = 404;
            }
            if ($allowMissingSchema && $extension === '.schema.json' && $status === 404) {
                if (is_file($path) && ! @unlink($path)) {
                    throw new RuntimeException('无法清理未下载的 COS Schema 文件');
                }

                continue;
            }
            $length = $result['ContentLength'] ?? null;
            if ($status !== 200
                || ! is_int($length) || $length <= 0 || ! is_file($path)
                || filesize($path) !== $length || ! @chmod($path, 0600)) {
                throw new RuntimeException('COS 备份文件未完整下载');
            }
            $crc = $this->responseCrc64($result);
            if ($crc !== null && $crc !== CosCrc64::file($path)) {
                throw new RuntimeException('COS 下载文件 CRC64 校验未通过');
            }
        }

        return $name;
    }

    public function deleteBackup(string $id, string $key): bool
    {
        [$settings] = $this->resolveTarget($id, $key);
        $client = $this->makeClient($settings, interactive: true);
        $args = ['Bucket' => $settings['cos_bucket'], 'Key' => $key];
        $result = $client->deleteObject($args);
        if (($result['@metadata']['statusCode'] ?? null) !== 204) {
            throw new RuntimeException('COS 未确认删除 SQL 备份');
        }

        $args['Key'] = substr($key, 0, -strlen('.sql.gz')).'.schema.json';
        try {
            $result = $client->deleteObject($args);

            return ($result['@metadata']['statusCode'] ?? null) === 204;
        } catch (Throwable) {
            // SQL 已删除，错误信息只报告已确认的结果。
            return false;
        }
    }

    public function validateTarget(string $id, string $key): void
    {
        $this->resolveTarget($id, $key);
    }

    private function resolveTarget(string $id, string $key): array
    {
        $settings = $this->backupSettings->cosListSettings();
        if ($settings === null) {
            throw new RuntimeException('请检查备份设置');
        }
        if (! hash_equals($this->objectId($settings, $key), $id)) {
            throw new RuntimeException('COS 备份位置已变更，请刷新列表');
        }

        $match = $this->matchObject($this->objectPrefix($settings['cos_prefix']), $key);
        if (($match['extension'] ?? null) !== 'sql.gz') {
            throw new RuntimeException('COS 备份对象无效，请刷新列表');
        }

        return [$settings, $match['id']];
    }

    private function objectId(#[\SensitiveParameter] array $settings, string $key): string
    {
        return 'cos:'.hash('sha256', $settings['cos_region']."\0".$settings['cos_bucket']."\0".$key);
    }

    private function matchObject(string $prefix, string $key): ?array
    {
        if (! str_starts_with($key, $prefix)
            || ! preg_match('~\A(?:(?<directory>(?:backup|pre_restore)_\d{8}_\d{6})-[a-f0-9]{16}/)?(?<id>(?<type>backup|pre_restore)_\d{8}_\d{6})\.(?<extension>sql\.gz|schema\.json)\z~', substr($key, strlen($prefix)), $match)
            || ($match['directory'] !== '' && $match['directory'] !== $match['id'])) {
            return null;
        }

        return $match;
    }

    private function objectPrefix(string $prefix): string
    {
        return trim($prefix, '/').'/';
    }

    private function makeClient(#[\SensitiveParameter] array $settings, bool $interactive = false, int $retries = 2): S3Client
    {
        $region = $settings['cos_region'];

        return app(S3Client::class, ['args' => [
            'region' => $region,
            'version' => '2006-03-01',
            'endpoint' => "https://cos.$region.myqcloud.com",
            'credentials' => [
                'key' => $settings['cos_secret_id'],
                'secret' => $settings['cos_secret_key'],
            ],
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => $interactive ? 3 : 10, 'timeout' => $interactive ? 8 : 120, 'allow_redirects' => false],
            'retries' => $interactive ? 0 : $retries,
        ]]);
    }
}
