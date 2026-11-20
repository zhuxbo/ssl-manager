#!/usr/bin/env bash
set -euo pipefail

if [[ ${GITEA_ACTIONS:-} == true ]]; then
    # Gitea executes the job in the same Docker network as its services.
    mysql_host=mysql
    mysql_port=3306
    redis_host=redis
    redis_port=6379
else
    mysql_host=127.0.0.1
    mysql_port=${MYSQL_HOST_PORT:?缺少 MySQL 映射端口}
    redis_host=127.0.0.1
    redis_port=${REDIS_HOST_PORT:?缺少 Redis 映射端口}
fi

cp .env.example .env
sed -i -E \
    -e 's/^DB_CONNECTION=.*/DB_CONNECTION=mysql/' \
    -e "s/^DB_HOST=.*/DB_HOST=$mysql_host/" \
    -e "s/^DB_PORT=.*/DB_PORT=$mysql_port/" \
    -e 's/^DB_DATABASE=.*/DB_DATABASE=ssl_manager_test/' \
    -e 's/^DB_USERNAME=.*/DB_USERNAME=root/' \
    -e 's/^DB_PASSWORD=.*/DB_PASSWORD=password/' \
    -e "s/^(# )?REDIS_HOST=.*/REDIS_HOST=$redis_host/" \
    -e "s/^(# )?REDIS_PORT=.*/REDIS_PORT=$redis_port/" \
    -e "s/^DB_COLLATION=.*/DB_COLLATION=${MYSQL_COLLATION:?缺少 MySQL 排序规则}/" \
    .env
