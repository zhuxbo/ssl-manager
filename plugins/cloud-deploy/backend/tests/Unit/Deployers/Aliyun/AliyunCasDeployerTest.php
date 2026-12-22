<?php

use AlibabaCloud\SDK\Cas\V20200407\Cas;
use AlibabaCloud\SDK\Cas\V20200407\Models\GetUserCertificateDetailResponse;
use AlibabaCloud\SDK\Cas\V20200407\Models\GetUserCertificateDetailResponseBody;
use AlibabaCloud\SDK\Cas\V20200407\Models\UploadUserCertificateResponse;
use AlibabaCloud\SDK\Cas\V20200407\Models\UploadUserCertificateResponseBody;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunAlbDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunApigwDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunCasDeployDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunCasDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunCasUploader;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunCdnDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunDcdnDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunDdosproDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunEsaDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunEsaSaasDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunGaDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunMseDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunNlbDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunProvider;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunVodDeployer;
use Plugins\CloudDeploy\Deployers\Aliyun\AliyunWafDeployer;
use Plugins\CloudDeploy\Support\OutboundDestinationException;
use Plugins\CloudDeploy\Support\OutboundDestinationPolicy;
use Tests\TestCase;

uses(TestCase::class);

test('阿里云 CAS（仅上传）走证书服务、product=cas', function () {
    $deployer = new AliyunCasDeployer;
    expect($deployer->provider())->toBe('aliyun');
    expect($deployer->product())->toBe('cas');
    expect($deployer->usesRemoteCertStore())->toBeTrue();
    expect($deployer->certUploader())->toBeInstanceOf(AliyunCasUploader::class);
    expect($deployer->certUploader()->storeKind())->toBe('cas');
    expect($deployer->certUploader(['region' => 'ap-southeast-1'])->storeKind())->toBe('cas:ap-southeast-1');
});

test('纯上传仅暴露官方 region 配置', function () {
    $schema = collect((new AliyunCasDeployer)->configSchema())->keyBy('key');
    expect($schema)->toHaveKey('region');
    expect($schema['region']['required'])->toBeFalse();
});

test('CAS uploader 把 config.region 传入 client 构造缝', function () {
    $seen = new stdClass;
    $deployer = new class($seen) extends AliyunCasDeployer
    {
        public function __construct(private stdClass $seen) {}

        protected function makeClient(string $kind, array $credentials): object
        {
            $this->seen->region = $credentials['region'] ?? null;

            return Mockery::mock(Cas::class)
                ->shouldReceive('uploadUserCertificate')->andReturn(
                    new UploadUserCertificateResponse(['body' => new UploadUserCertificateResponseBody(['certId' => 1])])
                )->getMock()
                ->shouldReceive('getUserCertificateDetail')->andReturn(
                    new GetUserCertificateDetailResponse(['body' => new GetUserCertificateDetailResponseBody(['certIdentifier' => '1-ap-southeast-1'])])
                )->getMock();
        }
    };

    $deployer->certUploader(['region' => 'ap-southeast-1'])->upload('C', 'K', 'CH', [
        'access_key_id' => 'AK', 'access_key_secret' => 'SK',
    ]);
    expect($seen->region)->toBe('ap-southeast-1');
});

test('Aliyun 凭证暴露可选资源组且 CAS 上传透传 resourceGroupId', function () {
    $schema = collect((new AliyunProvider)->credentialSchema())->keyBy('key');
    expect($schema)->toHaveKey('resource_group_id');
    expect($schema['resource_group_id']['required'])->toBeFalse();

    $captured = null;
    $cas = Mockery::mock(Cas::class);
    $cas->shouldReceive('uploadUserCertificate')->once()->andReturnUsing(function ($request) use (&$captured) {
        $captured = $request;

        return new UploadUserCertificateResponse(['body' => new UploadUserCertificateResponseBody(['certId' => 123])]);
    });
    $cas->shouldReceive('getUserCertificateDetail')->once()->andReturn(
        new GetUserCertificateDetailResponse(['body' => new GetUserCertificateDetailResponseBody(['certIdentifier' => '123-cn-hangzhou'])])
    );

    $uploader = new AliyunCasUploader(fn () => $cas);
    $uploader->upload('CERT', 'KEY', 'CHAIN', [
        'access_key_id' => 'AK',
        'access_key_secret' => 'SK',
        'resource_group_id' => 'rg-acfmxazb4ph6aiy',
    ]);

    expect($captured->resourceGroupId)->toBe('rg-acfmxazb4ph6aiy');
});

test('bind 为 no-op：上传已由 RemoteCertStore 完成，无后续动作不抛异常', function () {
    $deployer = new class extends AliyunCasDeployer
    {
        protected function makeClient(string $kind, array $credentials): object
        {
            return new stdClass; // bind 不触达 client
        }
    };

    $deployer->bind('123456-cn-hangzhou', ['access_key_id' => 'AK', 'access_key_secret' => 'SK'], []);
    expect($deployer->touchedConfigKeys())->toBe([]); // 未读任何 config
});

test('CAS 出站校验错误保留安全原因而不暴露原始地址', function (string $reason, string $message) {
    $uploader = new AliyunCasUploader(fn () => throw new OutboundDestinationException($reason));
    expect(fn () => $uploader->upload('CERT', 'KEY', 'CHAIN', []))
        ->toThrow(RuntimeException::class, $message);
})->with([
    ['dns_resolution_failed', '目标域名 DNS 解析失败'],
    ['private_not_allowed', '目标私网地址未获授权'],
    ['forbidden_address', '目标解析到禁止访问的 IP 地址'],
    ['mixed_address_scope', '目标同时解析到公网和私网地址'],
    ['invalid_official_host', '目标域名格式无效'],
    ['https://secret.example/?token=SECRET', '目标地址无效'],
]);

test('所有阿里云 CAS 系部署器均按国内站/国际站归一 storeKind 与 CAS 接入点', function (string $deployerClass) {
    app()->instance(OutboundDestinationPolicy::class, new OutboundDestinationPolicy(fn () => ['93.184.216.34'], []));
    $deployer = new $deployerClass;

    expect($deployer->certUploader(['region' => ''])->storeKind())->toBe('cas');
    expect($deployer->certUploader(['region' => 'cn-shanghai'])->storeKind())->toBe('cas');
    expect($deployer->certUploader(['region' => 'cn-beijing'])->storeKind())->toBe('cas');
    expect($deployer->certUploader(['region' => 'ap-southeast-1'])->storeKind())->toBe('cas:ap-southeast-1');
    expect($deployer->certUploader(['region' => 'eu-central-1'])->storeKind())->toBe('cas:ap-southeast-1');

    $makeClient = new ReflectionMethod($deployer, 'makeClient');
    $cnClient = $makeClient->invoke($deployer, 'cas', ['access_key_id' => 'AK', 'access_key_secret' => 'SK', 'region' => 'cn-shanghai']);
    $intlClient = $makeClient->invoke($deployer, 'cas', ['access_key_id' => 'AK', 'access_key_secret' => 'SK', 'region' => 'eu-central-1']);

    $cnEndpoint = (new ReflectionProperty($cnClient, '_endpoint'))->getValue($cnClient);
    $intlEndpoint = (new ReflectionProperty($intlClient, '_endpoint'))->getValue($intlClient);

    expect($cnEndpoint)->toBe('cas.aliyuncs.com');
    expect($intlEndpoint)->toBe('cas.ap-southeast-1.aliyuncs.com');
})->with([
    AliyunAlbDeployer::class,
    AliyunApigwDeployer::class,
    AliyunCasDeployDeployer::class,
    AliyunCasDeployer::class,
    AliyunCdnDeployer::class,
    AliyunDcdnDeployer::class,
    AliyunDdosproDeployer::class,
    AliyunEsaDeployer::class,
    AliyunEsaSaasDeployer::class,
    AliyunGaDeployer::class,
    AliyunMseDeployer::class,
    AliyunNlbDeployer::class,
    AliyunVodDeployer::class,
    AliyunWafDeployer::class,
]);
