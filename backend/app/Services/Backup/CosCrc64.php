<?php

declare(strict_types=1);

namespace App\Services\Backup;

use RuntimeException;

final class CosCrc64
{
    public static function file(string $path): string
    {
        static $table = null;
        $table ??= self::table();
        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new RuntimeException('无法读取本地备份校验值');
        }

        $crc = -1;
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1048576);
                if ($chunk === false) {
                    throw new RuntimeException('无法读取本地备份校验值');
                }
                $length = strlen($chunk);
                for ($i = 0; $i < $length; $i++) {
                    $crc = $table[($crc ^ ord($chunk[$i])) & 0xFF] ^ (($crc >> 8) & 0x00FFFFFFFFFFFFFF);
                }
            }
        } finally {
            fclose($stream);
        }

        return sprintf('%u', ~$crc);
    }

    private static function table(): array
    {
        // COS 使用反射的 ECMA 多项式，初值和最终异或均为全 1。
        $polynomial = -3932672073523589310; // 0xc96c5795d7870f42 的有符号表示
        $table = [];
        for ($byte = 0; $byte < 256; $byte++) {
            $value = $byte;
            for ($bit = 0; $bit < 8; $bit++) {
                $shifted = ($value >> 1) & PHP_INT_MAX;
                $value = ($value & 1) === 1 ? $shifted ^ $polynomial : $shifted;
            }
            $table[$byte] = $value;
        }

        return $table;
    }
}
