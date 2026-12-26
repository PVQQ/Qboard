#!/usr/bin/env bash
# Source deployments only. Back up the site and stop writers before running this.
set -euo pipefail

fail() { printf 'Qboard: %s\n' "$*" >&2; exit 1; }

update_qboard() {
    cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
    local ref=refs/heads/main branch changes target previous
    local -a composer
    if (( $# > 1 )); then fail 'Usage: bash update.sh [vX.Y.Z]'; fi
    if (( $# )); then
        [[ $1 =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || fail 'Expected a stable version such as v1.0.0.'
        ref="refs/tags/$1"
    fi

    for tool in git php flock; do
        command -v "$tool" >/dev/null || fail "Missing command: $tool"
    done
    if command -v composer >/dev/null; then
        composer=(composer)
    elif [[ -f composer.phar ]]; then
        composer=(php composer.phar)
    else
        fail 'Install Composer 2 or provide a verified composer.phar first.'
    fi

    [[ -e .git && -f artisan && -s .env && -f composer.lock ]] || fail 'Expected an installed Qboard Git checkout.'
    branch=$(git symbolic-ref --quiet --short HEAD) || fail 'Switch to the main branch first.'
    [[ $branch == main ]] || fail 'Only the main branch can be updated in place.'
    local lock
    lock=$(git rev-parse --git-path qboard-update.lock)
    exec 9>"$lock"
    flock -n 9 || fail 'An update is already running.'

    changes=$(git status --porcelain --untracked-files=no --ignore-submodules=none)
    [[ -z $changes ]] || fail 'Local changes found. Save them before updating.'
    previous=$(git rev-parse HEAD)
    git fetch --no-tags origin "$ref"
    target=$(git rev-parse --verify 'FETCH_HEAD^{commit}')
    git merge-base --is-ancestor "$previous" "$target" || fail 'History diverged or target is older. No files changed.'
    printf 'Qboard: %s -> %s\n' "$previous" "$target"
    git -c submodule.recurse=false merge --ff-only --no-overwrite-ignore "$target"
    git submodule update --init --recursive --checkout
    "${composer[@]}" install --no-dev --no-interaction --prefer-dist --optimize-autoloader
    php artisan xboard:update --no-interaction
    printf 'Qboard updated to %s. Restart the application and workers.\n' "$target"
}

# Parse the whole function before Git can replace this script during the update.
update_qboard "$@"
