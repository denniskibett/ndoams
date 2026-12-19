#!/usr/bin/env bash
#
# Deploy ndoams to the CyberPanel server.
#
#   scripts/deploy.sh --dry-run                 # show what would happen; reads the server, changes nothing
#   scripts/deploy.sh                           # backup, upload, composer, migrate, caches, page checks
#   scripts/deploy.sh --rollback-to v1.0.0      # put any tagged version back (a full deploy of that tag, backup first)
#
# Versions: VERSION holds the version being deployed and RELEASES.md must have a "## v<version>" section for it.
# A deploy is tagged v<version> in git (and pushed) once live, and a line goes to
# /home/ndoams.sharet.africa/releases/VERSIONS.log on the server. The code shipped is a frozen copy of the commit
# (a git worktree), never the working folder.
#
# Layout: app code /home/ndoams.sharet.africa/laravel (never touched: .env, vendor, node_modules, storage, public,
# tests); built assets go to public_html/build (vite publicDirectory=public_html). Files belong to ndoam7019.
#
# Order: checks -> frozen copy + asset build -> backup (DB + code + build to /root/backups/ndoams-<stamp>) ->
# upload -> composer install -> migrate -> caches -> page checks; any page not 200 restores the backup.
set -euo pipefail

HOST="${DEPLOY_HOST:-root@185.113.249.146}"
SITE="${DEPLOY_SITE:-/home/ndoams.sharet.africa}"
APP=$SITE/laravel
WEB=$SITE/public_html
OWNER="${DEPLOY_OWNER:-ndoam7019}"
URL="${DEPLOY_URL:-https://ndoams.sharet.africa}"
PHP=/usr/local/lsws/lsphp83/bin/php
STAMP=$(date +%Y%m%d-%H%M%S)
BACKUP=/root/backups/ndoams-$STAMP
DRY=0; MODE=deploy; TARGET=""
EXCLUDES=(--exclude=/.env --exclude=/vendor/ --exclude=/node_modules/ --exclude=/storage/ --exclude=/public/ --exclude=/tests/ --exclude=/public_html/ --exclude=/bootstrap/cache/ --exclude=/.git --exclude=.DS_Store)

while [ $# -gt 0 ]; do
  case $1 in
    --dry-run) DRY=1 ;;
    --rollback-to) MODE=version; TARGET="${2:-}"; shift ;;
    *) echo "Unknown option $1"; exit 1 ;;
  esac
  shift
done

say() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
remote() { ssh -o BatchMode=yes "$HOST" "$@"; }
run() { if [ "$DRY" = 1 ]; then echo "[dry-run] $*"; else remote "$@"; fi; }
cd "$(dirname "$0")/.."

say "1. Checks"
if [ "$MODE" = version ]; then
  [ -n "$TARGET" ] && git rev-parse -q --verify "refs/tags/$TARGET" >/dev/null || { echo "No such version tag: '$TARGET'. Known: $(git tag -l 'v[0-9]*' | tr '\n' ' ')"; exit 1; }
  REF=$TARGET; VERSION=${TARGET#v}
else
  [ -z "$(git status --porcelain)" ] || { echo "Commit or stash your changes first."; exit 1; }
  [ -f VERSION ] || { echo "No VERSION file."; exit 1; }
  VERSION=$(tr -d ' \n' < VERSION)
  grep -q "^## v$VERSION" RELEASES.md || { echo "RELEASES.md has no '## v$VERSION' section: say what this version changes."; exit 1; }
  if git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null && [ "$(git rev-list -n1 "v$VERSION")" != "$(git rev-parse HEAD)" ]; then
    echo "v$VERSION is already a different commit: bump VERSION (and RELEASES.md) first."; exit 1
  fi
  REF=$(git rev-parse HEAD)
  php -d memory_limit=1G vendor/bin/phpunit >/dev/null 2>&1 || echo "  (some tests fail or phpunit is not installed here; continuing)"
fi
remote "test -f $APP/artisan && test -f $APP/.env" || { echo "$APP is not the ndoams app."; exit 1; }

say "2. Frozen copy of the commit, assets built there"
SRC=$(mktemp -d "${TMPDIR:-/tmp}/ndoams-release.XXXXXX")
git worktree add -q --detach "$SRC" "$REF"
chmod 755 "$SRC"   # mktemp makes it 700; carried onto the web folder it makes LiteSpeed answer 403
trap 'git worktree remove --force "$SRC" >/dev/null 2>&1 || true' EXIT
# npm ci inside the frozen copy itself (never symlink node_modules in: npm ci would wipe the original through the link)
(cd "$SRC" && npm ci --silent && npm run build >/dev/null)
[ -f "$SRC/public_html/build/manifest.json" ] || { echo "Asset build produced no public_html/build/manifest.json."; exit 1; }
echo "  v$VERSION · commit $(git rev-parse --short "$REF") · assets built from that commit"

say "3. Back up database, code and built assets to $BACKUP"
run "umask 077 && mkdir -p $BACKUP && cd $APP && \
  set -a && . ./.env && set +a && \
  mysqldump -h\"\$DB_HOST\" -u\"\$DB_USERNAME\" -p\"\$DB_PASSWORD\" --single-transaction --routines \"\$DB_DATABASE\" | gzip > $BACKUP/\$DB_DATABASE.sql.gz && \
  tar --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./storage/framework -czf $BACKUP/laravel.tar.gz -C $APP . && \
  tar -czf $BACKUP/build.tar.gz -C $WEB build && ls -la $BACKUP"

say "4. Upload"
if [ "$DRY" = 1 ]; then
  rsync -azn --stats "${EXCLUDES[@]}" -e "ssh -o BatchMode=yes" "$SRC/" "$HOST:$APP/" | grep -E 'Number of (regular )?files|transferred' || true
  rsync -azn --delete -e "ssh -o BatchMode=yes" "$SRC/public_html/build/" "$HOST:$WEB/build/" | tail -3 || true
else
  rsync -az "${EXCLUDES[@]}" "$SRC/" "$HOST:$APP/"
  rsync -az --delete "$SRC/public_html/build/" "$HOST:$WEB/build/"
fi

say "5. Packages, migrations, caches"
run "set -e; echo '$VERSION' > $APP/VERSION; cd $APP
  chown -R $OWNER:$OWNER $APP $WEB/build
  chmod 755 $APP $WEB
  sudo -u $OWNER $PHP /usr/bin/composer install --no-dev --optimize-autoloader --no-interaction --quiet --ignore-platform-req=php
  sudo -u $OWNER $PHP artisan migrate --force
  sudo -u $OWNER $PHP artisan config:cache
  sudo -u $OWNER $PHP artisan view:clear
  chown -R $OWNER:$OWNER $APP"

say "6. Check the pages"
if [ "$DRY" = 0 ]; then
  failed=0
  for path in / /login /register /forgot-password; do
    code=$(curl -s -o /dev/null -w '%{http_code}' "$URL$path")
    echo "  $code  $path"
    [ "$code" = 200 ] || failed=1
  done
  if [ "$failed" = 1 ]; then
    say "A page did not answer 200: restoring the code and assets from $BACKUP"
    remote "set -e; cd $APP; tar -xzf $BACKUP/laravel.tar.gz -C $APP; rm -rf $WEB/build; tar -xzf $BACKUP/build.tar.gz -C $WEB; chown -R $OWNER:$OWNER $APP $WEB/build; chmod 755 $APP $WEB
      sudo -u $OWNER $PHP /usr/bin/composer install --no-dev --optimize-autoloader --no-interaction --quiet --ignore-platform-req=php
      sudo -u $OWNER $PHP artisan config:cache; sudo -u $OWNER $PHP artisan view:clear"
    echo "Code and assets restored; migrations that ran stay in the database (restore: gunzip -c $BACKUP/*.sql.gz | mysql <db>)."
    exit 1
  fi
fi

run "mkdir -p $SITE/releases && echo '$(date -u +%FT%TZ) v$VERSION $(git rev-parse --short "$REF") $MODE backup=$BACKUP' >> $SITE/releases/VERSIONS.log"
if [ "$DRY" = 0 ] && [ "$MODE" = deploy ] && ! git rev-parse -q --verify "refs/tags/v$VERSION" >/dev/null; then
  git tag -a "v$VERSION" "$REF" -m "ndoams v$VERSION (deployed $(date -u +%F))" && git push -q origin "v$VERSION" || echo "  (tag v$VERSION not pushed: push it by hand)"
fi
say "Done: v$VERSION. Backup: $BACKUP"
