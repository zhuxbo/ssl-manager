<?php

declare(strict_types=1);

namespace App\Services\Order\Utils;

use App\Services\Binary\BinaryLocator;
use App\Services\Binary\Exceptions\BinaryNotFoundException;
use Illuminate\Support\Facades\File;

/**
 * 证书链规整与签名校验（F2-4 P1-8，服务端侧）：
 * 1. normalizeChain：纯内存 PHP OpenSSL，将上游返回的乱序/含自签根 bundle 以 leaf 为起点整理为
 *    规范有序中间链（[直接签发 CA, 交叉签发 CA, ...]，去重并剥离非直接签发者的自签名根证书）；
 * 2. inspectChain：纯内存 PHP OpenSSL（零 exec），校验首块直接签发 leaf 且多证逐级连通、无重复/中间自签根；
 * 3. verifyIssued：OpenSSL CLI 三态门禁（含 SM2 gmOpenssl + distid，fail-open）：
 *    - 'ok'           ：openssl 可用且签名校验通过 → 照常写链。
 *    - 'bad'          ：openssl 可用且明确验签否决 → 拒写坏链（落既有缺链→approving→重 sync 自愈闭环）+ 告警。
 *    - 'unverifiable' ：openssl 不可用 / 运行性失败 / 输出不可解析 → fail-open 放行写链 + 响亮告警。
 */
class ChainVerifier
{
    /**
     * GM/T 国密标准用户标识（与 CsrUtil::generateSM2 的 -sigopt distid 生成侧同值）。
     */
    private const SM2_DISTID = '1234567812345678';

    /**
     * 最近一次 openssl 原始输出（供调用方 Log::error 记录精确原因；
     * 携密安全：只进 Log，绝不进 system_alert / notifications.data）。
     */
    private string $lastOutput = '';

    /**
     * 进程内已确证有序合法的存量链哈希（issuer => sha256(trimmedPem)，上限 256 条）。
     * 内容寻址：DB 存量一旦变化哈希自动失配，无跨请求/跨测试陈旧污染风险。
     *
     * @var array<string, string>
     */
    private static array $verifiedHealthyHashes = [];

    public function __construct(private readonly BinaryLocator $binaryLocator) {}

    /**
     * 判断某 issuer 的存量链内容是否已在本进程确证为健康。
     */
    public static function isMarkedHealthy(string $issuer, string $trimmedPem): bool
    {
        return isset(self::$verifiedHealthyHashes[$issuer])
            && self::$verifiedHealthyHashes[$issuer] === hash('sha256', $trimmedPem);
    }

    /**
     * 记录某 issuer 的存量链内容已通过健康检查。
     */
    public static function markHealthy(string $issuer, string $trimmedPem): void
    {
        if ($issuer === '' || $trimmedPem === '') {
            return;
        }

        if (count(self::$verifiedHealthyHashes) >= 256) {
            self::$verifiedHealthyHashes = [];
        }

        self::$verifiedHealthyHashes[$issuer] = hash('sha256', $trimmedPem);
    }

    /**
     * 纯内存规整中间证书链：以 leaf 为起点按签发关系严格排序、去重，并剥离非直接签发者的自签名根证书。
     *
     * 无法解析为 X.509 或找不到 leaf 的直接签发者时，原样返回，交由下游门禁判定。
     * 若输入本身已是规范有序且无冗余证书，保留原始换行形态。
     */
    public static function normalizeChain(string $leafPem, string $intermediatePem, string $alg = ''): string
    {
        $raw = str_replace("\r\n", "\n", trim($intermediatePem));
        if ($raw === '') {
            return '';
        }

        $blocks = self::splitPemBlocks($raw);
        if ($blocks === []) {
            return str_replace("\r\n", "\n", $intermediatePem);
        }

        $leafInfo = @openssl_x509_parse($leafPem);
        if (! is_array($leafInfo)) {
            return str_replace("\r\n", "\n", $intermediatePem);
        }

        $pool = [];
        $seen = [];
        foreach ($blocks as $block) {
            $normalizedBlock = str_replace("\r\n", "\n", trim($block));
            $info = @openssl_x509_parse($normalizedBlock);
            if (! is_array($info)) {
                return str_replace("\r\n", "\n", $intermediatePem);
            }

            $fp = self::blockFingerprint($normalizedBlock);
            if (isset($seen[$fp])) {
                continue;
            }
            $seen[$fp] = true;

            $pool[] = [
                'pem' => $normalizedBlock,
                'subject' => $info['subject'] ?? [],
                'issuer' => $info['issuer'] ?? [],
                'ski' => self::extractSki($info),
                'aki' => self::extractAki($info),
                'self_signed' => self::isSelfSignedParsed($normalizedBlock, $info, $alg),
                'sm2' => self::isSm2Cert($info, $alg),
            ];
        }

        $ordered = [];
        $used = [];
        $currentPem = $leafPem;
        $currentIssuer = $leafInfo['issuer'] ?? [];
        $currentAki = self::extractAki($leafInfo);
        $currentIsSm2 = self::isSm2Cert($leafInfo, $alg);
        $maxDepth = min(count($pool), 8);

        for ($depth = 0; $depth < $maxDepth; $depth++) {
            $chosenIndex = self::pickIssuerCandidate(
                $pool,
                $used,
                $currentPem,
                $currentIssuer,
                $currentAki,
                $currentIsSm2
            );

            if ($chosenIndex === null) {
                break;
            }

            $chosen = $pool[$chosenIndex];

            // 已有直接中间证书后遇到自签名根证书即停止：不把 Trust Anchor 拼进 intermediate_cert。
            if ($ordered !== [] && $chosen['self_signed']) {
                break;
            }

            $ordered[] = $chosen['pem'];
            $used[$chosenIndex] = true;

            if ($chosen['self_signed']) {
                break;
            }

            $currentPem = $chosen['pem'];
            $currentIssuer = $chosen['issuer'];
            $currentAki = $chosen['aki'];
            $currentIsSm2 = $chosen['sm2'];
        }

        if ($ordered === []) {
            return str_replace("\r\n", "\n", $intermediatePem);
        }

        if (count($ordered) === count($blocks)) {
            $unchanged = true;
            foreach ($ordered as $idx => $pem) {
                if ($pem !== str_replace("\r\n", "\n", trim($blocks[$idx]))) {
                    $unchanged = false;
                    break;
                }
            }
            if ($unchanged) {
                return str_replace("\r\n", "\n", $intermediatePem);
            }
        }

        return implode("\n", $ordered);
    }

    /**
     * 轻量纯内存证书链结构与签名检查（零 exec）：
     * 检查首块是否直接签发 leaf、多证时是否逐级连通、无重复且末尾之前无自签根。
     *
     * 返回：
     * - 'ok'           ：非 SM2 证书链在内存中通过完整顺序与签名校验
     * - 'bad'          ：明确乱序、首块未签发 leaf、链路断裂、存在重复或中间自签根
     * - 'unverifiable' ：SM2、非标准 PEM 占位或 PHP openssl 无法判定（交由调用方按策略处理）
     */
    public static function inspectChain(string $leafPem, string $intermediatePem, string $alg = ''): string
    {
        $blocks = self::splitPemBlocks($intermediatePem);
        if ($blocks === []) {
            return 'unverifiable';
        }

        $leafInfo = @openssl_x509_parse($leafPem);
        if (! is_array($leafInfo)) {
            return 'unverifiable';
        }

        $isSm2 = self::isSm2Cert($leafInfo, $alg);
        $canCryptoVerify = ! $isSm2 && function_exists('openssl_x509_verify');

        if ($canCryptoVerify) {
            $first = @openssl_x509_verify($leafPem, $blocks[0]);
            if ($first === 0) {
                return 'bad';
            }
            if ($first !== 1) {
                return 'unverifiable';
            }
        } else {
            // SM2 或缺少 openssl_x509_verify：用 DN + AKI/SKI 检查首块顺序，不制造假 ok
            $firstInfo = @openssl_x509_parse($blocks[0]);
            if (! is_array($firstInfo)) {
                return 'unverifiable';
            }
            if (($leafInfo['issuer'] ?? []) !== [] && ($firstInfo['subject'] ?? []) != ($leafInfo['issuer'] ?? [])) {
                return 'bad';
            }
            $leafAki = self::extractAki($leafInfo);
            $firstSki = self::extractSki($firstInfo);
            if ($leafAki !== '' && $firstSki !== '' && $leafAki !== $firstSki) {
                return 'bad';
            }
        }

        if (count($blocks) === 1) {
            return $canCryptoVerify ? 'ok' : 'unverifiable';
        }

        $seen = [self::blockFingerprint($blocks[0]) => true];
        $count = count($blocks);
        $prevInfo = @openssl_x509_parse($blocks[0]);

        for ($i = 0; $i < $count - 1; $i++) {
            $nextFp = self::blockFingerprint($blocks[$i + 1]);
            if (isset($seen[$nextFp])) {
                return 'bad';
            }
            $seen[$nextFp] = true;

            $currInfo = is_array($prevInfo) ? $prevInfo : @openssl_x509_parse($blocks[$i]);
            $nextInfo = @openssl_x509_parse($blocks[$i + 1]);
            if (is_array($currInfo) && self::isSelfSignedParsed($blocks[$i], $currInfo, $alg)) {
                return 'bad';
            }

            if ($canCryptoVerify) {
                $link = @openssl_x509_verify($blocks[$i], $blocks[$i + 1]);
                if ($link === 0) {
                    return 'bad';
                }
                if ($link !== 1) {
                    return 'unverifiable';
                }
            } elseif (is_array($currInfo) && is_array($nextInfo)) {
                if (($currInfo['issuer'] ?? []) !== [] && ($nextInfo['subject'] ?? []) != ($currInfo['issuer'] ?? [])) {
                    return 'bad';
                }
                $currAki = self::extractAki($currInfo);
                $nextSki = self::extractSki($nextInfo);
                if ($currAki !== '' && $nextSki !== '' && $currAki !== $nextSki) {
                    return 'bad';
                }
            }

            $prevInfo = $nextInfo;
        }

        return $canCryptoVerify ? 'ok' : 'unverifiable';
    }

    /**
     * 校验 intermediate 是否签发了 leaf。
     *
     * @param  string  $leafPem  叶证书 PEM
     * @param  string  $intermediatePem  中间证书 PEM（可为多证书 bundle）
     * @param  string  $alg  签名算法（parseCert 的 encryption_alg；'SM2' 走 gmOpenssl + distid）
     * @return string 'ok' | 'bad' | 'unverifiable'
     */
    public function verifyIssued(string $leafPem, string $intermediatePem, string $alg): string
    {
        $this->lastOutput = '';

        $isSm2 = strtoupper($alg) === 'SM2';

        // 解析二进制：SM2 走 gmOpenssl，其余走系统 openssl；不可用 → unverifiable（fail-open）
        try {
            $openssl = $isSm2 ? $this->binaryLocator->gmOpenssl() : $this->binaryLocator->openssl();
        } catch (BinaryNotFoundException $e) {
            $this->lastOutput = 'openssl 不可用: '.$e->getMessage();

            return 'unverifiable';
        }

        $tempDir = storage_path('app/chain-verify/'.bin2hex(random_bytes(8)));
        File::ensureDirectoryExists($tempDir, 0700);
        $leafFile = $tempDir.'/leaf.pem';
        $interFile = $tempDir.'/inter.pem';

        try {
            if (@file_put_contents($leafFile, $leafPem) === false
                || @file_put_contents($interFile, $intermediatePem) === false) {
                $this->lastOutput = '临时文件写入失败';

                return 'unverifiable';
            }

            $cmd = escapeshellarg($openssl).' verify -partial_chain -no_check_time';
            if ($isSm2) {
                $cmd .= ' -vfyopt distid:'.self::SM2_DISTID;
            }
            $cmd .= ' -CAfile '.escapeshellarg($interFile).' '.escapeshellarg($leafFile);

            // exec 无显式超时（观察项）：openssl verify 是纯本地毫秒级操作（无网络，-no_check_time
            // 亦不拉 CRL/OCSP），挂死概率极低；且门禁在 DB 锁外，TaskJob 路径有 worker --timeout、
            // FPM 路径有 request_terminate_timeout 外层兜底，不会无限持锁/挂死。
            $output = [];
            $code = null;
            @exec($cmd.' 2>&1', $output, $code);
            $text = trim(implode("\n", $output));
            $this->lastOutput = $text;

            // 三态判定（不以 exit code 为准：OpenSSL ≤1.0.x verify 失败仍 exit 0，字符串判据对任何版本都不出假 ok）。
            // 可识别否决必须先于 ok 判据：verify 失败时回显 leaf subject DN，若 subject 恰含 ": OK" 字样
            // （如 O=Acme: OK Ltd），ok 判据先行会被 subject 回显抢先、坏链误判通过；
            // 而成功输出仅一行 "<file>: OK"、不回显 subject，否决判据先行不会误伤正链。
            if (str_contains($text, 'verification failed') || preg_match('/error \d+ at \d+ depth/', $text) === 1) {
                return 'bad';
            }

            if (str_contains($text, ': OK')) {
                return 'ok';
            }

            // 未知输出（空 / 加载失败 / exec 未跑起来）一律 unverifiable → fail-open
            return 'unverifiable';
        } finally {
            File::deleteDirectory($tempDir);
        }
    }

    /**
     * 最近一次 openssl 原始输出（调用方 Log::error 用；不得进 system_alert）。
     */
    public function lastOutput(): string
    {
        return $this->lastOutput;
    }

    /**
     * @param  list<array{pem: string, subject: array<mixed>, issuer: array<mixed>, ski: string, aki: string, self_signed: bool, sm2: bool}>  $pool
     * @param  array<int, true>  $used
     * @param  array<mixed>  $currentIssuer
     */
    private static function pickIssuerCandidate(
        array $pool,
        array $used,
        string $currentPem,
        array $currentIssuer,
        string $currentAki,
        bool $currentIsSm2
    ): ?int {
        $dnMatched = [];
        $others = [];

        foreach ($pool as $index => $cand) {
            if (isset($used[$index])) {
                continue;
            }

            $dnMatches = $currentIssuer !== [] && $cand['subject'] == $currentIssuer;
            if ($dnMatches) {
                $dnMatched[] = $index;
            } else {
                $others[] = $index;
            }
        }

        $rank = static function (int $a, int $b) use ($pool, $currentAki): int {
            $ca = $pool[$a];
            $cb = $pool[$b];

            if ($ca['self_signed'] !== $cb['self_signed']) {
                return $ca['self_signed'] ? 1 : -1;
            }

            if ($currentAki !== '') {
                $aKeyMatch = $ca['ski'] !== '' && $ca['ski'] === $currentAki;
                $bKeyMatch = $cb['ski'] !== '' && $cb['ski'] === $currentAki;
                if ($aKeyMatch !== $bKeyMatch) {
                    return $aKeyMatch ? -1 : 1;
                }
            }

            return $a <=> $b;
        };

        usort($dnMatched, $rank);
        usort($others, $rank);

        $canCryptoVerify = ! $currentIsSm2 && function_exists('openssl_x509_verify');

        foreach ($dnMatched as $index) {
            $cand = $pool[$index];
            if ($canCryptoVerify && ! $cand['sm2']) {
                $result = @openssl_x509_verify($currentPem, $cand['pem']);
                if ($result === 1) {
                    return $index;
                }
                if ($result === 0) {
                    continue;
                }
            }

            if ($currentAki === '' || $cand['ski'] === '' || $currentAki === $cand['ski']) {
                return $index;
            }
        }

        if ($canCryptoVerify) {
            foreach ($others as $index) {
                $cand = $pool[$index];
                if ($cand['sm2']) {
                    continue;
                }
                if (@openssl_x509_verify($currentPem, $cand['pem']) === 1) {
                    return $index;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function splitPemBlocks(string $pem): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $pem, $matches);

        return $matches[0];
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private static function isSelfSignedParsed(string $pem, array $info, string $alg = ''): bool
    {
        $subject = $info['subject'] ?? [];
        $issuer = $info['issuer'] ?? [];
        if ($subject === [] || $subject != $issuer) {
            return false;
        }

        $ski = self::extractSki($info);
        $aki = self::extractAki($info);
        if ($ski !== '' && $aki !== '' && $ski !== $aki) {
            return false;
        }

        if (! self::isSm2Cert($info, $alg) && function_exists('openssl_x509_verify')) {
            return @openssl_x509_verify($pem, $pem) === 1;
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private static function isSm2Cert(array $info, string $alg = ''): bool
    {
        if (strtoupper($alg) === 'SM2') {
            return true;
        }

        $sig = strtoupper((string) ($info['signatureTypeSN'] ?? ''));

        return str_contains($sig, 'SM2') || $sig === 'UNDEF';
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private static function extractSki(array $info): string
    {
        $raw = (string) ($info['extensions']['subjectKeyIdentifier'] ?? '');
        if ($raw === '') {
            return '';
        }

        return strtolower(preg_replace('/[^0-9a-fA-F]/', '', $raw) ?? '');
    }

    /**
     * @param  array<string, mixed>  $info
     */
    private static function extractAki(array $info): string
    {
        $raw = (string) ($info['extensions']['authorityKeyIdentifier'] ?? '');
        if ($raw === '') {
            return '';
        }

        if (preg_match('/^\s*(?:keyid:\s*)?([0-9a-fA-F]{2}(?::[0-9a-fA-F]{2}){7,})\s*$/mi', $raw, $m)) {
            return strtolower(str_replace(':', '', $m[1]));
        }

        return '';
    }

    private static function blockFingerprint(string $pem): string
    {
        return hash('sha256', preg_replace('/\s+/', '', $pem) ?? $pem);
    }
}
