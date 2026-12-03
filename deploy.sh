#!/usr/bin/env bash
# Обновление бота на сервере: подтянуть код, собрать образ, перезапустить сервисы.
# Если сборка упадёт, работающие контейнеры останутся на старой версии.
set -euo pipefail

cd "$(dirname "$0")"
COMPOSE=(docker compose -f compose.prod.yaml)

echo "==> git pull"
git pull --ff-only

echo "==> build"
"${COMPOSE[@]}" build

echo "==> up (миграции выполнит init)"
"${COMPOSE[@]}" up -d

"${COMPOSE[@]}" ps
echo "==> Готово. Логи: docker compose -f compose.prod.yaml logs -f bot"
