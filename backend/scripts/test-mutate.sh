#!/usr/bin/env bash
# 资金核心变异测试门禁
# 跑 pest-plugin-mutate 验证测试质量，MSI 不退步则 PASS
# 用法: bash backend/scripts/test-mutate.sh [extra-pest-args...]

set -euo pipefail

cd "$(dirname "$0")/.."

BASELINE_FILE="tests/.mutation-baseline.json"

if [[ ! -f "$BASELINE_FILE" ]]; then
    echo "❌ baseline 文件不存在: $BASELINE_FILE" >&2
    echo "首次跑请先生成 baseline，命令见 skills/backend/core.md 变异测试章节" >&2
    exit 1
fi

if ! command -v jq >/dev/null 2>&1; then
    echo "❌ 需要 jq (brew install jq)" >&2
    exit 1
fi

MIN_MSI="${MUTATE_MIN_MSI:-$(jq -r '.min_msi' "$BASELINE_FILE")}"

if [[ -z "$MIN_MSI" || "$MIN_MSI" == "null" ]]; then
    echo "❌ baseline 文件缺少 min_msi 字段" >&2
    exit 1
fi

echo "═══ 资金核心变异测试门禁 ═══"
echo "Baseline MSI 门槛: ≥ ${MIN_MSI}%"
echo ""

DEFAULT_MUTATE_CLASSES=(
    'App\Models\Fund'
    'App\Models\Transaction'
    'App\Services\Acme\Action'
    'App\Services\Order\Action'
    'App\Services\Order\AutoRenewService'
    'App\Services\FundAudit\FundInvariants'
)
DEFAULT_MUTATE_PATHS=(
    'app/Models/Fund.php'
    'app/Models/Transaction.php'
    'app/Services/Acme/Action.php'
    'app/Services/Order/Action.php'
    'app/Services/Order/AutoRenewService.php'
    'app/Services/FundAudit/FundInvariants.php'
)
MUTATE_CLASSES=()
MUTATE_PATHS=()
if [[ -n "${MUTATE_TARGET_CLASSES:-}" ]]; then
    IFS=',' read -r -a REQUESTED_CLASSES <<<"$MUTATE_TARGET_CLASSES"
    for class in "${REQUESTED_CLASSES[@]}"; do
        class="${class#"${class%%[![:space:]]*}"}"
        class="${class%"${class##*[![:space:]]}"}"
        if [[ ! "$class" =~ ^[A-Z][A-Za-z0-9_]*(\\[A-Z][A-Za-z0-9_]*)+$ ]]; then
            echo "❌ 无效 mutation class: $class" >&2
            exit 2
        fi
        MUTATE_CLASSES+=("$class")
    done
    if [[ -n "${MUTATE_TARGET_PATHS:-}" ]]; then
        IFS=',' read -r -a REQUESTED_PATHS <<<"$MUTATE_TARGET_PATHS"
        for path in "${REQUESTED_PATHS[@]}"; do
            path="${path#"${path%%[![:space:]]*}"}"
            path="${path%"${path##*[![:space:]]}"}"
            MUTATE_PATHS+=("$path")
        done
    else
        for class in "${MUTATE_CLASSES[@]}"; do
            relative_class="${class#App\\}"
            MUTATE_PATHS+=("app/$(printf '%s' "$relative_class" | tr '\\' '/').php")
        done
    fi
else
    MUTATE_CLASSES=("${DEFAULT_MUTATE_CLASSES[@]}")
    MUTATE_PATHS=("${DEFAULT_MUTATE_PATHS[@]}")
fi

if [[ "${#MUTATE_CLASSES[@]}" -ne "${#MUTATE_PATHS[@]}" ]]; then
    echo "❌ mutation class 与 path 数量不一致" >&2
    exit 2
fi
for path in "${MUTATE_PATHS[@]}"; do
    if [[ ! "$path" =~ ^app/([A-Za-z0-9_]+/)*[A-Za-z0-9_]+\.php$ ]] ||
        [[ ! -f "$path" ]]; then
        echo "❌ 无效 mutation path: $path" >&2
        exit 2
    fi
done

MUTATE_CLASS_FILTER="$(
    IFS=,
    echo "${MUTATE_CLASSES[*]}"
)"
MUTATE_PATH_FILTER="$(
    IFS=,
    echo "${MUTATE_PATHS[*]}"
)"
printf 'Mutation targets:\n'
for index in "${!MUTATE_CLASSES[@]}"; do
    printf '  - %s (%s)\n' "${MUTATE_CLASSES[$index]}" "${MUTATE_PATHS[$index]}"
done
printf 'Mutation class filter: %s\n' "$MUTATE_CLASS_FILTER"
printf 'Mutation path filter: %s\n' "$MUTATE_PATH_FILTER"
echo ""

if [[ "${MUTATE_DRY_RUN:-0}" == "1" ]]; then
    exit 0
fi

# 覆盖率驱动：镜像默认 pcov.enabled=0（省普通 `make test` 的每行 hook 开销），只在
# 覆盖基线中开启。pcov.enabled=1 会在进程启动时接管 zend_execute_ex，即使不采集覆盖率
# 也让每条 opcode 走慢路径（同一测试集实测约慢 20%）。因此不能写进会被继承的
# PHP_INI_SCAN_DIR：Pest 为每个 mutant 启动的 `vendor/bin/pest` 子进程只执行测试。
# 做法：用临时 php 包装器加 `-d pcov.enabled=1` 启动外层 Pest，并通过 PHP_BINARY
# 让 ParaTest 基线 worker 复用同一包装器；mutant 子进程经 shebang 解析到普通 php。
# （宿主机若只有 xdebug，走下方 XDEBUG_MODE=coverage 兼容路径。）
#
# mutant 超时下限由 scripts/mutation-timeout-floor.php 只注入外层 Pest：超时仍按
# max(覆盖基线时长, 90s) 推导，但不再在基线里 sleep 空等。
MUTATE_TIMEOUT_FLOOR_SECONDS=90
TIMEOUT_FLOOR_PREPEND="$(pwd)/scripts/mutation-timeout-floor.php"
if [[ ! -f "$TIMEOUT_FLOOR_PREPEND" ]]; then
    echo "❌ 缺少 mutation 超时下限注入脚本: $TIMEOUT_FLOOR_PREPEND" >&2
    exit 1
fi
COVERAGE_PHP_DIR=""
MUTATE_DB_REUSE_DIR=""
MUTATE_LOG="$(mktemp)"
cleanup_mutate() {
    rm -f "$MUTATE_LOG"
    if [[ -n "$COVERAGE_PHP_DIR" ]]; then
        rm -rf "$COVERAGE_PHP_DIR"
    fi
    if [[ -n "$MUTATE_DB_REUSE_DIR" ]]; then
        rm -rf "$MUTATE_DB_REUSE_DIR"
    fi
}
trap cleanup_mutate EXIT
PEST_LAUNCHER=()
# pipefail 下不能用 grep -q：命中后提前关闭管道会让 php -m 偶发 SIGPIPE，
# 从而把已安装的 pcov 误判为缺失。
if php -m | grep -iE '^pcov$' >/dev/null; then
    REAL_PHP="$(command -v php)"
    # mutation 容器的 tmpfs 默认 noexec；临时目录不可执行时退回项目根（原生 volume）。
    for candidate_root in "${TMPDIR:-/tmp}" "$(pwd)"; do
        COVERAGE_PHP_DIR="$(mktemp -d "$candidate_root/.mutate-php.XXXXXX")" || continue
        COVERAGE_PHP="$COVERAGE_PHP_DIR/php-coverage"
        printf '#!/bin/sh\nexec %q -d pcov.enabled=1 -d pcov.directory=%q "$@"\n' \
            "$REAL_PHP" "$(pwd)" >"$COVERAGE_PHP"
        chmod 0700 "$COVERAGE_PHP"
        if "$COVERAGE_PHP" -r 'exit(ini_get("pcov.enabled") ? 0 : 1);' 2>/dev/null; then
            break
        fi
        rm -rf "$COVERAGE_PHP_DIR"
        COVERAGE_PHP_DIR=""
    done
    if [[ -z "$COVERAGE_PHP_DIR" ]]; then
        echo "❌ 无法为覆盖基线启用 pcov" >&2
        exit 1
    fi
    PEST_LAUNCHER=(env "PHP_BINARY=$COVERAGE_PHP" "$COVERAGE_PHP")
else
    PEST_LAUNCHER=(env XDEBUG_MODE=coverage php)
fi
PEST_LAUNCHER+=(-d "auto_prepend_file=$TIMEOUT_FLOOR_PREPEND")
export MUTATE_TIMEOUT_FLOOR_SECONDS

# Pest/ParaTest 用 nproc 推导基线 worker 与并行 mutant 数；nproc 遵循 OMP_NUM_THREADS。
# 不能传 --processes：Pest 会把它原样转给串行 mutant 子进程，子进程拒绝未知参数后
# 被误计为“击杀”。MUTATE_PROCESSES 由隔离容器按 CPU 配额设置。
if [[ -n "${MUTATE_PROCESSES:-}" ]]; then
    if [[ ! "$MUTATE_PROCESSES" =~ ^[1-9][0-9]*$ ]]; then
        echo "❌ MUTATE_PROCESSES 必须是正整数" >&2
        exit 2
    fi
    export OMP_NUM_THREADS="$MUTATE_PROCESSES"
fi

# mutant 子进程若被 OOM kill（退出码 137）会被 Pest 计为“击杀”。在有内存上限的隔离
# 容器里比较 Pest 前后 cgroup 的 oom_kill 计数，任何新增都使本轮结果作废。
MEMORY_EVENTS=/sys/fs/cgroup/memory.events
read_oom_kills() {
    if [[ -r "$MEMORY_EVENTS" ]]; then
        awk '$1 == "oom_kill" { print $2 }' "$MEMORY_EVENTS"
    fi
}
OOM_KILLS_BEFORE="$(read_oom_kills)"

# 正式 mutation 在 mutant 子进程之间复用已验证干净的测试库（scripts/mutation-db-reuse.php
# 作为 phpunit.mutation.xml 的 bootstrap）。先用与 RefreshDatabase 相同的 migrate:fresh
# 构建参考指纹；参考不可复现时只关闭复用。每个子进程都记录一次检查结果。
if [[ "${MUTATE_DB_REUSE:-0}" == "1" ]]; then
    MUTATE_DB_REUSE_DIR="$(mktemp -d)"
    export MUTATE_DB_REUSE_DIR
    php scripts/mutation-db-reuse.php reference phpunit.xml
fi

# bootstrap/cache TOCTOU flake 自愈：cache:clear-all / backup 类命令测试在 --parallel 下清掉所有 worker
# 共享的 bootstrap/cache/{packages,services}.php，覆盖率放大窗口 → baseline 轮偶发 require 失败中断。
# 仅对该签名自动重试（重建 cache + 重跑），不掩盖真实测试失败 / MSI 不达标。
attempt=0
max_attempts=5
while :; do
    attempt=$((attempt + 1))
    set +e
    php artisan package:discover --ansi >/dev/null 2>&1 # 每轮重建 cache；失败也不中断（在 set +e 区），pest 缺 cache 会命中下方 retry 自愈
    if [[ -n "$MUTATE_DB_REUSE_DIR" ]]; then
        : >"$MUTATE_DB_REUSE_DIR/decisions.log" # 只统计最后一次 Pest 尝试
    fi
    "${PEST_LAUNCHER[@]}" ./vendor/bin/pest --mutate \
        --class="$MUTATE_CLASS_FILTER" \
        --path="$MUTATE_PATH_FILTER" \
        --covered-only \
        --parallel \
        --min="$MIN_MSI" \
        "$@" 2>&1 | tee "$MUTATE_LOG"
    rc=${PIPESTATUS[0]}
    set -e
    if [ "$rc" -ne 0 ] && [ "$attempt" -lt "$max_attempts" ] &&
        grep -qE 'bootstrap/cache/(packages|services)\.php.*Failed to open stream' "$MUTATE_LOG"; then
        echo "⚠ bootstrap/cache TOCTOU flake（第 ${attempt}/${max_attempts} 次），重建 cache 后重试…" >&2
        continue
    fi
    break
done
if [[ -n "$MUTATE_DB_REUSE_DIR" ]]; then
    php scripts/mutation-db-reuse.php summary
fi
OOM_KILLS_AFTER="$(read_oom_kills)"
if [[ "${OOM_KILLS_AFTER:-0}" != "${OOM_KILLS_BEFORE:-0}" ]]; then
    echo "❌ mutation 期间容器发生 OOM kill（${OOM_KILLS_BEFORE:-0} → ${OOM_KILLS_AFTER:-0}），被杀进程会被误计为击杀，本轮结果无效" >&2
    exit 1
fi
exit "$rc"
