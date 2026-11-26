#!/usr/bin/env bash
set -euo pipefail

# 为 CI 中的 shivammathur/setup-php 提供网络可靠性、本地离线缓存与失败重试辅助。
# 仅改变环境准备方式，不改变任何测试矩阵或检查门禁。

CMD=${1:-}
if [[ -z $CMD ]]; then
    echo "用法: $0 <prepare|stage-cache|reset-for-retry|save-cache|cleanup> [args...]" >&2
    exit 1
fi
shift

SUDO=""
if [[ $(id -u) -ne 0 ]] && command -v sudo >/dev/null 2>&1; then
    SUDO="sudo"
fi

CURLRC_MARKER="# ssl-manager-setup-php-ci-managed"
CURLRC_BACKUP_DIR="${RUNNER_TEMP:-/tmp}/ssl-manager-curlrc-backup"

write_curlrc_file() {
    local target=$1
    local use_sudo=${2:-false}
    local backup_name=$3
    local backup_file="${CURLRC_BACKUP_DIR}/${backup_name}"

    mkdir -p "$CURLRC_BACKUP_DIR"

    if [[ $use_sudo == true ]]; then
        if $SUDO test -f "$target" && ! $SUDO grep -Fq "$CURLRC_MARKER" "$target" 2>/dev/null; then
            $SUDO cp -a "$target" "$backup_file"
            $SUDO chown "$(id -u):$(id -g)" "$backup_file"
        fi
        $SUDO tee "$target" >/dev/null <<EOF
${CURLRC_MARKER}
--ipv4
--retry 5
--retry-delay 3
--retry-all-errors
--connect-timeout 20
--speed-limit 10240
--speed-time 30
EOF
    else
        if [[ -f $target ]] && ! grep -Fq "$CURLRC_MARKER" "$target" 2>/dev/null; then
            cp -a "$target" "$backup_file"
        fi
        cat >"$target" <<EOF
${CURLRC_MARKER}
--ipv4
--retry 5
--retry-delay 3
--retry-all-errors
--connect-timeout 20
--speed-limit 10240
--speed-time 30
EOF
    fi
}

restore_curlrc_file() {
    local target=$1
    local use_sudo=${2:-false}
    local backup_name=$3
    local backup_file="${CURLRC_BACKUP_DIR}/${backup_name}"

    if [[ $use_sudo == true ]]; then
        if [[ -f $backup_file ]]; then
            $SUDO cp -a "$backup_file" "$target"
        elif $SUDO test -f "$target" && $SUDO grep -Fq "$CURLRC_MARKER" "$target" 2>/dev/null; then
            $SUDO rm -f "$target"
        fi
    else
        if [[ -f $backup_file ]]; then
            cp -a "$backup_file" "$target"
        elif [[ -f $target ]] && grep -Fq "$CURLRC_MARKER" "$target" 2>/dev/null; then
            rm -f "$target"
        fi
    fi
}

compute_cache_keys() {
    local php_version=$1
    local cache_dir=$2
    local os_id="linux"
    local os_version="unknown"
    local arch
    arch="$(uname -m)"

    if [[ -r /etc/os-release ]]; then
        # shellcheck disable=SC1091
        . /etc/os-release
        os_id="${ID:-linux}"
        os_version="${VERSION_ID:-unknown}"
    fi

    local is_gitea="false"
    if [[ ${GITEA_ACTIONS:-} == true ]]; then
        is_gitea="true"
    fi

    local prefix="gitea-php-ci-v1-${os_id}${os_version}-${arch}-php${php_version}"
    local cache_key="${prefix}"

    if [[ -n ${GITHUB_OUTPUT:-} ]]; then
        {
            echo "is_gitea=${is_gitea}"
            echo "cache_key=${cache_key}"
            echo "restore_key=${prefix}"
            echo "cache_dir=${cache_dir}"
        } >>"$GITHUB_OUTPUT"
    fi
}

cmd_prepare() {
    local php_version=${1:?缺少 php-version}
    local cache_dir="${RUNNER_TEMP:-/tmp}/php-ci-cache"

    mkdir -p "${cache_dir}/apt-archives" "${cache_dir}/tarballs" "${cache_dir}/setup-php-tools"

    if [[ "$(uname -s)" == "Linux" ]]; then
        if [[ -d /etc/apt/apt.conf.d ]]; then
            $SUDO rm -f /etc/apt/apt.conf.d/docker-clean
            $SUDO tee /etc/apt/apt.conf.d/99-ci-reliability >/dev/null <<'EOF'
Acquire::ForceIPv4 "true";
Acquire::Retries "5";
Acquire::http::Timeout "30";
Acquire::https::Timeout "30";
Acquire::BrokenProxy "true";
APT::Keep-Downloaded-Packages "true";
Binary::apt::APT::Keep-Downloaded-Packages "true";
Binary::apt-get::APT::Keep-Downloaded-Packages "true";
EOF
        fi

        write_curlrc_file "${HOME}/.curlrc" false "user.curlrc"
        if [[ ${HOME} != "/root" ]] && [[ -n $SUDO || $(id -u) -eq 0 ]]; then
            write_curlrc_file "/root/.curlrc" true "root.curlrc"
        fi
    fi

    compute_cache_keys "$php_version" "$cache_dir"
}

find_cached_tarball() {
    local php_version=$1
    local cache_dir=$2
    local os_id=""
    local os_version=""
    local arch_suffix=""

    if [[ -r /etc/os-release ]]; then
        # shellcheck disable=SC1091
        . /etc/os-release
        os_id="${ID:-}"
        os_version="${VERSION_ID:-}"
    fi
    case "$(uname -m)" in
        aarch64 | arm64) arch_suffix="_arm64" ;;
        *) arch_suffix="" ;;
    esac

    local expected="${cache_dir}/tarballs/php_${php_version}+${os_id}${os_version}${arch_suffix}.tar.zst"
    if [[ -f $expected ]]; then
        printf '%s\n' "$expected"
        return 0
    fi
    return 1
}

cmd_stage_cache() {
    local php_version=${1:?缺少 php-version}
    local cache_dir=${2:?缺少 cache-dir}

    if [[ "$(uname -s)" != "Linux" ]]; then
        return 0
    fi

    shopt -s nullglob
    local debs=("${cache_dir}"/apt-archives/*.deb)
    shopt -u nullglob

    if ((${#debs[@]} > 0)) && [[ -d /var/cache/apt/archives ]]; then
        echo "恢复 ${#debs[@]} 个已缓存 APT .deb 包到 /var/cache/apt/archives"
        $SUDO cp -n "${debs[@]}" /var/cache/apt/archives/ || true
    fi

    local tarball=""
    if ! tarball="$(find_cached_tarball "$php_version" "$cache_dir")"; then
        echo "未命中 PHP ${php_version} 预编译包缓存，交由 setup-php 在线安装"
        return 0
    fi

    if ((${#debs[@]} == 0)); then
        echo "缺少配套 APT 依赖包缓存，跳过离线预装，交由 setup-php 安装"
        return 0
    fi

    echo "命中 PHP ${php_version} 本地缓存（${tarball}），执行离线预装..."
    if ! $SUDO env DEBIAN_FRONTEND=noninteractive apt-get install -y --no-download --no-install-recommends \
        -o Dpkg::Options::="--force-confold" \
        "${debs[@]}"; then
        echo "::warning::离线安装缓存 APT 依赖未闭合，回退由 setup-php 在线补齐"
        return 0
    fi

    if ! command -v zstd >/dev/null 2>&1 || ! zstd -t "$tarball" >/dev/null 2>&1; then
        echo "::warning::缓存 PHP 压缩包校验失败，回退由 setup-php 在线安装"
        return 0
    fi

    $SUDO mkdir -m 777 -p \
        /var/run /run/php /lib/systemd/system /usr/lib/tmpfiles.d \
        /etc/apache2/mods-available /etc/apache2/conf-available \
        /etc/apache2/sites-available /etc/nginx/sites-available \
        /usr/lib/apache2/modules

    if ! $SUDO tar -I zstd -xf "$tarball" -C / --no-same-owner; then
        echo "::warning::解压缓存 PHP 压缩包失败，清理后回退由 setup-php 在线安装"
        $SUDO rm -f "/usr/bin/php${php_version}" "/usr/bin/php-config${php_version}"
        return 0
    fi
    $SUDO ldconfig 2>/dev/null || true

    if [[ -x "/usr/bin/php${php_version}" && -x "/usr/bin/php-config${php_version}" ]] &&
        "/usr/bin/php${php_version}" -v >/dev/null 2>&1 &&
        "/usr/bin/php-config${php_version}" --version >/dev/null 2>&1; then
        local php_banner
        php_banner="$("/usr/bin/php${php_version}" -v | head -n 1)"
        echo "PHP ${php_version} 离线预装校验通过：${php_banner}"
    else
        echo "::warning::离线预装 PHP ${php_version} 不可执行，清理后回退由 setup-php 在线安装"
        $SUDO rm -f "/usr/bin/php${php_version}" "/usr/bin/php-config${php_version}"
    fi
}

cmd_reset_for_retry() {
    local php_version=${1:?缺少 php-version}
    local attempt=${2:-2}
    local sleep_seconds=5
    if ((attempt >= 3)); then
        sleep_seconds=15
    fi

    echo "::warning::setup-php 第 $((attempt - 1)) 次失败，清理临时状态并在 ${sleep_seconds}s 后进行第 ${attempt} 次重试（开启 SETUP_PHP_TRACE=1）"
    if [[ "$(uname -s)" == "Linux" ]]; then
        $SUDO rm -f /tmp/setup_php /tmp/os_lists /tmp/os_lists_* "/tmp/php_${php_version}"*.tar.zst \
            "/usr/bin/php${php_version}" "/usr/bin/php-config${php_version}"
        $SUDO rm -rf /var/lib/apt/lists/*
    fi
    sleep "$sleep_seconds"
}

cmd_save_cache() {
    local php_version=${1:?缺少 php-version}
    local cache_dir=${2:?缺少 cache-dir}

    if [[ "$(uname -s)" != "Linux" ]]; then
        return 0
    fi

    mkdir -p "${cache_dir}/apt-archives" "${cache_dir}/tarballs" "${cache_dir}/setup-php-tools"

    shopt -s nullglob
    local debs=(/var/cache/apt/archives/*.deb)
    local tarballs=("/tmp/php_${php_version}+"*.tar.zst)
    shopt -u nullglob

    if ((${#debs[@]} > 0)); then
        cp -n "${debs[@]}" "${cache_dir}/apt-archives/" || true
    fi

    if ((${#tarballs[@]} > 0)) && command -v zstd >/dev/null 2>&1; then
        local tb
        for tb in "${tarballs[@]}"; do
            if zstd -t "$tb" >/dev/null 2>&1; then
                cp -f "$tb" "${cache_dir}/tarballs/"
            fi
        done
    fi

    # 清除指向缓存目录外部的符号链接，避免 actions/cache 打包时出现悬挂链接告警
    $SUDO find "${cache_dir}/setup-php-tools" -maxdepth 1 -type l -delete 2>/dev/null || true
    $SUDO chown -R "$(id -u):$(id -g)" "$cache_dir" 2>/dev/null || true
}

cmd_cleanup() {
    if [[ "$(uname -s)" == "Linux" ]]; then
        restore_curlrc_file "${HOME}/.curlrc" false "user.curlrc"
        if [[ ${HOME} != "/root" ]] && [[ -n $SUDO || $(id -u) -eq 0 ]]; then
            restore_curlrc_file "/root/.curlrc" true "root.curlrc"
        fi
        rm -rf "$CURLRC_BACKUP_DIR"
    fi
}

case "$CMD" in
    prepare) cmd_prepare "$@" ;;
    stage-cache) cmd_stage_cache "$@" ;;
    reset-for-retry) cmd_reset_for_retry "$@" ;;
    save-cache) cmd_save_cache "$@" ;;
    cleanup) cmd_cleanup "$@" ;;
    *)
        echo "未知子命令: ${CMD}" >&2
        exit 1
        ;;
esac
