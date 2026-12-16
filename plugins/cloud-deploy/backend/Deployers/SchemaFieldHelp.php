<?php

namespace Plugins\CloudDeploy\Deployers;

/** 在输出表单目录时补充通用填写说明。产品字段自身的 tip 可覆盖通用说明。 */
final class SchemaFieldHelp
{
    /**
     * @param  list<array<string,mixed>>  $fields
     * @return list<array<string,mixed>>
     */
    public static function forCatalog(string $provider, array $fields): array
    {
        foreach ($fields as $index => $field) {
            $tip = $field['tip'] ?? self::tip($provider, $field);
            if ($tip !== '') {
                $fields[$index]['tip'] = $tip;
            }
        }

        return $fields;
    }

    /** @param array<string,mixed> $field */
    private static function tip(string $provider, array $field): string
    {
        $key = $field['key'];

        return match ($key) {
            'region' => self::region($provider),
            'zone', 'region_id' => '从目标资源的详情页复制区域或资源池 ID，保留原始大小写和连字符。',
            'domain', 'hostname' => '填写云产品中配置的域名，如 cdn.example.com。只填域名，省略协议、端口、路径和末尾斜杠。',
            'domains' => '只填域名，多个用英文逗号分隔，如 a.example.com,b.example.com。',
            'domain_match_pattern' => self::matchMode(array_column($field['options'] ?? [], 'value')),
            'host_match_pattern', 'website_match_pattern' => '指定模式按所填 ID 定位。证书匹配模式按证书覆盖的域名查找，可能更新多个目标。',
            'bucket' => '从对象存储控制台复制桶名，如 my-bucket。访问域名、地域和对象路径分别填写。',
            'endpoint' => match ($provider) {
                'tencent' => '通常留空。指定时填写产品 API 的主机名，省略路径、查询参数和末尾斜杠。',
                'ucloud' => '留空使用 https://api.ucloud.cn。自定义时填写 UCloud API 接入地址。',
                default => '填写对象存储的服务接入地址，如 https://s3.example.com:9000。桶名在部署目标中单独填写。',
            },
            'server_url', 'server' => '填写部署服务可访问的 API 基础地址，包含协议和实际端口，如 https://panel.example.com:8443。内网地址需由管理员放行对应目标。',
            'host' => '填写 iBMC 管理接口的主机名或 IP，可带端口，如 bmc.example.com:443。',
            'url' => '填写由你管理的完整接收地址，包含协议和回调路径。默认请求会携带证书链和私钥。',
            'allow_insecure', 'allow_insecure_connections' => '通常留空以校验服务端证书。确需跳过校验时填 1；内网访问仍需单独放行。',
            'listener_id' => '复制目标实例下接收 TLS 连接的监听器 ID。监听端口和负载均衡实例有各自的标识。',
            'listener_port', 'resource_port', 'site_port' => '填写目标实际监听的数字端口，如 443。',
            'listener_arn' => '复制监听器详情中的完整 ARN，资源段包含 listener/。',
            'load_balancer_arn' => '复制负载均衡器的完整 ARN，资源段包含 loadbalancer/。',
            'certificate_arn' => '从 ACM 复制已有证书的完整 ARN，并核对账号和地域。',
            'certificate_id' => '从当前云平台或面板复制要操作的证书 ID。订单号、证书序列号和指纹都不能代替它。',
            'domain_id' => '从目标产品的域名详情复制 ID。直接输入域名文本无法按 ID 定位。',
            'deploy_target' => '选择要更新的范围。按实例部署可能更新多个监听器；只需更新单项时选择对应的监听器、域名或证书。',
            'is_default' => '启用后，新证书将作为该目标的默认证书，用于没有其他匹配证书的连接。',
            'auto_restart' => '启用后会在安装证书后重启相应服务，管理连接可能短暂中断。',
            'site_names' => '从面板网站列表复制站点名称，多个可用英文逗号分隔。',
            'site_type', 'host_type', 'service_type', 'access_mode', 'domain_type', 'space_provider' => '按目标资源在控制台中实际使用的类型选择，部署只会查找所选类型的资源。',
            'service_version', 'api_version' => '选择目标实例正在使用的 API 版本，不同版本的接口和认证方式可能不同。',
            'access_key_id', 'secret_id' => '复制有权管理目标资源的 API 密钥 ID，并搭配同一组密钥的 Secret。',
            'access_key_secret', 'secret_access_key', 'secret_key', 'access_key_password' => '填写与当前访问密钥配对的密钥值，保留大小写。',
            'access_key' => in_array($provider, ['flexcdn', 'goedge'], true)
                ? '填写与 AccessKey ID 配对的 AccessKey 值。'
                : '填写云平台签发的 AccessKey，搭配同组 SecretKey。',
            'api_key', 'api_secret', 'api_password' => '复制目标平台为 API 访问签发的密钥，确认其账号和权限覆盖要部署的资源。',
            'api_token', 'api_access_token', 'access_token' => '复制目标平台签发的访问令牌，确认其所属账号和操作权限。',
            'api_token_secret' => '填写创建该 API Token 时生成的 Secret，并与上方的令牌标识配对。',
            'username' => '填写能够管理目标资源的登录账号，与密码配套使用。',
            'password' => '填写上方账号在目标平台使用的登录密码。',
            'api_role' => '选择签发这组 API 凭证的账号角色，以使用对应的接口。',
            'auth_method' => match ($provider) {
                'aws' => '在使用实例角色的 EC2 上运行部署服务时可选 IMDSv2，使用固定密钥时选 Access Key。',
                'oraclecloud' => 'API Key 使用下方的签名材料。实例主体或资源主体使用部署服务所在 OCI 环境的身份。',
                default => '选择创建这组凭证时使用的认证方式，并填写该方式对应的字段。',
            },
            'credentials_json', 'service_account_key' => '粘贴完整的服务账号密钥 JSON 对象，保留引号和私钥值中的转义换行。文件名或路径无法用于认证。',
            'private_key' => $provider === 'oraclecloud'
                ? '填写与 OCI 用户公钥指纹对应的签名私钥，包含 PEM 首尾标记。'
                : '填写与 UCloud API 公钥配对的签名私钥。',
            'public_key' => '填写 UCloud API 密钥对中的公钥，需与私钥属于同一组。',
            'private_key_passphrase' => '仅在 API 签名私钥已加密时填写解密口令。',
            'certificate_source' => '选择用于上传证书的 AWS 服务。选择 ACM 时请核对证书地域。',
            'cloud_name' => '按租户所属的 Azure 云环境填写，公有云留空。',
            'certificate_name' => '要给 Key Vault 中的已有证书导入新版本时，填写原证书名称。',
            'project' => '从服务账号 JSON 复制 project_id，或指定该账号有权操作的项目 ID。',
            'location' => '填写 Certificate Manager 使用的位置代码，全局资源填 global。',
            'use_path_style' => '路径寻址把桶名放在服务地址之后，如 https://s3.example.com/my-bucket。',
            'pfx_encoder' => '按导入端支持的加密算法选择，兼容旧系统时先确认它支持的 PFX 格式。',
            'certificate_id_or_desc' => '要替换 DSM 上的证书时，复制已有证书 ID 或能唯一定位它的描述。',
            'resource_type' => '填写一个产品代码；实例标识列表应全部属于该产品。',
            'is_replaced' => '开启后会用新证书材料更新指定旧证书，继续沿用其云证书 ID。',
            'fingerprint' => '复制 OCI 用户 API 密钥详情中带冒号的公钥指纹。',
            'tenancy_ocid', 'user_ocid', 'compartment_ocid' => '复制对应资源的完整 OCID，保留 ocid1. 开头和全部分段。',
            'client_secret' => '复制应用注册中客户端密码的值（Value），并与当前应用 ID 配对。',
            'totp_secret' => '填写设置二步验证时保存的 Base32 种子。登录时临时生成的验证码会过期。',
            'kube_config' => '提供完整 kubeconfig 内容，部署使用 current-context 对应的集群和身份。',
            'token' => '填写访问 Kubernetes API 的令牌值，Authorization 头中的 Bearer 前缀由部署服务添加。',
            'ca_cert' => '填写签发 API Server 证书的 CA 证书 PEM，包含 BEGIN 和 END 标记。',
            'namespace' => '填写应用所在的 Kubernetes 命名空间，如 production。',
            'secret_name' => '填写应用或 Ingress 引用的 Secret 名称。相同命名空间和名称指向同一个 Secret。',
            'secret_type' => '常规 TLS Secret 填 kubernetes.io/tls，并使用 tls.crt 和 tls.key 两个数据键。',
            'secret_annotations', 'secret_labels' => '填写 JSON 对象，如 {"app":"gateway"}，键和值都使用双引号包裹的字符串。',
            'data_key_crt', 'data_key_key', 'data_key_crt_server', 'data_key_crt_intermedia' => '填写 Secret.data 内的键名。不同内容使用不同的键名，以免互相覆盖。',
            'file_format', 'object_key_for_crt' => 'PEM 可分别写入证书链、私钥等内容，至少填一个对象键。PFX 和 JKS 写入单个文件，必须填写证书文件对象键。',
            'object_key_for_key', 'object_key_for_crt_server', 'object_key_for_crt_inter' => '填写桶内的相对对象键。不同证书材料使用不同的键，以免写入同一对象。',
            'signature_version' => '按存储服务支持的签名版本填 v4 或 v2，留空使用 SDK 默认值。',
            'pfx_password' => '设置导出的 PFX 文件密码，导入文件时需要使用同一密码。',
            'jks_alias' => '填写应用读取证书时使用的密钥条目别名。',
            'jks_keypass' => '设置 JKS 中私钥条目的密码，应用读取私钥时需使用相同密码。',
            'jks_storepass' => '设置打开 JKS 密钥库的密码，应用加载文件时需使用相同密码。',
            'method' => '按接收接口选择 POST、PUT、PATCH、DELETE 或 GET。GET 会将数据放入查询参数。',
            'headers' => '格式示例：Content-Type: application/json。每行一个标头，目标设置覆盖凭证中的同名标头。',
            'webhook_data', 'data' => '填写 JSON 对象，可在值中使用 ${CERTIFICATE} 等变量。未配置模板时发送 name、cert 和 privkey。',
            'timeout' => '填写等待回调响应的秒数，例如 30。',
            'instance_id_list' => '按所选产品的实例标识格式填写，例如 CDN 使用加速域名。多个值用英文逗号分隔。',
            'resource_products', 'resource_regions', 'contact_ids' => '多个值用英文逗号分隔，无需 JSON 括号或引号。',
            'resource_ids' => '复制 CAS 部署任务使用的云资源 ID，多个用英文逗号分隔。',
            'resource_product' => '填写 WAF 云产品接入配置中的产品类型代码，并核对对应资源 ID 和端口。',
            'enable_multiple_ssl' => '开启后会保留使用其他签名算法且仍有效的证书，例如部署 RSA 证书时保留有效的 ECC 证书。',
            'vault_name' => '填写 Key Vault 的短名称，如 my-vault，系统会据此生成服务地址。',
            'certificate_path' => '填写 IAM 服务器证书的路径，如 /cloudfront/，使用前后斜杠。',
            'environment' => '按实际要部署的环境填写，先核对是生产环境还是预发布环境。',
            'hub', 'space_name', 'app_name', 'load_balancer_name', 'project_name', 'node_name', 'workspace' => '从目标平台复制资源名称，保留大小写。名称与资源 ID 可能不同。',
            default => str_ends_with($key, '_id')
                ? '从目标平台对应资源的详情页复制 ID，核对所属账号和项目。'
                : '',
        };
    }

    private static function region(string $provider): string
    {
        $example = match ($provider) {
            'tencent' => 'ap-shanghai',
            'baidu' => 'bj',
            'ucloud' => 'cn-bj2',
            'huaweicloud' => 'cn-east-3',
            default => '',
        };

        return '填写该服务使用的地域代码'.($example === '' ? '' : "，例如 $example").'。请从控制台复制代码，省略中文地域名和接入域名。';
    }

    /** @param list<string> $modes */
    private static function matchMode(array $modes): string
    {
        $tips = ['精确匹配按完整域名查找。'];
        if (in_array('wildcard', $modes, true)) {
            $tips[] = '泛域名可填 *.example.com。';
        }
        if (in_array('certsan', $modes, true)) {
            $tips[] = '证书匹配按证书覆盖的域名查找，可能更新多个资源。';
        }

        return implode('', $tips);
    }
}
