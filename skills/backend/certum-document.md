# Certum 验证文档上传

Certum（及 OV/EV 等非 DV 产品）的验证文档上传：用户/Admin 上传 → 本地 `order_documents` 表 → base64 经 V2 API 逐级提交到上游 → 上游系统 → Certum SOAP。

**核心安全**：证书签发后（`latestCert.status==='active'`）禁止再上传；上传即自动异步转发上游，依赖 queue worker 常驻。

## 存储与显示

- **独立表**：`order_documents`（本地上传的文档）
- **不改 Cert.documents**：该字段仅存 Certum 同步回来的审核状态（只读），职责不同
- **多级代理传递**：用户/Admin 上传 → `order_documents` 表 → 提交到上游（base64 via V2 API）→ 逐级到 上游系统 → Certum SOAP
- **V2 端点**：`POST /api/v2/upload-document`（接收下游 base64）
- **显示条件**：产品签发机构 `product.ca.toLowerCase() === 'certum'`、`validation_type !== 'dv'` 且证书状态为 `processing`；不按订单品牌判断
- **文件限制**：单文件 5MB，类型 PDF/JPG/JPEG/PNG/XADES，控制器层 `mimes` 验证
- **提交权限**：Admin 和 User 均可提交文档到上游
- **新增列**：`submitted_at` / `submit_attempts` / `submit_error` / `content_hash`（迁移 `2026_05_31_100000_*`，幂等 `hasColumn` 守护）

## 签发后禁止上传

- 证书 `latestCert.status === 'active'` 后不再接受文档上传——`ActionDocumentTrait::uploadDocument`/`uploadDocumentFromBase64` 单点拦截（覆盖 Admin/User UI + V2 API 三入口，全仓写 `order_documents` 仅此二方法），前端 admin/user 的 process.vue 均在 active 态隐藏上传入口

## 异步提交上游 + 重试

- **提交上游异步化 + 重试**：`submitDocuments` 不再同步阻塞（要求 `api_id` 已存在且 `latestCert.status === 'processing'`），改为每个未提交文档派发 `App\Jobs\SubmitDocumentJob`（`tries=5`、`backoff=[60,300]`、`ShouldBeUnique` 借 `runtime` 缓存按 `documentId` 防并行叠加、`->afterCommit()`）。Job 调 `ActionDocumentTrait::submitDocument(int $docId)`：成功标 `submitted`+`submitted_at`；永久失败（文件缺失 / 本地已非 `processing` / 上游返回确定性业务或校验拒绝如「当前申请状态不允许新增资料」「仅处理中状态可以上传文档」等）记 `submit_error` 并直接返回不重试；瞬态失败（订单未提交 / 上游超时或 5xx）在异步队列非末次尝试走 `release(backoff)` 退避重试不刷 `error_logs`，末次才照抛落 `error_logs` + `failed_jobs` + `failed()` `Log::error`。前端 `documentUpload.vue` 状态列展示 submitted/失败(submit_error)+轮询
- **上传即自动转发上游**：`uploadDocument`（UI 文件上传）与 `uploadDocumentFromBase64`（V2 接收下游）存档后**都**自动派发 `SubmitDocumentJob` 往上游转（含 dedup-hit 补转），多级链全自动、免手动点提交。前端「提交」按钮降级为兜底（仅 `unsubmittedCount>0` 时显示、全部 submitted 后隐藏；上传后前端轮询刷新状态）。**注意：自动转发仍依赖 queue worker 常驻**——无 worker 则 Job 滞留 `jobs` 表、文档不会真正到达上游

## 跨级去重（content_hash）

- `order_documents` 加 `content_hash`(sha256) + 唯一索引 `(order_id, content_hash)`。**纯接收端**实现 —— `uploadDocumentFromBase64` 对解码字节算 hash，同 order 同内容已存在则跳过（重试/重复推送幂等），唯一索引兜底并发竞态（catch `QueryException` errorInfo 1062）。**发送端/线协议不变**，旧版下游推到新接收端也能去重。Gateway 侧 `V2/ApiController::uploadDocument` 镜像同一逻辑（对端对称）。防止 Job 重试在上游产生重复行 → Certum 重复提交

## 验证有效期和授权书

- V2 `get` 以 `organization_verified_until` 和 `applicant_verified_until` 分别传递组织和联系人验证到期时间（带时区的 ISO 8601 或 `null`）。订单同步转换到本地时区后保存，支持 2038 年以后的日期。缺失或非法值保留，显式 `null` 清空。重签时清空，旧申请回包不得覆盖新申请。双端订单详情各自有值时显示，包括已过期时间。
- 处理中的 Certum 非 DV 订单可从“上传文档”右侧下载授权书。确认时选择授权人职位（默认总经理），浏览器按下载日期、订单组织、联系人和证书类型生成中英文 PDF。联系人为被授权人，签字与盖章留给授权人。签章后拍照，以“授权文档”类型上传。

## 文档审核意见

- 上游 V2 `get.review_note` 为纯文本或 `null`，同步到 `orders.review_note`（可空长文本，容纳完整文档问题与依据），不写入证书、文档 JSON 或申请参数。
- 有字段则覆盖（包括 `null` 清空）；缺字段保留，兼容旧上游。Gateway 已提交 CA 后返回 `null`。重签创建新申请时清空，旧申请的迟到同步不得覆盖当前申请意见。
- 管理端、用户端 SSL、代码签名、文档签名及 S/MIME 详情的 Certum 文档区域显示“审核意见”，纯文本保留换行，空值隐藏。复用现有订单同步；V2 `get` 同步透传该字段给下游。

## 文档审核事件

- Manager 按来源、上游订单号和申请 `refer_id` 将审核事件绑定到原证书。审核事件与 `review_note` 分开。
- 审核分页通过 `GET /api/v2/review-events` 提供，沿用 V2 Bearer 与订单归属。新版每页自动声明 `review_stream=2`，可读邮件事件与原五类事件的合并流水。旧请求继续读取原五类流水。申请内两组事件分别编号，v2 首次从零拉取，按根事件 ID 去重，之后两个视图各用独立游标。仅回退 Manager 代码时，旧版从 v1 游标继续；在旧版首次拉取前，上游可能仍发出邮件事件提示，旧版可能重复尝试拉取，原五类事件仍正常消费。旧版时间线的分组日期可能来自该组隐藏的邮件事件，仅影响外观。邮件事件超过 48 小时只记录。邮件事件不可撤回。回调以该账号和地址最近一次成功拉取的声明为准，用户邮件沿用管理员模板状态（不提供用户侧独立通知开关）。下游按本级订单流水读页，保留根事件 ID、申请引用和历史标记。
- 审核回调采用既有端点和鉴权，POST 仅提示拉取。GET 查原投递键，凭据只放 `TOKEN` 请求头。回执未命中时保持未知。旧端的普通成功回调只记录为 `legacy_ack`。
- 邮件与回调各自认领。SMTP 开始前发现模板缺失时保留待恢复意图，同一账户、端点和本级订单的审核回调至少相隔 10 秒。受理只在当前证书处于 `processing` 或 `approving` 时投递，邮件开关沿用管理员模板状态且独立于直属下游回调。时间线将受理显示为「材料已审核并提交 CA」。补件解除事件照常入库并推进游标，下游读取时 `notify=false`，不发送通知或回调。两端时间线仅在原补件要求上标记「已解决」。
- 周期扫描优先回收提示和未完页，按检查点轮转较早订单。新来源以首次成功验证的分页确定 UTC 对接切点，已迁移的来源沿用旧切点。切点之前的事件及上游标记为静默的事件逐跳保持静默。

### 审核事件升级与恢复

- 本级时间线或 Feed 返回 409 时，按订单查 `certum_review_inbox` 中 `mail_lane=1 AND order_seq IS NOT NULL` 的行；拉取恢复会在 `certum_review_quarantine` 留下 `merged_sequence_conflict`。暂停该订单拉取和投递，备份订单流水、收件行、游标和投递记录。依据备份及实际投影顺序核对两条流：旧序号只属于原五类，合并序号覆盖全部已投影事件。若编号已对外读出且无法保持原映射，恢复一致备份并协调下游游标后重放。可确定映射时，在同一事务锁定订单，清空异常邮件行的 `order_seq`，恢复其正确的 `merged_seq`，校正受影响的旧行和订单计数 `through/mail_count`，核对两条流水连续且无重号后提交。恢复新版拉取及调度，核实积压行已投影、两种 Feed 均可续读，再按本次已核实的隔离记录设置 `resolved_at`，保留投递去重记录。
- 按 Gateway、工作站、Manager 的顺序升级。Manager 站点先停审核队列消费者和调度再运行 `php artisan migrate --force` 和 `php artisan db:seed --force`，随后执行 `php artisan db:structure --check` 核对结构。`DatabaseSeeder` 通过 `CertumReviewNotificationTemplateSeeder` 幂等安装受理、补件要求、补件解除、拒绝、撤回及验证邮件/验证通过模板，保留已有内容和禁用状态。补件解除模板仅保留用于兼容已有站点的模板重置。迁移完成后重启监听 `tasks` 和 `notifications` 的消费者，恢复每五分钟的 `certum:review-events-catch-up`。应用回滚时保留审核表和模板，暂停旧审核消费者，待恢复新版再继续处理。
- 审核流用独立 Bearer 请求 `GET /api/v2/review-events`。冷启动下游先收到 503，后台从直属上游读取一次。仅该来源和该订单的 404/405 进入不支持退避，旧上游升级后重新探测：收到已鉴权的审核回调只取消该订单的等待，其它订单仍按各自期限重试，401/403/429 的等待不受回调影响。实时起点仍是该来源第一张有效分页的时刻，此前的事件静默；唯一例外是上游专门为某条事件发来了已鉴权回调，这条事件按实时处理（上游只为实时事件发回调），同页其它积压事件不受影响。普通订单同步可消费其原有能力声明，探测和历史扫描均只访问审核分页。
- 历史补拉执行 `php artisan certum:review-events-catch-up --historical --from=START --until=T`，使用 UTC 的左闭右开区间，最长 30 天。普通流水水位独立。已修正的单条可通过同一命令加 `--repair-order=本级订单号` 静默重放。缺少可信流水位置或证据冲突仍保留隔离记录，管理员时间线显示未解除数量。
- 同账户换令牌沿用稳定来源；地址变化默认建立新来源。确认同一账户迁址或补认领旧摘要时，先运行 `php artisan certum:review-source-rebind --from=OLD_DIGEST --to-url=URL`，核对稳定申请绑定和演练输出。执行时追加 `--apply --actor=ADMIN --confirm=FINGERPRINT`。目标已有其他历史或证据不足时保留原记录。旧窗口只剩不可逆摘要时，按原时间窗静默重扫。
- 同地址改用实际不同的上游账户时，先暂停审核消费者和调度，在旧账户配置下通过上述命令加 `--detach` 演练并执行，再换凭据及恢复队列。每次断开分别归档，旧收据和历史保留在各自归档中。重新换户前须重新演练。未知回调只查原键，旧端的确定业务拒绝单独记账，SMTP 状态未知保留 Message-ID 供核对。
