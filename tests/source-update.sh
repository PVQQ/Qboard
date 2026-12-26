#!/usr/bin/env bash
set -euo pipefail
root=$(mktemp -d)
trap 'rm -rf -- "$root"' EXIT
export HOME="$root" PATH="$root/bin:$PATH" LOG="$root/calls"
export GIT_CONFIG_NOSYSTEM=1
mkdir "$root/bin"
cat > "$root/bin/php" <<'STUB'
#!/usr/bin/env bash
echo "${0##*/} $*" >> "$LOG"
[[ ${FAIL_AT:-} != "${0##*/}" ]]
STUB
chmod +x "$root/bin/php"
cp "$root/bin/php" "$root/bin/composer"
git init -q -b main "$root/origin"
cp update.sh "$root/origin/"
cd "$root/origin"
git config user.email test@example.org
git config user.name Tester
touch composer.lock artisan
printf '.env\n.docker/\n' > .gitignore
git add .
git commit -qm initial
git clone -q . "$root/site with spaces"
echo new > version.txt
git add version.txt
git commit -qm second
git tag v1.0.0
echo newer > version.txt
git commit -qam third
cd "$root/site with spaces"
git config user.email test@example.org
git config user.name Tester
echo INSTALLED=true > .env
mkdir -p .docker/.data
chmod 750 .docker/.data

reject_update() {
    if bash update.sh "$@"; then echo "Unexpected success: $*" >&2; exit 1; fi
}
old=$(git rev-parse HEAD)
reject_update --help
echo keep > artisan
reject_update
grep -qx keep artisan
git add artisan
reject_update
git restore --staged --worktree artisan
git switch -qc work
reject_update
git switch -q main
git remote set-url origin "$root/missing"
reject_update
git remote set-url origin "$root/origin"
git commit -qm local --allow-empty
reject_update
git branch local-copy
git switch -q local-copy
git branch -f main "$old"
git switch -q main
echo local > version.txt
reject_update
grep -qx local version.txt
rm version.txt
test "$(git rev-parse HEAD)" = "$old"
test ! -e "$LOG"
FAIL_AT=composer reject_update v1.0.0
grep -qx new version.txt
test "$(wc -l < "$LOG")" -eq 1
grep -q '^composer install --no-dev' "$LOG"
FAIL_AT=php reject_update v1.0.0
grep -qx 'php artisan xboard:update --no-interaction' "$LOG"
bash update.sh
grep -qx newer version.txt
reject_update v1.0.0
test "$(stat -c %a .docker/.data)" = 750
grep -qx INSTALLED=true .env
test ! -f "$HOME/.gitconfig"
echo 'Source updater tests passed.'
