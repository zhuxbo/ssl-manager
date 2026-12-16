# 认证与安全补强

## Token 认证体系

JWT 撤销黑名单由 `App\Auth\JwtBlacklistStorage` 显式写入 `runtime` 缓存仓库。普通 `cache:clear` / 管理端“安全清理缓存”不会解除已登出的 token；数据库恢复的运行态重置会清理该黑名单。首次切库沿用 `2026_09_04_000001_invalidate_sessions_for_runtime_cache_cutover` 迁移名以兼容已发布版本，但改为复制旧黑名单，不再递增 token_version 或删除 refresh token。冻结期间跳过，成功收尾后在 HTTP 启动独占锁内搬迁；Redis 按 JWT 标签复制并保留到期时间，文件缓存按原 SHA1 搬至 runtime 的 legacy-jwt-file 键。待迁移期间双读旧黑名单、阻止旧缓存清理；复制失败不记迁移完成，保留旧数据供重试。已执行旧吊销迁移的实例不重复执行，也不恢复此前失效的会话。

| Token 类型  | 中间件              | 路由前缀               | 用途             |
| ----------- | ------------------- | ---------------------- | ---------------- |
| ApiToken    | `api.v1` / `api.v2` | `/api/v1/`, `/api/v2/` | 第三方 API 调用  |
| DeployToken | `api.deploy`        | `/api/deploy/`         | 部署工具证书管理 |

### 共同特性

- Token 使用 SHA-256 hash 存储
- 支持 IP 白名单（最多 100 个，`allowed_ips` 字段 2000 字符）
- 支持速率限制（`rate_limit` 字段，每分钟请求数）
- 请求结束后异步更新 `last_used_at` 和 `last_ip`

### DeployToken 特性

- 每个用户仅一个 DeployToken（唯一约束）
- 通过 `UserScope` 限制只能访问用户自己的 Order
- 支持查询证书、续费/重签、部署回调
- 认证失败（token 缺失/无效/被禁用、账号禁用、IP 不允许）与限流均返回 HTTP 200 + `code=0`，靠 `errors.error_code` 给下游机器可读分类，取值见 `App\Support\ApiErrorCode`；契约详见 [deploy-renewal.md](deploy-renewal.md)

### certimate URL 拉取模式

- `GET /api/deploy/?order={id|domain}&field=certificate|private_key`：返回纯 PEM 文本（`Content-Type: text/plain`），适配 certimate `BizUpload` 节点 URL 源
- `field=certificate` 返回 `cert + intermediate_cert`（fullchain）；`field=private_key` 返回私钥
- `order` 支持单个数字 ID（跟随 renewed 链）或单个域名（按 `common_name` 精确匹配，`issued_at` 降序取最新 active 证书），续费后 certimate URL 无需变更
- 不带 `field` 时走 JSON 响应：`order` 必填且仅接受订单 ID（多个逗号分隔，上限 100），无分页字段；域名形态**只在带 `field` 时**受理（见 [deploy-renewal.md](deploy-renewal.md)）

### 凭据不进 URL：用短时签名 URL

- **JWT access_token 是全权限长效凭据，绝不可拼进 URL query** —— 进了就落入浏览器历史 / 服务端 access log / Referer，被截获即等于泄漏该用户全部 API 权限。
- iframe / img / `<a download>` 这类无法带 `Authorization` header 的场景（如文档预览/下载），**一律用分钟级短时签名 URL**（`URL::temporarySignedRoute` + `signed` 中间件验签），不复用 access_token。
- 文档预览实现（参考）：`GET order/document-preview-url/{id}`（走 JWT header 鉴权 + 归属校验）返回 `temporarySignedRoute('{role}.order.document-preview', now()->addMinutes(10), ['id' => $id])`；`order/document-preview/{id}` 路由用 `withoutMiddleware([JWT 中间件类])->middleware('signed')` 脱离 JWT、仅验签名。归属安全链：取 URL 接口经 UserScope 限本人（admin 全局）→ 签名防 docId 篡改 → signed 预览路由本身无需再查归属。
- 管理员代登录链接把访问令牌放在 `#` 片段（`/user/login#auto_token=…`）：片段不随请求发给服务器，不进访问日志和 Referer。会员端登录页先读片段、兼容旧的 `?auto_token=`，登录后两处都清掉。
- 前端两步：先调「取签名 URL」接口（header 带 JWT），再把返回的签名 URL 作 iframe/img/下载 src。`withoutMiddleware` 移除组中间件需传**展开后的中间件类名**（不是组别名）；`route:list` 仍显示组名属正常（运行时 pipeline 才排除），以 HTTP 测试「无 JWT + 有效签名 → 200」验证真正生效。
- **坑（access_token 不进 URL 的前提）**：User 控制器构造函数若有 `$this->guard->id() || $this->error()` 登录校验，必须对签名预览路由（`request()->routeIs('user.order.document-preview')`）放行，否则无 JWT 的签名请求在构造函数就被挡死、返回「用户不存在」（HTTP 200 JSON）—— 签名预览形同虚设。HTTP 测试须断言**真文件流**（`content-type=application/pdf` / `attachment` disposition），只 `assertOk()` 会因 200 JSON 假绿。Admin 控制器构造函数无此登录校验，故不受影响。

---

## 安全补强

### 管理员解除用户登录锁定

管理端用户列表的“解锁”操作调用 `POST /api/admin/user/unlock/{id}`，沿用管理员认证。按用户当前用户名、邮箱、手机号（去首尾空白并转小写）清除 `runtime` 登录锁定及短期、累计失败计数；不修改用户启用状态或密码。重复解锁可安全执行，用户不存在时返回业务错误。

### 邮件验证码防爆破（VerifyCodeRateLimiter）

- 中间件 `App\Http\Middleware\VerifyCodeRateLimiter` 挂在发码/校验路由（注册、重置密码）；`VerifyCodeHelper` 按失败次数计数 + 冷却，验证码用 `random_int` 生成
- 重置密码接口去掉 `exists:users,email` 校验（避免邮箱枚举），邮箱不存在也返回统一成功文案
- 重置密码按邮箱查到用户后，还要求库中邮箱与收验证码的地址是同一个（只忽略大小写和首尾空白）。MySQL 排序规则会把 `exämple.com` 与 `example.com` 当成相等，验证码却只证明了请求里那个地址；不一致时按“未注册”处理
- 已登录的 `send-sms-code` 同样挂 `verify.code.limiter`：IP 维度 + 账号维度（action 配 `user_max` 才启用），防一个账号轮换大量号码发短信；单号码冷却/日限仍由 `VerifyCodeHelper` 负责

### 令牌的启用/禁用由管理员决定

- 会员端更新 API / 部署令牌时不接收 `status`（`UpdateRequest` 在会员路由去掉该规则），被禁用的部署令牌也不能由会员删除——删掉再新建（默认启用）同样会绕过禁用。新增令牌写入口时保持这一口径

### 登录限流键与 IP 失败总量（LoginRateLimiter）

- 账号维度的键按数据库里实际存的登录标识取（同 `getCredentials` 的字段判定查一次库，命中用库中值并小写，未命中沿用输入）。排序规则会把全角字母、软连字符等写法当成同一账号，只做大小写/空白归一会被换写法绕过。键格式不变（`user:<小写账号>`），管理员解锁照常命中
- 另有同一 IP 的失败总量（默认 10 分钟 50 次，`LOGIN_RATE_LIMIT_IP_MAX_FAILURES` / `LOGIN_RATE_LIMIT_IP_DECAY_MINUTES`），只累加不随登录成功清零，挡“同一 IP 换着账号各试几次”。站点前面有 CDN/反代而未配置可信代理时，所有访客共享出口 IP，需调大或配置可信代理

### 出站请求固定到已检查的 IP（回调 / 本地 DCV 读取）

- 先解析、检查目标 IP 是公网，再用 `CURLOPT_RESOLVE` 把连接固定到这个 IP；只检查不固定的话，curl 会重新解析，可被 DNS 重绑定或 AAAA 记录换成内网地址。解析统一走 `DnsResolver::ipv4Addresses`（测试可注入桩）
- **带 curl 选项的请求不能用 Guzzle `stream => true`**：流式请求交给 PHP 流处理器，`curl` 选项被静默忽略，地址固定失效。要限制响应大小时用 `CURLOPT_NOPROGRESS=false` + `CURLOPT_XFERINFOFUNCTION` 超限返回非 0 中断（见 `VerifyUtil::boundedCurlOptions`）

### 文本列比较前把请求值转成字符串

- 订单号、上游单号、邮箱等与文本列比较的请求值，先 `is_scalar($v) ? (string) $v : ''` 再查询。JSON 整数按整数绑定时 MySQL 会把文本列转成数字比较：`'E512…'` 等于 0、`'261201-…'` 等于 261201，不知道完整订单号也能匹配到别人的订单（easy 插件 `tid`/`email`、`CallbackController` 的上游单号已按此处理）

### 日志脱敏覆盖值里的凭据（LogScrubber）

- 除按字段名脱敏外，字符串值里的 PEM 私钥块、敏感名字的 URL 查询参数（`?token=`）、敏感名字的命令行参数（`--token xxx` / `--api-key=xxx`）也会被替换为 `******`；参数名沿用 `isSensitive` 判定。证书 PEM 与普通文本保留，便于排障

### 归档解压统一防护（ArchiveGuard）

- `App\Services\Upgrade\ArchiveGuard`：`assertSafeEntries()`（解压前校验 zip 条目无 `..`/绝对路径/symlink 逃逸）+ `assertExtractedWithin()`（解压后校验落地路径在目标目录内）
- 所有解压路径统一走它：`PackageExtractor`（升级）/ `BackupManager`（备份）/ `PluginManager`（插件安装）。**新增解压点必须接入**，不要各写各的 zip-slip 校验

### sync 终态守卫（防复活）

- `Order\Action::sync`/`Acme\Action::sync` 锁内用上游状态回写本地前，若本地已是终态（`cancelled`/`revoked`/`renewed`/`reissued`/`failed`）则 `unset($data['status'])`，防上游旧状态把已取消/已吊销订单复活回 active（与 commitCancel 串行化配合）
- **Acme 侧另有 `(cancelling, active)` 单格拦截**（D1/P1-4）：本地 `cancelling` 时**仅挡上游滞后 `active` 回写**、放行终态（cancelled/revoked/expired），判定用锁内重取行（读=写同一行）——否则详情页 `syncDirectoryUrl` 只读回源就能把 cancelling 翻回 active，延时 `cancel_acme` 任务到点因状态非 cancelling 抛错 → 取消静默失败（不退费、订阅存活）。**Order 侧 cancelling→active 可回写是有意设计**（配合 `refundForSyncedCancel` 与 revokeCancel-后-sync 恢复链），两侧不对称是深思结果，勿顺手「对称化」

### sync 回调抑制（下游 pull 不冗余回调）

- `Order\Action::sync(int $orderId, bool $force = false, bool $suppressCallback = false)` 第三参 `suppressCallback=true` 时跳过状态变终态后对下游的主动回调（`createTask($orderId, 'callback')`），**仅抑制回调创建**，`deleteTask` 与退款 `Transaction` 照常。该参数透传给 `refundForSyncedCancel($order, $data, $suppressCallback)`，覆盖 sync 的两条回调路径（主路径 + 同步退款取消路径），两处 `DB::transaction` 闭包 `use` 均捕获它
- **按"触发来源"gate，不按订单 channel**：仅 V1/V2 `ApiController::get`（下游主动 pull）两个入口传 `true` —— get 内 sync 后已重新查询并把新状态同步返回给下游，再异步回调即多一次冗余触发。后台 `TaskJob`（动态单参调用）、手动 `sync`、`PurgeCommand`/`ValidateCommand`、Action 内部 sync 均不传 → 默认 `false` → 回调照常。**反例（已规避）**：按 `channel='api'` 一刀切会误杀"后台 sync 把订单推进到 active"时对不轮询客户的必要回调，故必须按入口而非订单来源判定

### 节流统一 Cache::add 原子占位

**坑**：业务防重/节流若用 `Cache::get` 判断 + `Cache::set` 写入（check-then-act），两步之间有窗口，并发请求都读到空 → 都放行 → 击穿（重复调上游 sync/pay/commit、超发验证码）。

**规则**：所有"N 秒内防重复"节流统一用 `Cache::add($key, $val, $ttl)`（SETNX 语义，redis/database/array driver 均原子）—— 返回 true = 抢占成功放行，false = 已有占位拒绝。已落地的范式（新增节流点照此写，勿再用 get+set）：

- `ActionTrait::checkDuplicate`（Order new/batchNew/renew/reissue/sync/revalidate/updateDCV 7 入口防重）：返回 `0`=放行 / `>0`=剩余秒数拒绝；`Cache::add` 抛异常时 catch 降级**放行**（return 0），不阻塞业务
- `Acme\Action::sync` 内联 `acme_sync_` 节流：占位放在 `find`+api_id 校验**之后**、上游调用**之前**（acme 不存在始终走 error，不因占位变 success）；占位后删除原末尾 `Cache::set`
- V1/V2 `ApiController::get` 的 `api_get_`：`Cache::add` 决定是否进 sync/pay/commit（并发只放一个）；**末尾保留 `Cache::set`** 按最终 status 刷新滑动窗口（active=120s/其他=10s，避免已签发证书每 10s 重复 sync 打上游）
- `VerifyCodeHelper::checkSendCooldown` 发送冷却：占位前移到发送前 → **所有发送失败路径必须 `releaseSendCooldown` 释放占位**（sendSmsCode else / sendEmailCode 未配置 return / catch），否则失败后正常用户白卡 60s；今日超限也要释放冷却
- 计数型配额（每日上限）仿 `AliyunDriver::enforceAndIncrementDailyQuota`：`Cache::add(0)+increment` 后判 `>limit`，超限 `decrement` 回滚

**例外（不必改）**：登录限流 `LoginRateLimiter` / `VerifyCodeRateLimiter` 走 Laravel `RateLimiter` facade，`tooManyAttempts`+`hit` 有固有 TOCTOU（注释已承认，登录/发码场景可接受）；自定义 `RateLimiter` 中间件滑动窗口已是 `Cache::add+increment` 原子；互斥锁用 `Cache::lock`（`ValidateCommand`/`SnowFlake`/Backup Job）。

### 批量操作上限（`config/batch.php`）

- `max_ids=100`：所有 `GetIdsRequest` 的 ids 数量上限（`BaseRequest::messages` 统一错误文案）
- `max_upstream=20`：batchPay/batchCommitCancel 等"逐条调上游"循环的硬上限，防单请求打爆上游
- **`GetIdsRequest` 规则单点**：共享的 `ids` 数组+max 规则收敛进 `BaseRequest::idsRules(string $idRule)`，子类 `rules()` 调它即可。**两个行为族不可混淆**：exists 族传 `'integer|exists:表名,id'`（任一 id 不存在则整体校验失败拒绝），filter 族传 `'integer'` + 各自 `passedValidation()` 用 `Model::whereIn` **静默剔除**未知 id（如 Order/Acme，UserScope 已自动限当前用户范围）。新增子类按语义选族，勿把 exists 退化为 filter 或反之。

### Controllers/Concerns 共享 trait（DRY 收口）

`App\Http\Controllers\Concerns` 是控制器层去重的统一去处：`ResolvesContactId`（企业-联系人 contact_id 解析）、`HandlesEnterpriseLookup`/`HandlesZipcodeLookup`（工商/邮编查询 admin·user 端逐字相同的方法体）。Admin/User 两端逐字相同的控制器方法优先抽 trait 而非复制（类名/方法名/可路由性不变，路由按类名引用）。阿里云 composer 镜像命令收敛进 `App\Services\Composer\ComposerMirror`（仅命令字符串+网络探测，执行器/`FORCE_CHINA_MIRROR`/日志保留各调用方）。

### 控制器 request 取值：`input($key, $default)` 默认值对显式 null 不生效

`$request->input($key, $default)` 的默认值**只在请求体不含该 key 时生效**；客户端显式传 `{"key": null}`（JSON null）时 key 存在、值为 null，`input()` 返回 **null** 而非 `$default`（底层 `data_get` 仅在 key 缺失时才回落默认）。`query()`/`get()`/`post()`/`Arr::get`/`data_get` 同理。该 null 流入**非 nullable 类型参数**（Action 方法 `string`/`int`、`Hash::make`/`Hash::check(string)` 等）即 `TypeError` → 500。曾致 V2/V1 `updateDCV`·`download`、`login`、`upgrade/releases` 多端点线上 500——**API 入口尤危**，下游把空字段序列化成 `"k":null` 即触发。

**取值后要喂给类型化参数的，一律 cast 或 `??` 兜底**，不能依赖 `input` 第二参：

- string：`(string) $request->input('k')`（null/缺失→`''`）
- 带字符串默认：`$request->input('k', 'all') ?? 'all'`（与 V2 download 一致）
- int（**须保默认值**）：`(int) ($request->input('k') ?? 5)`——**不可** `(int) $request->input('k', 5)`：显式 null 时 input 返回 null、`(int) null = 0`，默认值丢失

**无需改的安全情形**：值仅用于 Eloquent `where()`（接受 null）/ 前置有 `! $x && $this->error(...)` 非空守卫 / 方法有 `Validator::make`·FormRequest 的 `required` 在使用前拦截 / 下游形参是 `mixed`·`?string`。内部函数（`trim`/`escapeshellarg`）传 null 在未开 `declare(strict_types=1)` 时仅 deprecation、不 500，但仍应 cast 收口。

**排查**：`grep -rE "\->(input|query|get|post)\('[^']+',\s*[^)?]" app/Http/Controllers/` 列出带默认值取值点，逐个追踪是否「流入非 nullable 用户方法参数 + 中间无守卫/校验」。
