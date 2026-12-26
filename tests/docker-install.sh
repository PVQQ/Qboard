#!/usr/bin/env bash
# Run with a local tag or a pulled digest. No production volumes or network.
set -euo pipefail
image=${1:?image required}
revision=${2:-}
if [[ -n $revision ]]; then
    test "$(docker image inspect "$image" --format '{{index .Config.Labels "org.opencontainers.image.revision"}}')" = "$revision"
    test "$(docker run --rm --network none --entrypoint git "$image" rev-parse HEAD)" = "$revision"
fi
cd "$(mktemp -d)"
touch .env
mkdir data
run=(docker run --rm --network none -v "$PWD/.env:/www/.env" -v "$PWD/data:/www/.docker/.data")
"${run[@]}" -e ENABLE_SQLITE=true -e ENABLE_REDIS=true -e ADMIN_ACCOUNT=smoke@example.org "$image" php artisan xboard:install --no-interaction >install.log 2>&1
grep -Eq '^INSTALLED=(1|true)$' .env
test -s data/database.sqlite
before=$(grep '^APP_KEY=.' .env)
"${run[@]}" --entrypoint php "$image" artisan qboard:preflight
"${run[@]}" -e CACHE_DRIVER=array -e QUEUE_CONNECTION=sync -e SESSION_DRIVER=array "$image" php artisan migrate:status >status.log
grep -q '更新完毕' status.log
grep -q 'create_pages.*Ran' status.log
if grep -q Pending status.log; then exit 1; fi
test "$before" = "$(grep '^APP_KEY=.' .env)"
