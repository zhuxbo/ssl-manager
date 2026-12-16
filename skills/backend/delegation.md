# 委托验证与 S/MIME 字段

## S/MIME 验证字段要求（Certum，防回归）

按 Certum API User Guide 5.18 + **实测**，S/MIME 四种细分字段要求 —— **关键：除 `mailbox` 外都需要联系人（contact → requestorInfo），`organization` 也不例外**：

| 类型（产品 code 含） | email | 联系人 contact | 企业 organization | 证书 CN       |
| -------------------- | ----- | -------------- | ----------------- | ------------- |
| `mailbox`            | 必填  | —              | —                 | email（自动） |
| `individual`         | 必填  | 必填           | —                 | 联系人姓名    |
| `sponsor`            | 必填  | 必填           | 必填              | 联系人姓名    |
| `organization`       | 必填  | 必填           | 必填              | 组织名        |

**`requestorInfo`（谁发起申请）≠ 证书主体（subject）**：§3.2.4「organization 仅验证 the organization、不验证 subscriber」说的是**证书主体**——org 证书 CN=组织名、主体里不放个人 givenName/surname；但请求 payload 里的 `requestorInfo`（firstName/lastName/email）是「申请人」信息，Certum 对所有非 mailbox 类型**一律强制**，与证书主体是两码事。

**踩坑（勿重蹈）**：曾误把 §3.2.4「不验证 subscriber」当成「不需要联系人」，去掉 organization 的 contact 收集 → 实测提交被 Certum 拒单（`requestorInfo/email|firstName|lastName` 缺失，错误码 1053/1054/1055），已回退。**organization 必须收联系人**，校验/组装/前端与 sponsor 一致。

落点（非 mailbox 四类一致，都要 contact）：

- 校验：`ValidatorUtil::validateSMIMEParams` 的 `case 'organization'` 校验 contact + organization（与 sponsor 同）
- 组装：`ActionTrait::getApplyInformation` 的 `$needContact` 含 `['individual','sponsor','organization']`
- 前端：`OrganizationEditor` 联系人区块对所有 SMIME（非 mailbox）/ OV·EV SSL / codesign / docsign 均显示且必填
- 上游 gateway 对端：certum `getNewParams` 对所有非 mailbox SMIME `needExtendedParams=true`，从 `contact` 构造 `requestorInfo`（firstName/lastName/email），为空则 Certum 1053/1054/1055 拒单
- 文档签名（docsign）：Certum 仅 OV 一种（无 individual/sponsor 细分），CN 可个人名或组织名，但组织验证始终必须

---

## 委托验证

### 多代理域设置与 DNS provider

委托配置使用独立的 `delegation` 设置组，配置项平铺存储：

- `delegationDomain` 是手工新订单及新建委托记录初始指引使用的代理域名。
- 每个代理域有一个 `array` 类型设置，key 仅作为设置项标识，不参与域名匹配，可以保留或修改配置键名，但不能占用默认域的保留键名。value 内的 `domain` 是域名身份，先按项目 IDNA 规则转为 ASCII，再转小写、去末尾点并校验 DNS 总长/label；Unicode 与等价 Punycode 归一为同一域。provider 字段和凭据直接平铺在同一数组内。
- Tencent 配置形如 `{domain, provider: "tencent", secretId, secretKey}`；Cloudflare 配置形如 `{domain, provider: "cloudflare", zoneId, apiToken}`；Aliyun 配置形如 `{domain, provider: "aliyun", accessKeyId, accessKeySecret}`。`DelegationDnsProviderFactory` 按 `provider` 路由，三者都通过统一的 TXT upsert、枚举和删除接口工作。Cloudflare 直接调用必要 HTTP 接口；Tencent 只保留一个 TC3 签名器并直接调用 DNSPod 的 `DescribeRecordList`、`CreateTXTRecord`、`DeleteRecord`，请求不携带 DNSPod 不需要的 Region；Aliyun 只保留一个 AliDNS RPC HMAC-SHA1 签名器并调用 `DescribeDomainRecords`、`AddDomainRecord`、`DeleteDomainRecord`，不得引入三家完整 SDK。
- 只有 domain、provider 和该 provider 必填凭据全部有效的配置才进入运行时；单域读取和全域枚举统一按规范化 domain 匹配。重复域按设置 ID 保留首个完整配置，后续重复项由配置诊断报告错误。`domain` 为空的数组项视为未启用草稿，既不进入运行配置也不作为畸形配置告警；已经填写 domain 但凭据不完整的项仍排除运行时，并由配置诊断报告错误。

Seeder 首次创建“域名委托”设置组时，按数据库中“证书接口”组的当前权重插入其后；目标权重被占用时才将该位置及其后的组整体后移。后续重跑不修改任何已有设置组权重，保留管理员排序。Seeder 并幂等创建空的 `delegationDomain`；完成旧配置迁移后，再为尚无非空域配置的 provider 补充对应的 `tencent`、`cloudflare`、`aliyun` 空凭据示例。已有 provider 配置即使凭据尚未补全，也不再添加同 provider 示例；已有示例不覆盖、不自动删除。示例是普通可编辑草稿：保留原 key，只填写 domain 和凭据，完整后即可进入运行时；再将 `delegationDomain` 填为要使用的域名。Seeder 补齐默认值前，若存在 string 类型的 `defaultDomain` 则原地改名为 `delegationDomain`，保留值、排序和描述；新旧键并存时仅回填空的新值，保留已有非空新值并删除旧键，通常不迁移 provider 键名；旧 array 配置若占用了新保留键 `delegationDomain`，先原地改为未占用的 `delegationProvider<ID>`（冲突时追加数字后缀），保留 ID、内容和排序，再迁移默认项。array 类型的 `defaultDomain` 是普通 provider 配置，不作为旧默认项迁移。原版单域迁移处理 `site.delegation` 腾讯云单项设置，将其转换为 `tencent` 域配置并设置 `delegationDomain`，并只回填 `proxy_domain` 为空的历史委托；已有的非空绑定不会被覆盖。旧配置凭据不完整时仍按原值迁移为草稿，由运行配置解析统一排除。

### 逻辑委托、订单快照与 provider 切换

`CnameDelegation` 以 `(user_id, zone, prefix)` 标识逻辑委托，`validation.delegation_id` 持久化引用该记录。`proxy_domain` 表示最近一次全局 CNAME 检测实际命中的代理域；`validation.delegation_target` 则是某张证书使用的不可变 TXT 目标快照。两者职责不同：后续检测可以校正该主机的委托记录，但不得改写旧订单快照。

- 手工 web/admin 新建、续费、重签及手工新建委托记录一律使用当前默认 `delegationDomain`；`updateDCV(delegation)` 也把现有订单切换到当前默认域。订单创建与修改验证方式不直接修改已有主机的 `proxy_domain`。
- 手工点击“验证”按钮（含管理端、用户端、批量验证与 Easy 插件）在通过 `UserScope` 归属、60 秒防重、订单状态及记录就绪校验后，统一经 `Action::revalidate(..., forceRewriteTxt: true)` 与 `Action::batchRevalidate()` 内部调用 `resetValidationForManualTrigger()` 重置退避计时并清除 `auto_txt_written` 标记，无论此前是否写入成功均向原 `delegation_target` 强制重写 TXT；后台定时验证与自动续签不清写入标记、不重复写入。同步发现 `processing` 订单挑战轮换时清除旧写入标记并重置验证退避记录，由下一轮验证自动补写新 TXT。
- auto/deploy 自动续费或重签按新证书要求的每个精确 zone 与前缀查找或创建委托（新建子域委托时继承根域仍在配置的原 `proxy_domain`，原代理域配置持续保留），分别检测后按命中的代理域生成新订单快照。旧订单曾复用其他子域或根域 ID 的，在同步或写入时重新绑定。
- V1/V2 API 不支持 delegation 验证方式，也不接收或下传本地委托字段。

全局检测按“完整默认域优先，其余完整配置按设置顺序”逐一检测。任一目标命中即更新 `valid=true` 和 `proxy_domain=命中域`；得到权威答案但全部未命中时置 `valid=false` 并保留原 `proxy_domain`；全部渠道不可达时只更新检查时间，不改变有效状态或失败计数。CA 返回 `active` 不能替代 CNAME 检测，因为客户可能直接解析 TXT 绕过委托。

委托业务状态只承诺单节点部署，不引入命名锁、状态机、revision 或额外表。同一代理域切换 provider 后，域名身份和订单快照不变，后续 TXT 操作按该域当前完整 provider 配置执行。多个独立部署可以共用同一代理 DNS 域：定时清理以 provider 返回的记录更新时间、精确 RecordId 和删除后复查实现保守且幂等的跨系统清理；业务数据库与委托状态仍不在部署间共享。

### 验证方法转换

用户选择 `delegation` 验证方法时：

1. `ActionTrait::generateDcv()` 将 method 转换为 `txt`
2. 设置 `dcv['is_delegate'] = true` 和 `dcv['ca']` 标记
3. `generateValidation()` 查找用户的 CnameDelegation 记录
4. validation 数组包含 `delegation_id`、`delegation_target`、`delegation_valid`、`delegation_zone`

### 委托前缀、独立记录与目标

`backend/config/delegation.php` 按 CA 映射委托前缀。Sectigo 使用 `_pki-validation`，Certum 使用 `_certum`，其余已配置 CA 和默认项使用 `_dnsauth`。订单按创建时冻结的 `dcv.ca` 解析前缀，历史记录缺失时使用产品 CA。

- `total_max == 1` 为单域名产品。现行策略下单域名回落注册根域仅限直属 `www`，且区分品牌：**非 Certum 品牌的 `www.<root>` 回落绑定到注册根域，而 Certum 单域名委托的 `www` 不回落根域**（按实际 SAN 绑定，通配符去除 `*.`；SAN 包含直属 `www` 时配置 `_certum` 和 `_certum.www` 两条 CNAME，只有裸根域时配置 `_certum`）；其余普通子域与通配符均按实际 SAN 精确绑定。
- 多域名产品对每个 SAN 精确绑定，www 与根域独立。手工管理委托也保留输入的精确域名。
- Deploy 和自动续签按最终送签的 SAN 预检，包括产品赠送的域名及产品要求保留的旧 SAN。
- `CnameDelegationService::requiredZones()` 统一给出所需 zone，每个 `(user_id, zone, prefix)` 有自己的 ID、检查时间、有效状态及命中的代理域。新记录的 label 取用户 ID、CA 前缀和注册根域的 SHA256 前 32 位，因此同一用户、前缀、根域下的各主机可以指向同一目标。已有精确记录继续使用原 label 和订单冻结目标；根域已有委托记录时，新建子域委托始终沿用其 `label`，仅在自动续签/Deploy 发起（`inheritRootProxyDomain=true`）且根域 `proxy_domain` 仍处于配置中时沿用原代理域，手工发起一律使用当前默认新代理域 `delegationDomain`。
- 提交、同步或切换验证方式时补全必需的本地委托条目。Certum 单域名的裸根域和直属 `www` 可共用 Gateway 回传到根域的唯一 TXT 值，两条 CNAME 分别检查并保留各自的冻结目标。其他缺失挑战仅采用适用的订单级 TXT 模板。

> ACME 通道证书由客户端自行验证，不走委托体系，不使用 `_acme-challenge` 前缀。

### TXT 记录自动写入

**触发时机**：订单创建时，`ActionTrait::generateCsr()` 调用 `writeDelegationTxtRecords()`

**处理流程**：

1. 检查 `dcv['is_delegate'] = true`
2. 按 `delegation_id + delegation_target` 分组收集验证 tokens，避免同一逻辑委托的新旧目标串写
3. 已写入的记录直接跳过；写入域优先从 `delegation_target` 解析，旧数据缺失快照时才回落该主机的 `proxy_domain`
4. 调用 `DelegationDnsService::setTxtByLabel()` 批量幂等写入 TXT 记录；该主机委托当前 `valid=false` 不阻止写入冻结目标
5. 更新 validation 中的 `auto_txt_written` 和 `auto_txt_written_at` 标记

**validation 字段说明**：

| 字段                  | 说明                           |
| --------------------- | ------------------------------ |
| `delegation_id`       | 委托记录 ID                    |
| `delegation_target`   | 本订单应配置的 CNAME 目标 FQDN |
| `delegation_valid`    | 本订单目标是否有效             |
| `delegation_zone`     | 独立委托的精确域名             |
| `auto_txt_written`    | TXT 是否已写入                 |
| `auto_txt_written_at` | 写入时间                       |

### 即时检测

按每个必需的主机核对 CNAME 到该条冻结目标，再验证目标 TXT 值。缺少独立绑定或 CNAME 时该主机验证失败。自动续签预检也逐个检查并保存各自的结果。同名冲突只统计 CNAME 主机自己拥有的 TXT，每条验证值独立按大小写精确匹配。

### Sectigo 本地 DCV 计算开关

`ActionTrait::generateDcv()` 中针对 Sectigo + cname/http/https 的本地哈希计算（CSR → DER → MD5/SHA256，拼出 `_<md5>` host 和 `<sha1>.<sha2>.<uv>.sectigo.com` value）由系统设置 `site.sectigoDcv` 控制，**默认关闭**（不入 seeder，缺失视为 false）。

- 关闭时：走 `$dcv = ['method' => $method]` 降级，dns/file 字段由上游 `/api/v2/new` 响应回填，再经 `mergeDcv()` 合并写入 cert。这是与 DigiCert/Certum 等其他 CA 一致的行为
- 开启时：本地直接算出 dns.value / file.content，订单创建即可向用户展示验证值（不必等上游回包）
- 手工开启方式：在 `settings` 表 site 组新增一行 `key=sectigoDcv, type=boolean, value=true`（无管理界面入口，按需 SQL 配置）

### DCV 数据合并

从上游 API 更新 dcv 时必须保留委托标记，使用 `ActionTrait::mergeDcv()` 方法：

```php
// 保留 is_delegate 和 ca 标记
$cert->dcv = $this->mergeDcv($result['data']['dcv'] ?? null, $cert->dcv);
```

涉及位置（`Action.php`）：

- 提交订单后更新 dcv
- 同步订单时更新 dcv
- 修改验证方法时（processing 状态）

`mergeValidation()` 用规范化域名匹配原记录。相同 TXT 主机只有值变化时清除已写标记并保留委托快照；方法或实际主机变化时不继承旧绑定。已解绑记录不会按旧数据的回落查找路径自动重绑。写入任务按原 validation 快照和当前证书条件保存标记，DNS 调用期间同步替换了记录时，旧任务不覆盖新数据。

### 前端判断逻辑

`validation.vue` 的 `getDisplayMethod()` 根据 `dcv.is_delegate` 返回验证方法：

```javascript
const getDisplayMethod = dcv => {
  if (dcv?.is_delegate) return "delegation";
  return dcv?.method;
};
```

### 委托验证自动续签数据流

```
手工创建/续费/重签（validation_method=delegation）
    ↓
使用当前 delegationDomain 生成 validation.delegation_target 快照
    → 立即向该目标写 TXT
    → 不修改该主机的 proxy_domain
    ↓
任一路径发起全局委托检测
    → 默认域优先，回落其他完整配置
    → 命中后校正该主机的 proxy_domain
    ↓
自动续费/重签或 deploy
    → 按产品需要的各个 zone 查找或创建精确委托
    → 先全局检测，再按检测结果生成新订单快照
    ↓
CA active 只更新证书状态，保留各主机原有的委托
```

### 委托 DNS 清理

清理分为同步触发的异步精准清理和每天 06:00 的 `delegation:cleanup` 补漏，现有 label 生成规则、用户 CNAME 和订单目标快照不变：

- **异步精准清理**：`Action::sync()` 检测到证书从 `processing` 变为其他状态时，在事务提交后派发 `CleanupDelegationTxtJob` 到 `tasks` 队列，由 worker 调用 `AutoDcvTxtService::cleanupCertificate()`；任务只携带证书 ID 和变化前 validation 数组快照，不序列化 Eloquent 模型，避免消费时重载新值；同步取消自动退款的提前返回分支同样覆盖。使用变化前证书的 `delegation_target + TXT 值` 匹配远端 RecordId，旧数据缺快照才回落该主机的 `proxy_domain`。仅相同目标及值仍被其他 `processing` 证书使用时保留，同名其他值不删除。删除异常只记录净化日志，不影响已提交的签发或取消，由每日任务补漏。
- **按域隔离**：枚举每个完整代理域配置，通过该域自己的 provider 拉取和删除记录。只有 `processing` 订单按 `validation.delegation_target` 建立 keepLabels；旧数据缺少目标快照时才回落该主机的 `proxy_domain`。同名 label 不会跨域误保留，单域失败不阻止其他域继续处理。
- **委托格式白名单**：每日清理只删 label 为 **32 或 64 位 hex** 的 TXT，保留 SPF/DKIM/`_dmarc`/apex `@` 等非委托记录。
- **每日本地补漏**：匹配本系统 `cname_delegations.label` 且不在当前域 keepLabels 的记录直接清理，不要求达到年龄阈值；`approving`、`pending`、`cancelling` 等均不属于在途保护状态。
- **全域 14 天兜底**：其余符合委托格式、不在 keepLabels 的记录，仅在 `changed_at` 严格早于当前时间 14 天时删除。此期限依赖共享域各系统的自动签发周期约定，不能据此推断其他系统的实时状态。
- **记录时间**：Tencent 取 `UpdatedOn`，Cloudflare 取 `modified_on`（缺失回落 `created_on`），Aliyun 取 `CreateTimestamp`/`UpdateTimestamp` 中较晚者。未知归属记录时间缺失、无效或非正数时不删除。
- **精确删除与幂等**：按初始 inventory 的 RecordId 删除，不按 label 重新枚举删除。同一 ID 删除异常时复查；已不存在视为成功，仍存在或复查失败保留原异常。每日成功计数按已完整处理 label 的实际 TXT 条数统计，后续失败不抹掉此前成功结果。
- **本地标记**：删除成功或确认远端已不存在后，清除相应 `auto_txt_written`、`auto_txt_written_at`，保留有效 `delegation_id` 和目标快照。每日非 processing 证书不再受标记年龄限制；processing 的失效写入标记、以及委托行已不存在的孤儿标记仍按 14 天清理，后者同时移除无效 `delegation_id`。枚举失败不推断记录不存在。

### 删除代理域设置

删除操作沿用通用设置界面，不增加“下岗”按钮。`delegationDomain` 设置本身和当前默认域配置不可删除；其他域只执行一次索引计数：`CnameDelegation::where('proxy_domain', $domain)->count()`。计数大于零时提示“仍有 N 条委托记录使用该委托域”，等周巡检清理无引用记录后再删除。删除路径不扫描证书 validation JSON、不清远端 TXT、不迁移委托记录。批量删除先检查全部目标，避免部分删除。

`delegation` 核心设置组不可改名或删除；空 domain 示例可直接删除，畸形域配置失败关闭。已启用域不能原地改名，但可以在保持域名身份的前提下切换 provider 和凭据。设置接口将委托更新、删除校验的 `DomainException` 转为普通业务错误（HTTP 200、`code=0`、具体 `msg`），由前端显示错误提示，不写异常日志；其他系统异常仍按原流程记录。

### 委托健康周巡检（`delegation:check`）

`DelegationCheckCommand` 每周一 07:00 逐条处理：

- 先查询同一用户是否还有 `active/unpaid/pending/processing/approving/cancelling` 证书覆盖该 zone；查询同时匹配 Unicode/Punycode 以及子域和通配符形式。
- 没有引用时立即删除委托记录，不查询 DNS，不参考 `valid` 或 `fail_count`；`--dry-run` 只报告。
- 有引用时才执行全局多域检测，并用原始 `last_checked_at` 做单字段 CAS 落库；CAS 未命中说明期间已有更新，本轮结果作废。
- 无效或不可达的有引用记录继续保留。周巡检不发送用户通知；自动续签真正受阻时才复用 `auto_renew_failed` 通知。

### 相关服务

| 服务                     | 文件位置               | 职责                     |
| ------------------------ | ---------------------- | ------------------------ |
| `CnameDelegationService` | `Services/Delegation/` | 委托记录管理、有效性检测 |
| `DelegationDnsService`   | `Services/Delegation/` | DNS TXT 记录操作         |
| `AutoDcvTxtService`      | `Services/Delegation/` | 订单维度的自动 TXT 写入  |

---

委托 DNS 写入保持布尔返回契约，通过 `lastError()` 将安全原因传给委托任务结果。三家适配器的 `DnsProviderException` 只包含本地文案、操作名、白名单错误码和 HTTP 状态；未知远端错误码、Message、请求 URL、凭据和原始异常不进入任务结果、日志或管理员告警。同一代理域连续写入 TXT 失败达到阈值（2 次）后，发送按代理域固定指纹去重（TTL 24h）的 `delegation_dns_write` `SystemAlert`，写入恢复成功即清零计数并复位去重键。腾讯云重复记录仍按成功处理。
