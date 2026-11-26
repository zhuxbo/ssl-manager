<?php

use App\Services\Binary\BinaryLocator;
use App\Services\Binary\Exceptions\BinaryNotFoundException;
use App\Services\Order\Utils\ChainVerifier;
use Tests\TestCase;
use Tests\Traits\GeneratesCertChains;

uses(TestCase::class, GeneratesCertChains::class);

/**
 * ChainVerifier 三态签名校验（F2-4 P1-8）。
 *
 * 命令：openssl verify -partial_chain -no_check_time [-vfyopt distid:...(SM2)] -CAfile <inter> <leaf>
 * 判定纪律：stdout 含 ": OK" → 'ok'；含验签否决（verification failed / error N at M depth）→ 'bad'；
 *          其余（不可用/运行性失败/未知输出）→ 'unverifiable'（fail-open）。
 */

// 1. RSA 正链 → 'ok'
test('RSA 正链（CA 签发 leaf）→ ok', function () {
    $chain = $this->makeRsaChain();

    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], $chain['ca'], 'RSA');

    expect($verdict)->toBe('ok');
});

// 2. RSA 错配 intermediate（另一 CA）→ 'bad'
test('RSA 错配 intermediate（同 CN 不同密钥的 CA）→ bad', function () {
    $chain = $this->makeRsaChain('leaf.example.com', 'Test RSA CA Shared');
    // 另造一张同 CN 不同密钥的 CA 作为错配 intermediate
    [, , $wrongCaPem] = $this->makeRsaCa('Test RSA CA Shared');

    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], $wrongCaPem, 'RSA');

    expect($verdict)->toBe('bad');
});

// 3. openssl 不可用（BinaryLocator 抛 BinaryNotFoundException）→ 'unverifiable'（禁 skip）
test('BinaryLocator 抛 BinaryNotFoundException → unverifiable（fail-open）', function () {
    $chain = $this->makeRsaChain();

    $locator = Mockery::mock(BinaryLocator::class);
    $locator->shouldReceive('openssl')->andThrow(new BinaryNotFoundException(
        tool: 'openssl',
        triedPaths: ['/nonexistent'],
        diagnose: ['mock: openssl 不可用'],
    ));

    $verifier = new ChainVerifier($locator);
    $verdict = $verifier->verifyIssued($chain['leaf'], $chain['ca'], 'RSA');

    expect($verdict)->toBe('unverifiable');
});

// 4. SM2 正链 → 'ok'（catch distid 坑的正向硬门 C2）
test('SM2 正链（真实 SM2 CA 签 SM2 leaf，distid 一致）→ ok', function () {
    $chain = $this->makeSm2Chain();

    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], $chain['ca'], 'SM2');

    expect($verdict)->toBe('ok');
});

// 5. SM2 破坏链 → 'bad'（反向硬门，防 distid 使两方向任一出假象）
test('SM2 破坏链（同 CN 错配 CA）→ bad', function () {
    $chain = $this->makeSm2MismatchedChain();

    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], $chain['ca'], 'SM2');

    expect($verdict)->toBe('bad');
});

// 5b. 回归（impl-r1-chain Major）：subject 含 ": OK" 的坏链必须判 bad——
// openssl verify 失败时回显 leaf subject DN，若 subject 含 ": OK" 字样，
// ok 判据先于 bad 判据会被 subject 回显抢先误判通过。可识别否决必须优先。
test('subject 含 ": OK" 字样的坏链 → bad（否决判据优先于 ok 判据）', function () {
    $sharedCn = 'Bad CA For OK Subject';
    // leaf subject CN 故意含 ": OK"（verify 失败回显 "CN = leaf: OK example.com"）
    $chain = $this->makeRsaChain('leaf: OK example.com', $sharedCn);
    [, , $wrongCaPem] = $this->makeRsaCa($sharedCn);

    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], $wrongCaPem, 'RSA');

    expect($verdict)->toBe('bad');
});

// 6. 多级 bundle 正链（签发 inter 不在首位）→ 'ok'（catch I1）
test('多级 bundle 正链（签发 CA 不在 bundle 首位）→ ok', function () {
    $chain = $this->makeRsaChainWithBundle();

    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], $chain['ca'], 'RSA');

    expect($verdict)->toBe('ok');
});

// 7. 运行性失败（openssl 输出为空/不可解析）→ 'unverifiable'（三态纪律）
test('openssl 输出不可解析（intermediate 非法 PEM）→ unverifiable', function () {
    $chain = $this->makeRsaChain();

    // intermediate 传入垃圾串：openssl 既不输出 ": OK" 也不输出验签否决 → 归 unverifiable
    $verdict = app(ChainVerifier::class)->verifyIssued($chain['leaf'], 'not-a-valid-pem-garbage', 'RSA');

    expect($verdict)->toBe('unverifiable');
});

// 8. 过期链 + -no_check_time → 'ok'（边界固化：门禁只验签发关系不验有效期）
test('过期链 + -no_check_time → ok（不验有效期）', function () {
    $leafPem = file_get_contents(base_path('tests/Fixtures/expired_rsa_leaf.pem'));
    $caPem = file_get_contents(base_path('tests/Fixtures/expired_rsa_ca.pem'));

    $verdict = app(ChainVerifier::class)->verifyIssued($leafPem, $caPem, 'RSA');

    expect($verdict)->toBe('ok');
});

// 9. normalizeChain + inspectChain：复现 RapidSSL G5 乱序 4 证书包规整与顺序校验
test('normalizeChain 将乱序 4 证书包规整为有序 2 证书链并剔除自签根，inspectChain 精准判别顺序', function () {
    $g5 = $this->makeCrossSignedG5RsaChain();

    $disordered = implode("\n", [
        $g5['cross_signed_root_g5'],
        $g5['self_signed_root_g5'],
        $g5['ica'],
        $g5['global_root'],
    ]);

    expect(ChainVerifier::inspectChain($g5['leaf'], $disordered, 'RSA'))->toBe('bad');

    $normalized = ChainVerifier::normalizeChain($g5['leaf'], $disordered, 'RSA');
    $expected = $g5['ica']."\n".$g5['cross_signed_root_g5'];

    expect($normalized)->toBe($expected)
        ->and(ChainVerifier::inspectChain($g5['leaf'], $normalized, 'RSA'))->toBe('ok');

    // 有序存量链末尾带自签根 → inspectChain 允许保留，不误伤
    $orderedWithRoot = implode("\n", [$g5['ica'], $g5['cross_signed_root_g5'], $g5['global_root']]);
    expect(ChainVerifier::inspectChain($g5['leaf'], $orderedWithRoot, 'RSA'))->toBe('ok');

    // 自签根夹在中间或重复证书 → bad
    $rootInMiddle = implode("\n", [$g5['ica'], $g5['self_signed_root_g5'], $g5['cross_signed_root_g5']]);
    expect(ChainVerifier::inspectChain($g5['leaf'], $rootInMiddle, 'RSA'))->toBe('bad')
        ->and(ChainVerifier::inspectChain($g5['leaf'], $g5['ica']."\n".$g5['ica'], 'RSA'))->toBe('bad');
});

test('extractAki 兼容 OpenSSL 1.x/3.x 单行与多行（含或不含 keyid 前缀、忽略 serial 行）', function () {
    $ref = new ReflectionMethod(ChainVerifier::class, 'extractAki');
    $hex = '89:6C:A0:13:7C:F8:D7:CA:FC:67:B7:F2:82:1C:4D:8A:EE:67:23:68';
    $expected = '896ca0137cf8d7cafc67b7f2821c4d8aee672368';

    // 1) 带 keyid: + DirName + serial 多行
    expect($ref->invoke(null, ['extensions' => [
        'authorityKeyIdentifier' => "keyid:$hex\nDirName:/CN=Test CA\nserial:0A:14:62:02:D0:FA:E7:46",
    ]]))->toBe($expected);

    // 2) OpenSSL 3.x 无 keyid: 前缀 + DirName + serial 多行
    expect($ref->invoke(null, ['extensions' => [
        'authorityKeyIdentifier' => "$hex\nDirName:/CN=Test CA\nserial:0A:14:62:02:D0:FA:E7:46:B3:EA:89:13:5D:F6:F1:52",
    ]]))->toBe($expected);

    // 3) 仅 DirName + serial（无 keyid）→ 不误匹配 serial，返回空串
    expect($ref->invoke(null, ['extensions' => [
        'authorityKeyIdentifier' => "DirName:/CN=Test CA\nserial:0A:14:62:02:D0:FA:E7:46:B3:EA:89:13:5D:F6:F1:52",
    ]]))->toBe('');
});
