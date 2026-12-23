# 发布 Release 服务

输入版本号：由工具薄入口或用户请求传入。

## 版本号处理

- **不要添加 `v` 前缀**，脚本会自动添加
- 如果用户输入了 `v` 前缀，需要先去除
- 格式：`X.Y.Z`（正式版）或 `X.Y.Z-beta` / `X.Y.Z-alpha` / `X.Y.Z-rc.1`（预发布版）
- 允许重复发布同一版本（会覆盖）

## 通道判定

- 含 `-beta` / `-alpha` / `-rc` 等后缀 → `dev` 通道，可在任意分支发布
- 不含后缀（`X.Y.Z`） → `main` 通道，**必须在 main 分支发布**

## 执行步骤

### 1. 验证版本号

- 去除 `v` 前缀（如果有）
- 检查格式是否正确（如 `0.0.12-beta` 或 `1.0.0`）
- 未提供则提示输入

### 2. 预发布版（dev 通道）

直接执行：

```
bash build/release.sh <版本号>
```

完成后保留在当前分支，无需额外动作。

> **不需要跑 §3.0 的 main CI 模拟或 §3.2 的完整 mutation**。预发布版本就是用来试错的，正式门禁仅在 main 通道启用。

### 3. 正式版（main 通道）

#### 3.0 创建 dev → main PR **之前**：本机模拟 main CI

正式版仅 main 通道发布。在执行 §3.1 创建 dev → main PR **之前**，本机先补跑 PR 阶段缺失的 main-only 检查，避免合并后 main 才变红。

##### 3.0.1 本机模拟 main CI（重点：main-only 的 compat-snapshot）

`ci.yml` 的 `compat-snapshot` 带 `if: github.ref == 'refs/heads/main'`——**PR / dev push 都不触发，只有合并到 main 才跑**。新增 HTTP controller 测试漏 capture 快照 fixture 时，PR 全绿、合并后才因 `fixture_missing` 变红（已踩：`3f716ec` 新增 security 测试漏 capture）。合并前本机补跑这套抓出来。

前提：开发容器已起（`make ps` 确认 app/redis，默认数据库连接可用，否则 `make up`）+ 前端依赖已装（`pnpm install --frozen-lockfile`）。后端测试**必须锁测试库 `ssl_manager_test`**，否则 `make exec` 默认碰开发库被 RefreshDatabase 清空：

```bash
# 后端（共用测试库故依次跑；命令写全，勿塞进 zsh 未加引号的变量——zsh 不做单词分割会当成一条命令名）
make test-snapshot  # ★ main-only，PR 跑不到，必跑；默认 8 worker，内存受限可 PROCESSES=4
make test           # 默认测试连接，按 worker 隔离数据库
for p in easy notice invoice; do docker compose exec -T -e DB_DATABASE=ssl_manager_test app php artisan test ../plugins/$p/backend/tests; done
# 前端 + 私钥扫描（裸跑 = CI lint + frontend-build + check-secrets）
pnpm lint:check && pnpm build:admin && pnpm build:user && make plugins-build
git grep -nE "BEGIN (RSA|OPENSSH|EC|DSA|ENCRYPTED) PRIVATE KEY" -- '*.php' '*.sh' '*.json' '*.yml' '*.env*' || echo "✓ 无私钥"
```

compat-snapshot 失败处理：

- `fixture_missing`（新测试缺基线）→ 给新测试 capture 并提交，重跑确认转绿：
  ```
  docker compose exec -T -e DB_DATABASE=ssl_manager_test -e COMPAT_CAPTURE=true app php artisan test <新测试文件路径>
  git add backend/tests/Compat/fixtures/ && git commit -m "fix(compat): 补 xxx fixture"
  ```
- 既有契约 `snapshot diff` → 若是预期破坏性变更，在用例顶部加 `expectsBreakingChange('reason')`；否则当 bug 修代码（**勿改快照迁就 bug**）

覆盖范围（诚实）：本机使用当前 PHP 容器和默认配置的数据库连接（通常 PHP 8.4 + MySQL 8.4），并锁定隔离测试库。MySQL 5.7 / 8.0 兼容性统一由 CI 矩阵验证，本机不额外启动这些版本；未完成的 CI 不能算作已通过。

#### 3.1 发布前：合并 dev 领先的提交到 main

日常 `finish-check` 快检不产生发布签字。合入 main 前，对本次聚合 diff 按 `skills/finish-check.md` 完成完整检查和独立审核，将真实 `REVIEW_PASS:` 写入 PR body，满足 PR→main 门禁。发布所需检查不能以此前某个小改的快检替代。

主仓库为 Gitea `origin`，使用已登录并能识别该远端的 `tea`（需支持 `api -i -R origin` 和 `release assets create`）。配置 `GITHUB_MAIN_PUSH_URL` 时另需 `gh` 已登录 github.com，可读 Actions、创建与合并 PR，并有 Git 快进推送 GitHub `dev` 的权限。使用 Git 2.38+ 的 `merge-tree --write-tree` 预检合并结果。先核对目标仓库和权限，不在配置、日志或 PR 中写凭据。

确认当前在 dev、工作区干净。使用本次聚合复审通过的报告，签字必须独立成行写入 Gitea PR 正文，供后续镜像 PR 复用。不要把内部报告全文公开。

```bash
# VERSION 为已确认的版本号，REVIEW_REPORT 为本轮实际复审报告路径
git push origin dev
signature=$(grep '^REVIEW_PASS: .*[^[:space:]]' "$REVIEW_REPORT") || exit 1
tea pulls create -R origin --base main --head dev --title "release: 发布 v$VERSION" --description "$signature"
```

已有同一候选的 PR 时复用并检查签字。按 PR 编号与候选 SHA 核对 Gitea 的 PR 检查（CI、Security Check、REVIEW_PASS Gate），等适用任务全部成功，分支条件跳过项单列。合并前复核 dev 仍是审核提交，使用 Gitea 原生合并接口锁定 head，合并后核验合并结果和源码树。

```bash
tea api -R origin -X POST -f do=merge -f head_commit_id="$(git rev-parse HEAD)" "repos/{owner}/{repo}/pulls/$PR_NUMBER/merge"
git checkout main
git pull --ff-only origin main
```

`tea api` 可能在 HTTP 错误时退出 0。使用 `tea api -R origin "repos/{owner}/{repo}/pulls/$PR_NUMBER"` 确认 merged、merge_commit_sha、head.sha 与预期一致。dev 没有领先提交时跳过创建和合并，直接同步 main。开启 GitHub 镜像且尚未同步时，当前 main 必须能关联有上述签字的已合并 dev → main PR。

按当前 main SHA、push 事件和 main 分支核对 Gitea Actions 的 CI、Security Check，包含 main 专属检查。可与 §3.2 并行等待，两者全部通过再执行 §3.3。不要用同 SHA 的其他分支或标签工作流代替。

#### 3.2 当前 main 完整 mutation 强制门禁

切换并同步 main 后，对**当前 main fingerprint** 运行全部 6 个核心类。不要传
`MUTATE_TARGET_CLASSES`，否则只是普通开发期的目标集，不能满足正式版完整门禁：

```bash
MAIN_MUTATION_RUN=".superpowers/finish-check-runs/main-release-<版本号>"
python3 skills/scripts/finish-check-exec.py freeze --run-dir "$MAIN_MUTATION_RUN"
python3 skills/scripts/finish-check-exec.py run \
  --run-dir "$MAIN_MUTATION_RUN" --gate mutation
python3 skills/scripts/finish-check-exec.py verify \
  --run-dir "$MAIN_MUTATION_RUN" --require mutation
```

- MSI 必须 ≥ `backend/tests/.mutation-baseline.json` 的 `min_msi`；不达标则停止发布并补测试，禁止下调 baseline 放行。
- mutation 按 `skills/mutation-shards.json` 的六个精确文件逐片运行，完整结果缓存到 `.superpowers/mutation-shard-cache/v1/`；中断或修复后只重跑失效分片，最终按 mutant 数加权汇总。缓存不能替代当前 main fingerprint 的汇总 gate 证据。
- 旧 11818 秒日志实际扩展到 11 个文件、3544 个 mutant 且未完成，不能证明精确六片每次需要 3 小时。Fund 精确完整样本为 108 个 mutant、79 killed、29 untested，mutant 阶段 393.67–411.96 秒，整片最新墙钟 530.424 秒；首次六片完整运行结束前不承诺固定时长。
- 开发机器不配置定时或夜间 mutation；完整门禁仅由 main 正式发布触发。
- `build/release.sh` 会再次执行上述 `verify`，并要求固定目录
  `.superpowers/finish-check-runs/main-release-<版本号>` 的证据与当前源码一致；验证发生在创建 `v<版本号>` / `latest` tag 之前，缺失、失败或 stale 均拒绝发布。

#### 3.3 执行发布

```
bash build/release.sh <版本号>
```

脚本会强制校验：

- 当前必须在 main 分支
- 工作区必须干净
- 本地 main 必须与 origin/main 一致
- 自动打 `v<版本号>` tag 并推送
- 自动把 `latest` tag 移到当前提交并推送
- main/dev 的远程目录和 `releases.json` 记录分别只保留最新 `KEEP_VERSIONS` 条（默认各 5 条）
- 每台目标服务器上传后必须通过远程文件/哈希/latest 链接校验和公网全量下载哈希校验，任一失败则发布失败

脚本在移动标签前预检 Gitea 权限和已配置的 GitHub 同步条件。发布站验收还会将每个公网包与本地包逐一对比。验收通过后自动完成以下操作。

1. 核对 `origin/main`、版本标签、`latest` 指向当前提交。通过 `tea` 发布 Gitea 版本页的 full、upgrade、script 和 `checksums.txt`，更新 latest 页的 full、script，下载回读并校验 SHA256。新页先建草稿，已有页只替换内容变化的附件。Gitea 跳过 GitHub 专用的 Release job，无需重跑标签工作流。
2. 若配置了 `GITHUB_MAIN_PUSH_URL`，只向 GitHub `dev` 快进推送发布提交，使用原 Gitea PR 审核签字创建或复用匹配的 dev → main PR。等待该 PR 的 CI、Security Check 和 REVIEW_PASS Gate 全部成功，复核双方提交，按固定 head 合并。禁止强推 GitHub 或放宽分支保护。GitHub 不接收发布标签。
3. 验证 GitHub main 是发布提交或其直接合并结果，源码树相同，main push 的 CI 和 Security Check 成功。每次等待上限 90 分钟。记录两端 PR、发布页、提交和检查结果。GitHub 合并提交 SHA 可以不同。

若发布站已通过但后续同步失败，保留原 main 和 `build/temp/packages`。查明原因，只有确认运行器失联等基础设施故障才重试对应失败任务。修复后执行 `bash build/release.sh --sync-only <版本号>`，原来指定单站时沿用 `--server`。它重新验证 mutation 证据、发布站、标签与本地包，不移动标签、不构建、不重新上传发布站。已完成的阶段按远端实际状态复核，未全部通过不得报告完成。只读复核可在仓库根目录执行：

```bash
source build/release.conf
python3 build/scripts/release_sync.py verify "$VERSION" "$(git rev-parse HEAD)" --github "${GITHUB_MAIN_PUSH_URL:-}"
```

#### 3.4 发布后：同步分支 + 切回 dev

```
# 把 main 同步回 dev（如果 dev 落后）
git checkout dev
git merge --ff-only main
git push origin dev

# 留在 dev 分支继续开发
```

如果 `--ff-only` 失败（dev 上有 main 没有的提交），改用 `git merge main` 处理冲突后再推。

## 使用示例

```
/remote-release 0.0.13-beta     # 预发布版（dev 通道，任意分支可发）
/remote-release v0.0.13-beta    # 自动去除 v 前缀
/remote-release 1.0.0           # 正式版（必须 main 分支，自动打 tag + latest）
```

## 注意事项

- 构建失败时停止发布流程
- 正式版未在 main 分支或工作区不干净，脚本会直接报错退出，不会自动切换分支
- `latest` tag 始终指向最近一次正式版发布的提交
- 不要手动删除/修改 `v<版本号>` 和 `latest` tag，由脚本统一管理
