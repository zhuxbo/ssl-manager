#!/usr/bin/env bash
# 在忽略目录的源码快照和一次性容器中运行 mutation，避免污染工作树或共享 app 容器。

set -euo pipefail
umask 077

PROJECT_ROOT="$(git rev-parse --show-toplevel)"
WORKSPACE_ROOT="$PROJECT_ROOT/.superpowers/mutation-workspaces"
mkdir -p "$WORKSPACE_ROOT"

LIFECYCLE_SMOKE_SECONDS=""
DRY_RUN=0
PLUGIN_WRITE_SMOKE=0
while [[ $# -gt 0 ]]; do
    case "$1" in
        --lifecycle-smoke-seconds)
            LIFECYCLE_SMOKE_SECONDS="${2:-}"
            if [[ ! "$LIFECYCLE_SMOKE_SECONDS" =~ ^[1-9][0-9]*$ ]]; then
                echo "--lifecycle-smoke-seconds 需要正整数" >&2
                exit 2
            fi
            shift 2
            ;;
        --dry-run)
            DRY_RUN=1
            shift
            ;;
        --plugin-write-smoke)
            PLUGIN_WRITE_SMOKE=1
            shift
            ;;
        *)
            break
            ;;
    esac
done

WORKSPACE="$(mktemp -d "$WORKSPACE_ROOT/run-XXXXXXXX")"
BACKEND_SNAPSHOT="$WORKSPACE/backend"
PLUGINS_SNAPSHOT="$WORKSPACE/plugins"
PEST_TEMP="$WORKSPACE/pest-temp"
PEST_MUTATE_TEMP="$WORKSPACE/pest-mutate-temp"
PEST_MUTATIONS="$PEST_MUTATE_TEMP/mutations"
PEST_MUTATE_CACHE="${MUTATION_PEST_CACHE_DIR:-$PEST_MUTATE_TEMP/pest-mutate-cache}"
SEED_LOG="$WORKSPACE/docker-seed.log"
CONTAINER_NAME="ssl-manager-mutation-$(basename "$WORKSPACE")-$$"
DB_CONTAINER_NAME="${CONTAINER_NAME}-mysql"
SEED_CONTAINER_NAME="${CONTAINER_NAME}-seed"
APP_VOLUME_NAME="${CONTAINER_NAME}-app-data"
PLUGINS_VOLUME_NAME="${CONTAINER_NAME}-plugins-data"
KEEP_WORKSPACE="${MUTATION_KEEP_WORKSPACE:-0}"
DOCKER_CLIENT_PID=""
APP_CONTAINER_STARTED=0
DB_CONTAINER_STARTED=0
SEED_CONTAINER_STARTED=0
APP_VOLUME_CREATED=0
PLUGINS_VOLUME_CREATED=0

is_missing_container_error() {
    local container="$1"
    local output="$2"

    [[ "$output" == *"No such container: $container"* ]] ||
        [[ "$output" == *"no such container: $container"* ]] ||
        [[ "$output" == *"No such object: $container"* ]] ||
        [[ "$output" == *"no such object: $container"* ]]
}

is_missing_volume_error() {
    local volume="$1"
    local output="$2"

    [[ "$output" == *"No such volume: $volume"* ]] ||
        [[ "$output" == *"no such volume: $volume"* ]] ||
        [[ "$output" == *"get $volume: no such volume"* ]]
}

remove_and_confirm_container() {
    local container="$1"
    local attempt
    local inspect_output
    local inspect_rc
    local last_error=""
    local rm_output
    local rm_rc

    for attempt in 1 2 3 4 5; do
        set +e
        rm_output="$(docker rm -f "$container" 2>&1)"
        rm_rc=$?
        set -e
        if [[ "$rm_rc" -ne 0 ]] &&
            ! is_missing_container_error "$container" "$rm_output"; then
            last_error="$rm_output"
        fi

        set +e
        inspect_output="$(docker inspect "$container" 2>&1)"
        inspect_rc=$?
        set -e
        if [[ "$inspect_rc" -ne 0 ]]; then
            if is_missing_container_error "$container" "$inspect_output"; then
                return 0
            fi
            last_error="$inspect_output"
        elif [[ -z "$last_error" ]]; then
            last_error="container 仍然存在"
        fi
        sleep 0.1
    done

    echo "无法确认 container 已删除: $container: ${last_error:-Docker 返回未知错误}" >&2
    return 1
}

remove_and_confirm_volume() {
    local volume="$1"
    local attempt
    local inspect_output
    local inspect_rc
    local last_error=""
    local rm_output
    local rm_rc

    for attempt in 1 2 3 4 5; do
        set +e
        rm_output="$(docker volume rm -f "$volume" 2>&1)"
        rm_rc=$?
        set -e
        if [[ "$rm_rc" -ne 0 ]] &&
            ! is_missing_volume_error "$volume" "$rm_output"; then
            last_error="$rm_output"
        fi

        set +e
        inspect_output="$(docker volume inspect "$volume" 2>&1)"
        inspect_rc=$?
        set -e
        if [[ "$inspect_rc" -ne 0 ]]; then
            if is_missing_volume_error "$volume" "$inspect_output"; then
                return 0
            fi
            last_error="$inspect_output"
        elif [[ -z "$last_error" ]]; then
            last_error="volume 仍然存在"
        fi
        sleep 0.1
    done

    echo "无法确认 volume 已删除: $volume: ${last_error:-Docker 返回未知错误}" >&2
    return 1
}

cleanup() {
    local rc=$?
    trap - EXIT INT TERM HUP

    # docker compose 客户端被中断时，显式删除具名容器并确认它已退出，
    # 之后外层 finish-check 执行器才会释放 backend-runtime / db 锁。
    if [[ -n "$DOCKER_CLIENT_PID" ]]; then
        kill "$DOCKER_CLIENT_PID" >/dev/null 2>&1 || true
        # 必须先等 docker 客户端完全退出，再删除具名容器。否则 compose run
        # 仍在创建容器时 rm 会先返回“not found”，随后容器才启动并永久残留。
        wait "$DOCKER_CLIENT_PID" >/dev/null 2>&1 || true
        DOCKER_CLIENT_PID=""
    fi
    if [[ "$APP_CONTAINER_STARTED" == "1" ]]; then
        remove_and_confirm_container "$CONTAINER_NAME" || rc=1
    fi
    if [[ "$SEED_CONTAINER_STARTED" == "1" ]]; then
        remove_and_confirm_container "$SEED_CONTAINER_NAME" || rc=1
    fi
    if [[ "$DB_CONTAINER_STARTED" == "1" ]]; then
        remove_and_confirm_container "$DB_CONTAINER_NAME" || rc=1
    fi
    if [[ "$APP_VOLUME_CREATED" == "1" ]]; then
        remove_and_confirm_volume "$APP_VOLUME_NAME" || rc=1
    fi
    if [[ "$PLUGINS_VOLUME_CREATED" == "1" ]]; then
        remove_and_confirm_volume "$PLUGINS_VOLUME_NAME" || rc=1
    fi
    if [[ -d "$PEST_MUTATE_CACHE" ]] &&
        ! chmod -R go-rwx "$PEST_MUTATE_CACHE"; then
        echo "无法收紧 mutation Pest cache 权限: $PEST_MUTATE_CACHE" >&2
        rc=1
    fi

    if [[ "$KEEP_WORKSPACE" != "1" ]]; then
        rm -rf "$WORKSPACE"
    else
        printf 'Mutation workspace retained: %s\n' "$WORKSPACE" >&2
    fi
    exit "$rc"
}
trap cleanup EXIT INT TERM HUP

if [[ -n "${MUTATION_PEST_CACHE_DIR:-}" ]] &&
    [[ "$PEST_MUTATE_CACHE" != "$PROJECT_ROOT/.superpowers/mutation-pest-cache/"* ]]; then
    echo "MUTATION_PEST_CACHE_DIR 必须位于项目 .superpowers/mutation-pest-cache/" >&2
    exit 2
fi

mkdir -p \
    "$BACKEND_SNAPSHOT" \
    "$PLUGINS_SNAPSHOT" \
    "$PEST_TEMP" \
    "$PEST_MUTATIONS" \
    "$PEST_MUTATE_CACHE"
chmod 0700 "$PEST_MUTATE_CACHE"
# 快照不复制宿主 .env*/auth.json（.env.example 除外）：容器只用下方固定的测试专用
# APP_KEY / JWT_SECRET，避免把开发机密钥或连接配置带进 mutation 证据。
rsync -a \
    --include '/.env.example' \
    --exclude '/.env' \
    --exclude '/.env.*' \
    --exclude '/.phpunit.result.cache' \
    --exclude '/.upgrade-bootstrap.lock' \
    --exclude 'auth.json' \
    --exclude vendor \
    --exclude storage \
    --exclude 'bootstrap/cache/*.php' \
    "$PROJECT_ROOT/backend/" "$BACKEND_SNAPSHOT/"
while IFS= read -r tracked_gitignore; do
    relative_gitignore="${tracked_gitignore#backend/}"
    snapshot_gitignore="$BACKEND_SNAPSHOT/$relative_gitignore"
    mkdir -p "$(dirname "$snapshot_gitignore")"
    cp "$PROJECT_ROOT/$tracked_gitignore" "$snapshot_gitignore"
done < <(git -C "$PROJECT_ROOT" ls-files 'backend/storage/**/.gitignore')
rsync -a \
    --exclude node_modules \
    --exclude vendor \
    --exclude dist \
    --exclude temp \
    "$PROJECT_ROOT/plugins/" "$PLUGINS_SNAPSHOT/"

# 正式分片只运行其已指纹化的精确测试集。Pest 4 的 mutant 超时由覆盖基线时长推导；
# 窄测试集会把预算压到数秒并制造假 timeout，因此 backend/scripts/test-mutate.sh 为外层
# Pest 注入固定 90 秒下限（与全树基线相当的保守预算），正式汇总仍强制 timeout=0。
if [[ "${MUTATION_FORMAL_SCOPE:-0}" == "1" ]]; then
    MUTATION_PHPUNIT_CONFIG="$BACKEND_SNAPSHOT/phpunit.mutation.xml"
    python3 - "$BACKEND_SNAPSHOT/phpunit.xml" "$MUTATION_PHPUNIT_CONFIG" "$@" <<'PY'
import sys
import xml.etree.ElementTree as ET

source, destination, *test_paths = sys.argv[1:]
if not test_paths:
    raise SystemExit("正式 mutation 测试范围为空")
tree = ET.parse(source)
root = tree.getroot()
testsuites = root.find("testsuites")
if testsuites is None:
    raise SystemExit("phpunit.xml 缺少 testsuites")
testsuites.clear()
# mutant 子进程启动时由该 bootstrap 校验并复用干净测试库（同时加载 vendor/autoload.php）。
root.set("bootstrap", "scripts/mutation-db-reuse.php")
suite = ET.SubElement(testsuites, "testsuite", {"name": "MutationScope"})
for path in test_paths:
    if not path.startswith("tests/") or not path.endswith("Test.php"):
        raise SystemExit(f"无效正式 mutation 测试路径: {path}")
    ET.SubElement(suite, "file").text = path
tree.write(destination, encoding="UTF-8", xml_declaration=True)
PY
    set -- --configuration=phpunit.mutation.xml --testsuite=MutationScope --profile
fi

mkdir -p \
    "$BACKEND_SNAPSHOT/bootstrap/cache" \
    "$BACKEND_SNAPSHOT/storage/app/private" \
    "$BACKEND_SNAPSHOT/storage/app/public" \
    "$BACKEND_SNAPSHOT/storage/framework/cache/data" \
    "$BACKEND_SNAPSHOT/storage/framework/sessions" \
    "$BACKEND_SNAPSHOT/storage/framework/testing" \
    "$BACKEND_SNAPSHOT/storage/framework/views" \
    "$BACKEND_SNAPSHOT/storage/logs" \
    "$BACKEND_SNAPSHOT/storage/pay"

# 资源配额：mutation 容器不得吃满整机（Docker 资源通常与其他任务共享）。
# Pest 的基线 worker 和并行 mutant 数跟随 CPU 配额（经 MUTATE_PROCESSES），
# 避免进程数超过配额后互相争抢、拉长存活 mutant 的耗时。内存上限只作防失控的
# 硬边界，容器内若发生 OOM kill，本轮证据一律作废（见 test-mutate.sh 与下方 MySQL 检查）。
mutation_positive_int() {
    [[ "$1" =~ ^[1-9][0-9]*$ ]]
}
MUTATION_DOCKER_CPUS="$(docker info --format '{{.NCPU}}' 2>/dev/null || true)"
if ! mutation_positive_int "$MUTATION_DOCKER_CPUS"; then
    echo "无法读取 Docker 可用 CPU 数" >&2
    exit 1
fi
if [[ -z "${MUTATION_APP_CPUS:-}" ]]; then
    MUTATION_APP_CPUS=$((MUTATION_DOCKER_CPUS - 2))
    # 大核数机器仍留两个 CPU 给宿主，限制 3 GiB 应用容器的 worker 数。
    ((MUTATION_APP_CPUS <= 10)) || MUTATION_APP_CPUS=10
    ((MUTATION_APP_CPUS >= 1)) || MUTATION_APP_CPUS=1
fi
if [[ -z "${MUTATION_MYSQL_CPUS:-}" ]]; then
    # 每个 Pest 进程同一时刻只在 PHP 或其 MySQL 连接上忙，MySQL 与应用同配额即可
    # 不成为瓶颈；总占用由进程数而非两项配额之和决定。
    MUTATION_MYSQL_CPUS="$MUTATION_APP_CPUS"
fi
for cpu_value in "$MUTATION_APP_CPUS" "$MUTATION_MYSQL_CPUS"; do
    if ! mutation_positive_int "$cpu_value" || ((cpu_value > MUTATION_DOCKER_CPUS)); then
        echo "mutation CPU 配额必须是 1-$MUTATION_DOCKER_CPUS 的整数" >&2
        exit 2
    fi
done
export MUTATION_APP_CPUS MUTATION_MYSQL_CPUS
printf 'Mutation CPU: docker=%s app=%s mysql=%s\n' "$MUTATION_DOCKER_CPUS" "$MUTATION_APP_CPUS" "$MUTATION_MYSQL_CPUS"

# macOS 的 bind mount 适合只做一次输入。先把冻结快照复制到 Docker 原生
# volume，正式 mutation 期间不再跨宿主文件系统读取大量 PHP/vendor 小文件。
touch "$SEED_LOG"
chmod 0600 "$SEED_LOG"
APP_VOLUME_CREATED=1
docker volume create "$APP_VOLUME_NAME" >/dev/null
PLUGINS_VOLUME_CREATED=1
docker volume create "$PLUGINS_VOLUME_NAME" >/dev/null
# 先启动一次性 MySQL，让 tmpfs 数据库初始化与快照复制重叠。
# 等 compose 返回后才启动 seed，取消时仍只需跟踪一个前台客户端。
DB_CONTAINER_STARTED=1
docker compose \
    --project-directory "$PROJECT_ROOT" \
    --profile tools \
    run --rm --no-deps -d \
    --name "$DB_CONTAINER_NAME" \
    mutation-mysql >/dev/null

SEED_CONTAINER_STARTED=1
docker compose \
    --project-directory "$PROJECT_ROOT" \
    --profile tools \
    run --rm --no-deps \
    --name "$SEED_CONTAINER_NAME" \
    --entrypoint /bin/bash \
    -v "$BACKEND_SNAPSHOT:/source:ro" \
    -v "$PROJECT_ROOT/backend/vendor:/source-vendor:ro" \
    -v "$PLUGINS_SNAPSHOT:/source-plugins:ro" \
    -v "$APP_VOLUME_NAME:/native-app" \
    -v "$PLUGINS_VOLUME_NAME:/native-plugins" \
    mutation-app \
    -lc 'set -euo pipefail
cp -a /source/. /native-app/
mkdir -p /native-app/vendor
cp -a /source-vendor/. /native-app/vendor/
cp -a /source-plugins/. /native-plugins/
rm -rf \
    /native-app/vendor/pestphp/pest/.temp \
    /native-app/vendor/pestphp/pest-plugin-mutate/.temp
mkdir -p \
    /native-app/vendor/pestphp/pest/.temp \
    /native-app/vendor/pestphp/pest-plugin-mutate/.temp/mutations \
    /native-app/vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache' \
    >"$SEED_LOG" 2>&1 &
DOCKER_CLIENT_PID=$!
set +e
wait "$DOCKER_CLIENT_PID"
seed_rc=$?
set -e
DOCKER_CLIENT_PID=""
if [[ "$seed_rc" -ne 0 ]]; then
    cat "$SEED_LOG" >&2
    echo "mutation 原生 volume 初始化失败" >&2
    exit "$seed_rc"
fi
remove_and_confirm_container "$SEED_CONTAINER_NAME"
SEED_CONTAINER_STARTED=0

db_ready=0
for _ in $(seq 1 90); do
    if docker exec "$DB_CONTAINER_NAME" \
        mysqladmin ping -h 127.0.0.1 -uroot -ppassword --silent \
        >/dev/null 2>&1; then
        db_ready=1
        break
    fi
    if ! docker inspect "$DB_CONTAINER_NAME" >/dev/null 2>&1; then
        echo "mutation MySQL 容器在就绪前退出" >&2
        exit 1
    fi
    sleep 1
done
if [[ "$db_ready" != "1" ]]; then
    echo "mutation MySQL 90 秒内未就绪" >&2
    exit 1
fi

docker_args=(
    compose
    --project-directory "$PROJECT_ROOT"
    run --rm --no-deps
    --name "$CONTAINER_NAME"
    --entrypoint /bin/bash
    -e APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
    -e JWT_SECRET=ssl-manager-mutation-testing-only-jwt-secret-0000000000000000
    -e DB_CONNECTION=mysql
    -e "DB_HOST=$DB_CONTAINER_NAME"
    -e DB_PORT=3306
    -e DB_DATABASE=ssl_manager_test
    -e DB_USERNAME=root
    -e DB_PASSWORD=password
    -e MUTATE_MIN_MSI=0
    -e "MUTATE_TARGET_CLASSES=${MUTATE_TARGET_CLASSES:-}"
    -e "MUTATE_TARGET_PATHS=${MUTATE_TARGET_PATHS:-}"
    -e "MUTATION_FORMAL_SCOPE=${MUTATION_FORMAL_SCOPE:-0}"
    -e "MUTATE_DB_REUSE=${MUTATION_FORMAL_SCOPE:-0}"
    -e COLUMNS=200
    -e "MUTATE_DRY_RUN=$DRY_RUN"
    -e "MUTATE_PROCESSES=$MUTATION_APP_CPUS"
    -v "$APP_VOLUME_NAME:/var/www"
    -v "$PLUGINS_VOLUME_NAME:/var/plugins"
)
if [[ -n "${MUTATION_PEST_CACHE_DIR:-}" ]]; then
    docker_args+=(
        -v "$PEST_MUTATE_CACHE:/var/www/vendor/pestphp/pest-plugin-mutate/.temp/pest-mutate-cache"
    )
fi
docker_args+=(mutation-app)

APP_CONTAINER_STARTED=1
if [[ -n "$LIFECYCLE_SMOKE_SECONDS" ]]; then
    docker "${docker_args[@]}" \
        -lc 'exec sleep "$1"' bash "$LIFECYCLE_SMOKE_SECONDS" &
elif [[ "$PLUGIN_WRITE_SMOKE" == "1" ]]; then
    docker "${docker_args[@]}" \
        -lc 'exec php artisan test tests/Feature/Services/PluginManagerMigrationRollbackTest.php' &
else
    # storage 挂载 tmpfs 后快照里的目录被遮住，Blade 启动时需要能解析编译目录。
    docker "${docker_args[@]}" \
        -lc 'set -e
umask 077
mkdir -p storage/framework/views
php artisan migrate --force --no-interaction
exec bash scripts/test-mutate.sh "$@"' bash "$@" &
fi
DOCKER_CLIENT_PID=$!

set +e
wait "$DOCKER_CLIENT_PID"
rc=$?
set -e
DOCKER_CLIENT_PID=""

# MySQL 在运行中被 OOM kill 或退出时，后续 mutant 会因连接失败而被 Pest 误计为击杀。
# 因此无论 Pest 退出码如何，都要求一次性 MySQL 仍在运行且其 cgroup 未发生 OOM kill。
if [[ -z "$LIFECYCLE_SMOKE_SECONDS" ]]; then
    db_running="$(docker inspect -f '{{.State.Running}}' "$DB_CONTAINER_NAME" 2>/dev/null || true)"
    db_oom_kills="$(docker exec "$DB_CONTAINER_NAME" \
        awk '$1 == "oom_kill" { print $2 }' /sys/fs/cgroup/memory.events 2>/dev/null || true)"
    if [[ "$db_running" != "true" ]] || [[ "$db_oom_kills" != "0" ]]; then
        echo "mutation MySQL 运行中退出或发生 OOM kill（running=${db_running:-unknown} oom_kill=${db_oom_kills:-unknown}），本轮证据无效" >&2
        exit 1
    fi
fi
exit "$rc"
