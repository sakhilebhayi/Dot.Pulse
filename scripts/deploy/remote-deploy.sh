#!/bin/bash
# The remote half of deploy.yml's "Deploy the code" step. The workflow streams this file over ssh (bash -s) from the
# runner's checkout of the exact commit CI tested, so it is pinned like the rest of the release. It lives in a file
# because GitHub refuses to start a workflow whose run block holds expressions and exceeds 21,000 characters.
# Inputs arrive as environment variables on the ssh command line.
set -euo pipefail
cd "$DEPLOY_PATH"
PHP=php
DOCROOT="$(dirname "$DEPLOY_PATH")"
APPDIR="$(basename "$DEPLOY_PATH")"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

[ -f .env ] || { echo "::error::$DEPLOY_PATH has no .env. This pipeline updates a LIVE install; a first install needs its own bootstrap."; exit 1; }
[ -d public/build.incoming ] || { echo "::error::the staged frontend (public/build.incoming) is missing -- the upload step did not run."; exit 1; }

# ---- rollback copy, outside every web root; the newest three are kept
BACKUP="$HOME/dot-pulse-$MODE-$STAMP.tgz"
tar czf "$BACKUP" --exclude=./vendor --exclude=./node_modules --exclude=./storage/logs --exclude=./public/build --exclude=./public/build.incoming .
chmod 600 "$BACKUP"
ls -1t "$HOME"/dot-pulse-*.tgz | tail -n +4 | xargs -r rm -f
echo "== Rollback copy: $BACKUP ($(du -h "$BACKUP" | cut -f1))  [restore: stop writes, tar xzf it over $DEPLOY_PATH]"

# ---- database restore point (EA-6 O-02), taken right after `artisan down` and BEFORE the code changes or any
# migration runs, so no write lands between the copy and the migrations (the scheduler and the cron-started
# queue worker do nothing in maintenance mode). It sits next to the rollback copy above, mode 600, the newest
# three kept. A failure brings the site straight back up on the release it was serving and stops the run:
# nothing migrates without a restore point. Engine-aware, credentials from the host .env, never printed and
# never on a command line:
#   sqlite         VACUUM INTO through PHP's PDO (consistent even with a WAL; a plain cp of a live file can be
#                  torn), then PRAGMA integrity_check and a table count on the copy.
#   pgsql          pg_dump --format=custom with a mode-600 PGPASSFILE, then pg_restore --list must list tables.
#   mysql/mariadb  mysqldump --single-transaction with a mode-600 defaults file, gzip -t and the dump trailer.
# The fleet's nightly encrypted backup (InfoDot backups.yml, ~/bin/dot-backup) stays the primary backup; this
# is the release's own restore point. Restore steps: docs/deployment.md, "Rollback".
envval() { { grep -E "^$1=" .env || true; } | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
db_fail() {
  rm -f "${DBOUT:-/nonexistent}" "${DBSECRET:-/nonexistent}" "$HOME/.dot-pulse-dbcheck.out"
  umask "$OLD_UMASK"
  $PHP artisan up || true
  echo "::error::No database restore point: $1. The site was brought back up on the release it was serving; nothing was migrated or changed. Fix the cause and run again (or, only with your own fresh backup in hand, re-run with skip_db_backup=skip)."
  exit 1
}
db_restore_point() {
  if [ "$MIGRATE" != "yes" ]; then echo "== Database restore point: not needed (migrations are not run by this takeover)."; return 0; fi
  if [ "$SKIP_DB_BACKUP" = "yes" ]; then echo "::warning::skip_db_backup=skip: NO database restore point was taken by this run. Make sure you hold your own."; return 0; fi
  local DBC DBH DBP
  OLD_UMASK="$(umask)"; umask 077   # every file below (copy, dump, credentials) is created private
  DBC="$(envval DB_CONNECTION)"; [ -n "$DBC" ] || DBC=pgsql   # config/database.php's default
  [ -z "$(envval DB_URL)" ] || db_fail "DB_URL is set in .env; this step reads DB_HOST/DB_DATABASE/... only"
  DBH="$(envval DB_HOST)"; DBP="$(envval DB_PORT)"
  case "$DBC" in
    sqlite)
      local FILE
      FILE="$(envval DB_DATABASE)"; [ -n "$FILE" ] || FILE="database/database.sqlite"
      case "$FILE" in /*) ;; *) FILE="$DEPLOY_PATH/$FILE" ;; esac
      DBOUT="$HOME/dot-pulse-db-$MODE-$STAMP.sqlite"
      DB_FILE="$FILE" DB_OUT="$DBOUT" $PHP -r '
          $src = getenv("DB_FILE"); $out = getenv("DB_OUT");
          if (! is_file($src)) { fwrite(STDERR, "no database file at the DB_DATABASE path\n"); exit(1); }
          $db = new PDO("sqlite:".$src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
          $db->exec("PRAGMA busy_timeout = 30000");
          $db->exec("VACUUM INTO ".$db->quote($out));
          $copy = new PDO("sqlite:".$out, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
          $check = (string) $copy->query("PRAGMA integrity_check")->fetchColumn();
          if ($check !== "ok") { fwrite(STDERR, "integrity_check: ".$check."\n"); exit(1); }
          $n = (int) $copy->query("SELECT count(*) FROM sqlite_master WHERE type = '\''table'\''")->fetchColumn();
          if ($n < 1) { fwrite(STDERR, "the copy has no tables\n"); exit(1); }
          echo $n;
        ' > "$HOME/.dot-pulse-dbcheck.out" || db_fail "the SQLite copy failed (see above)"
      DBCHECK="$(cat "$HOME/.dot-pulse-dbcheck.out") tables, integrity_check ok"
      DBRESTORE="php artisan down; cp it over $FILE; rm -f $FILE-wal $FILE-shm; php artisan up"
      ;;
    pgsql)
      command -v pg_dump > /dev/null && command -v pg_restore > /dev/null || db_fail "pg_dump or pg_restore is not installed for this account"
      DBOUT="$HOME/dot-pulse-db-$MODE-$STAMP.dump"
      DBSECRET="$(mktemp "$HOME/.dot-pulse-pgpass.XXXXXX")"
      # .pgpass: host:port:database:user:password, \ and : escaped with a backslash, * for an unset host or port.
      pgq() { if [ -z "$1" ]; then printf '*'; else printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/:/\\:/g'; fi; }
      printf '%s:%s:%s:%s:%s\n' "$(pgq "$DBH")" "$(pgq "$DBP")" "$(pgq "$(envval DB_DATABASE)")" "$(pgq "$(envval DB_USERNAME)")" "$(pgq "$(envval DB_PASSWORD)")" > "$DBSECRET"
      chmod 600 "$DBSECRET"
      PGARGS=(--format=custom --no-owner --no-password --file="$DBOUT" --username="$(envval DB_USERNAME)")
      [ -z "$DBH" ] || PGARGS+=(--host="$DBH")
      [ -z "$DBP" ] || PGARGS+=(--port="$DBP")
      PGPASSFILE="$DBSECRET" pg_dump "${PGARGS[@]}" "$(envval DB_DATABASE)" || db_fail "pg_dump failed (see above)"
      rm -f "$DBSECRET"
      N="$(pg_restore --list "$DBOUT" 2>/dev/null | grep -v 'TABLE DATA' | grep -c ' TABLE ' || true)"
      [ "${N:-0}" -gt 0 ] || db_fail "the dump lists no tables (pg_restore --list)"
      DBCHECK="$N tables listed by pg_restore"
      DBRESTORE="php artisan down; pg_restore --clean --if-exists --no-owner -d <database> <file>; php artisan up"
      ;;
    mysql|mariadb)
      command -v mysqldump > /dev/null || db_fail "mysqldump is not installed for this account"
      DBOUT="$HOME/dot-pulse-db-$MODE-$STAMP.sql.gz"
      DBSECRET="$(mktemp "$HOME/.dot-pulse-my.XXXXXX")"
      myq() { printf '"%s"' "$(printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g')"; }
      {
        printf '[client]\nuser=%s\npassword=%s\n' "$(myq "$(envval DB_USERNAME)")" "$(myq "$(envval DB_PASSWORD)")"
        [ -z "$DBH" ] || printf 'host=%s\n' "$(myq "$DBH")"
        [ -z "$DBP" ] || printf 'port=%s\n' "$DBP"
      } > "$DBSECRET"
      chmod 600 "$DBSECRET"
      mysqldump --defaults-extra-file="$DBSECRET" --single-transaction --quick --routines --no-tablespaces "$(envval DB_DATABASE)" | gzip > "$DBOUT" \
        || db_fail "mysqldump failed (see above)"
      rm -f "$DBSECRET"
      gzip -t "$DBOUT" || db_fail "the dump is not a valid gzip file"
      gzip -dc "$DBOUT" | tail -1 | grep -q 'Dump completed' || db_fail "the dump has no 'Dump completed' trailer (it stopped early)"
      N="$(gzip -dc "$DBOUT" | grep -c '^CREATE TABLE' || true)"
      [ "${N:-0}" -gt 0 ] || db_fail "the dump has no CREATE TABLE"
      DBCHECK="$N tables, dump complete"
      DBRESTORE="php artisan down; gunzip -c <file> | mysql <database>; php artisan up"
      ;;
    *) db_fail "DB_CONNECTION=$DBC is not an engine this step knows" ;;
  esac
  [ -s "$DBOUT" ] || db_fail "the restore point is empty"
  chmod 600 "$DBOUT"
  rm -f "$HOME/.dot-pulse-dbcheck.out"
  umask "$OLD_UMASK"
  ls -1t "$HOME"/dot-pulse-db-* 2>/dev/null | tail -n +4 | xargs -r rm -f
  echo "== Database restore point ($DBC): $DBOUT ($(du -h "$DBOUT" | cut -f1), $DBCHECK)  [restore: $DBRESTORE]"
}

# A failure leaves the site exactly as it is -- DOWN if maintenance
# mode had started -- and says which, with the way back.
trap 'if [ -f storage/framework/down ]; then echo "::error::The deploy failed AFTER maintenance mode started. The site was left DOWN on purpose. Rollback copy: $BACKUP. Inspect with server-logs.yml and run again, or restore the copy and run: php artisan up"; else echo "::error::The deploy failed BEFORE maintenance mode started; the site is still serving the previous release. Rollback copy: $BACKUP."; fi' ERR

# Git hooks on the host never run during a release. The Forms host's old
# checkout carried a Git LFS post-checkout hook but no git-lfs, so its
# first adopt died on `git checkout` AFTER maintenance mode started.
export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null

# ---- application-folder guard (tolerant; runs BEFORE maintenance mode)
# 2026-10-20: platforms whose app folder (~/<host>/<key>/, next to the docroot) had no
# .htaccess served their live database, laravel.log, composer files and vendor/autoload.php
# over HTTP. Make sure this folder always carries `Require all denied`: written new when
# missing, appended (original kept as .htaccess.before-guard) when it lacks the directive,
# left alone when it has it. Same behaviour as app-folder-guard.yml in InfoDot. This block
# can never fail the release (set +e inside a subshell, `|| true` outside), so it cannot
# leave the site in maintenance mode. The file is untracked, so neither `git reset --hard`
# nor the takeover touches it. The folder is skipped if it is directly under $HOME (that
# would be the docroot itself, where a deny file would take the site down).
(
  set +e
  GFILE="$DEPLOY_PATH/.htaccess"
  # Once the subdomain's document root is <app>/public (the docroot move, InfoDot docs S-2e) the app
  # folder is not served at all, and a deny file in it would block the whole site: do not write one.
  # The host's own answer decides; a marker file is the fallback if the lookup fails.
  APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
  CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=pulse.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
  if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
    echo "== app-folder guard: skipped (the document root is $APP_REAL/public; the app folder is not served)"
  elif [ ! -f "$DEPLOY_PATH/artisan" ] || [ ! -d "$DEPLOY_PATH/public" ] || [ "$(dirname "$DEPLOY_PATH")" = "$HOME" ]; then
    echo "== app-folder guard: skipped ($DEPLOY_PATH does not look like an app folder below a docroot)"
  elif [ -f "$GFILE" ] && grep -q 'Require all denied' "$GFILE"; then
    echo "== app-folder guard: already present in $APPDIR/.htaccess"
  elif [ -f "$GFILE" ]; then
    if cp "$GFILE" "$GFILE.before-guard" && printf '\n# Dot: the application folder is never served.\nRequire all denied\n' >> "$GFILE"; then
      echo "== app-folder guard: appended to $APPDIR/.htaccess (original kept as .htaccess.before-guard)"
    else
      echo "::warning::app-folder guard: could not append to $APPDIR/.htaccess; deploy continues"
    fi
  else
    if printf '# Dot: the application folder is never served.\nRequire all denied\n' > "$GFILE"; then
      echo "== app-folder guard: written $APPDIR/.htaccess (new file)"
    else
      echo "::warning::app-folder guard: could not write $APPDIR/.htaccess; deploy continues"
    fi
  fi
) || true

# ---- code
if [ ! -d .git ]; then
  if [ "$MODE" != "adopt" ]; then
    echo "::error::$DEPLOY_PATH is not a git checkout yet. Run drift.yml, read it, then run this workflow once with confirm=adopt."; exit 1
  fi
  git init -q
  git remote add origin "$REPO_URL"
  git fetch -q origin main
  # EA-6 O-03: ship exactly the commit CI tested, and only one that is on main. Checked before maintenance
  # mode, so a refusal leaves the site serving what it serves now.
  git merge-base --is-ancestor "$DEPLOY_SHA" origin/main 2>/dev/null || { echo "::error::the tested commit ${DEPLOY_SHA:0:7} is not on origin/main. Nothing was changed."; exit 1; }
  $PHP artisan down --retry=30 || true
  db_restore_point
  git reset -q "$DEPLOY_SHA"
  echo "== Tracked files that differ on the host (replaced by main; copies are in the rollback tar):"
  git status --short | grep -v '^??' || echo "   (none)"
  git checkout -q -- .
  git checkout -q -B main "$DEPLOY_SHA"
else
  echo "== Current release: $(git rev-parse --short HEAD)"
  if [ "$MODE" = "adopt" ]; then
    # The folder is already a checkout, but of the host's own history
    # (commits that were never pushed). Keep that history on a branch
    # before main replaces the files, so nothing is lost even if the
    # rollback copy is later deleted.
    KEEP="host-before-adopt-$STAMP"
    git branch -f "$KEEP" HEAD
    echo "== Host history kept on local branch $KEEP (also inside the rollback copy)."
    echo "== Remote before: $(git remote get-url origin 2>/dev/null | sed 's#//[^@/]*@#//#' || echo none)"
    if git remote get-url origin >/dev/null 2>&1; then git remote set-url origin "$REPO_URL"; else git remote add origin "$REPO_URL"; fi
    echo "== Tracked files that differ or are deleted on the host (replaced by main; copies are in the rollback tar):"
    git status --short | grep -v '^??' | head -40 || echo "   (none)"
  fi
  git fetch -q origin main
  # EA-6 O-03: ship exactly the commit CI tested and the runner built, and only one that is on main. If main
  # moved on while the gate ran, the tested commit is still deployed (it is an ancestor); a commit that is
  # not on main is refused here, before maintenance mode, so the site keeps serving the current release.
  git merge-base --is-ancestor "$DEPLOY_SHA" origin/main 2>/dev/null || { echo "::error::the tested commit ${DEPLOY_SHA:0:7} is not on origin/main. Nothing was changed."; exit 1; }
  if [ "$(git rev-parse origin/main)" != "$DEPLOY_SHA" ]; then echo "::warning::main moved on to $(git rev-parse --short origin/main) after this run started; deploying the tested ${DEPLOY_SHA:0:7}. Run again to ship the newer commits."; fi
  $PHP artisan down --retry=30 || true
  db_restore_point
  git reset --hard "$DEPLOY_SHA"
  git checkout -q -B main "$DEPLOY_SHA"
fi
[ "$(git rev-parse HEAD)" = "$DEPLOY_SHA" ] || { echo "::error::the host is at $(git rev-parse --short HEAD), not the tested ${DEPLOY_SHA:0:7}."; exit 1; }
echo "== Code: $(git rev-parse --short HEAD)"

# ---- files on the host that main does not have
# Untracked files survive a takeover on purpose (.env, uploads, local
# state), so say what they are instead of only counting them.
UNTRACKED="$(git ls-files --others --exclude-standard | grep -vE '^(storage/|bootstrap/cache/|public/build|database/[^/]*[.]sqlite)' || true)"
if [ -n "$UNTRACKED" ]; then
  echo "== Files on the host that main does not have (kept; first 40):"
  printf '%s\n' "$UNTRACKED" | head -40 | sed 's/^/   /'
fi
# A host-only MIGRATION is the exception: `migrate` would run it next to
# main's own files. On the real Dot.Projects host a leftover
# 2026_06_27_000001_create_projects_table sorts before main's
# create_projects migration, which is not guarded by hasTable, so a
# normal deploy would fail AFTER maintenance mode started (reproduced on a
# fake host). Move such files aside, never delete them; they are also
# in the rollback copy.
ORPHANS="$(git ls-files --others --exclude-standard -- database/migrations || true)"
if [ -n "$ORPHANS" ]; then
  QUARANTINE="$HOME/dot-pulse-quarantine-$STAMP"
  mkdir -p "$QUARANTINE"
  printf '%s\n' "$ORPHANS" | while IFS= read -r f; do mv "$f" "$QUARANTINE/"; done
  echo "== Moved host-only migration file(s) aside (not in main; they would run beside main's own):"
  printf '%s\n' "$ORPHANS" | sed 's/^/   /'
  echo "   now in $QUARANTINE"
fi

composer install --no-interaction --optimize-autoloader --no-dev

# ---- production invariants
# APP_DEBUG=true makes any error, even a harmless 405, answer every
# visitor with a ~840 KB debug page (ecosystem audit D9). Forced off
# BEFORE the config cache is built so a hand-edited .env cannot put
# it back.
if grep -q '^APP_DEBUG=' .env; then
  sed -i 's/^APP_DEBUG=.*/APP_DEBUG=false/' .env
else
  printf '\nAPP_DEBUG=false\n' >> .env
fi
echo "== APP_DEBUG forced to false: $(grep '^APP_DEBUG=' .env | tail -1)"
# APP_ENV=local on a live site mislabels errors and lets any package that
# branches on the environment behave as in development. Dot.Pulse's own code
# never branches on it (checked on main and on every open PR tip: no
# environment() or isLocal() anywhere in app/, config/, routes/,
# resources/), so forcing it is safe here, as APP_DEBUG is above.
if grep -q '^APP_ENV=' .env; then
  sed -i 's/^APP_ENV=.*/APP_ENV=production/' .env
else
  printf '\nAPP_ENV=production\n' >> .env
fi
echo "== APP_ENV forced to production: $(grep '^APP_ENV=' .env | tail -1)"
if grep -qE '^APP_URL=http://' .env; then echo "::warning::APP_URL is http://, not https://; set it to the https address."; fi
# No Reverb server runs on this host (see the header). With
# BROADCAST_CONNECTION=reverb every PostPublished/CommentPosted event is a
# queued broadcast job that tries to reach it and lands in failed_jobs.
if grep -qE '^BROADCAST_CONNECTION=reverb' .env; then echo "::warning::BROADCAST_CONNECTION=reverb but no Reverb server runs on this host; set BROADCAST_CONNECTION=log (live updates are off either way) so broadcast jobs do not fail."; fi
# ---- frontend: swap the staged build in, keep the docroot copy in step
# public/build is gitignored, so git never refreshes it. The docroot
# may serve its own build/ (a symlink, or on this host sometimes a
# separate copy: Dot.Doc 404'd assets for days that way), and the
# browser reads THAT one while @vite reads this app's manifest.
rm -rf public/build.old
[ -d public/build ] && mv public/build public/build.old
mv public/build.incoming public/build
rm -rf public/build.old
LINK="$DOCROOT/build"
if [ -L "$LINK" ]; then
  echo "== docroot build/ is a symlink; nothing to copy"
elif [ -d "$LINK" ]; then
  rsync -a --delete public/build/ "$LINK/"
  echo "== docroot build/ is a real directory; mirrored from public/build"
else
  ln -s "$APPDIR/public/build" "$LINK"
  echo "== docroot build/ did not exist; linked to $APPDIR/public/build"
fi

# ---- static files: public/fonts, public/images and the favicons must answer at /fonts, /images, /favicon.svg
# R-41 (The Floor) self-hosts JetBrains Mono in public/fonts; R-52 serves Roboto from public/dot-ui/fonts/roboto. They are tracked files, so git refreshes
# public/, but a docroot that is NOT <app>/public (still ~/<host>/, the layout Dot.Press and Dot.Doc 404'd on) never
# sees them. Same rule as build/ above: a symlink is left alone, a real directory is rsynced, a missing one is linked.
# Skipped once the docroot has moved to <app>/public (the host's own answer, or the marker file), where public/ IS
# the docroot. Tolerant: the smoke check below is what turns a miss into a red run, not this block.
(
  set +e
  APP_REAL="$(cd "$DEPLOY_PATH" 2>/dev/null && pwd -P)" || APP_REAL=""
  CURRENT_DOCROOT="$(uapi --output=json DomainInfo single_domain_data domain=pulse.infodot.co.za 2>/dev/null | sed -n 's/.*"documentroot" *: *"\([^"]*\)".*/\1/p' | head -1)"
  if [ -n "$APP_REAL" ] && { [ "$CURRENT_DOCROOT" = "$APP_REAL/public" ] || [ -f "$DEPLOY_PATH/.docroot-is-public" ]; }; then
    echo "== static files: skipped (the document root is $APP_REAL/public)"
  elif [ "$DOCROOT" = "$HOME" ]; then
    echo "== static files: skipped ($APPDIR is directly in the home folder, no docroot above it)"
  else
    for NAME in fonts images dot-ui; do
      [ -d "public/$NAME" ] || continue
      DEST="$DOCROOT/$NAME"
      if [ -L "$DEST" ]; then
        echo "== docroot $NAME/ is a symlink; nothing to copy"
      elif [ -d "$DEST" ]; then
        rsync -a --delete "public/$NAME/" "$DEST/" && echo "== docroot $NAME/ is a real directory; mirrored from public/$NAME"
      elif [ ! -e "$DEST" ]; then
        ln -s "$APPDIR/public/$NAME" "$DEST" && echo "== docroot $NAME/ did not exist; linked to $APPDIR/public/$NAME"
      else
        echo "::warning::$DEST exists and is not a directory; $NAME/ was not mirrored"
      fi
    done
    for FILE in favicon.svg favicon.ico; do
      [ -f "public/$FILE" ] && cp -p "public/$FILE" "$DOCROOT/$FILE" && echo "== docroot $FILE refreshed"
    done
    # EA-6 O-11: the disclosure contact. Only this one file is copied: the docroot's .well-known/ also holds the
    # AutoSSL challenge files, so it is never replaced, linked or rsynced with --delete.
    if [ -f public/.well-known/security.txt ] && mkdir -p "$DOCROOT/.well-known" && cp -p public/.well-known/security.txt "$DOCROOT/.well-known/security.txt"; then
      echo "== docroot .well-known/security.txt refreshed"
    fi
  fi
) || true

# ---- PHP settings files: carry .user.ini / php.ini into public/ (tolerant, never fails the deploy)
# The owner is moving each subdomain's document root from ~/<host>/ to ~/<host>/<app>/public. The old docroot may hold
# cPanel/MultiPHP per-directory PHP settings (.user.ini and/or php.ini: upload sizes, memory limits). PHP reads
# .user.ini from the directory of the executed script, so after the move they would silently stop applying unless the
# files exist in public/. For each of the two names: a regular file in the docroot and nothing at public/<name> ->
# copy it with cp -p (never overwrite); already in public/ -> left alone; absent in the docroot -> silent. The docroot
# copy is never touched (the live site still uses it until the move) and contents are never printed. The copy is
# untracked, so `git reset --hard` leaves it alone, and this script runs no `git clean`. Skipped when the app folder
# sits directly in the home folder (no docroot above it), like the app-folder guard.
copy_php_ini() (
  set +e
  if [ "$DOCROOT" = "$HOME" ]; then echo "== php ini: skipped ($APPDIR is directly in the home folder, no docroot above it)"; exit 0; fi
  if [ ! -d "$DEPLOY_PATH/public" ]; then echo "== php ini: skipped (no public/ in $APPDIR)"; exit 0; fi
  for INI in .user.ini php.ini; do
    SRC="$DOCROOT/$INI"
    DST="$DEPLOY_PATH/public/$INI"
    if [ -e "$DST" ] || [ -L "$DST" ]; then
      if [ -f "$SRC" ] && [ ! -L "$SRC" ]; then echo "== php ini: $INI already in public/ (left alone)"; fi
      continue
    fi
    if [ -f "$SRC" ] && [ ! -L "$SRC" ]; then
      if cp -p "$SRC" "$DST" 2>/dev/null; then
        echo "== php ini: copied $INI to public/"
      else
        rm -f "$DST" 2>/dev/null
        echo "::warning::php ini: could not copy $INI to public/ (deploy continues)"
      fi
    fi
  done
  exit 0
)
copy_php_ini || true

# ---- database
echo "== Pending migrations:"
$PHP artisan migrate:status --pending 2>&1 | tail -25 || true
if [ "$MIGRATE" = "yes" ]; then
  $PHP artisan migrate --force
  # The gazetteer (countries, provinces, cities) is data the product needs to match people by place. The
  # command is idempotent, so it runs on every release; a failure here must not take the release down.
  $PHP artisan pulse:places:seed || echo "::warning::pulse:places:seed failed; places can be loaded later with the same command."
else
  echo "== Migrations NOT run (takeover). Read the list above; the next confirm=deploy runs them, or re-run with migrate=migrate."
fi

# Targeted clears, NOT optimize:clear: that also empties the cache
# store, which here is the database. If the host database lacks the
# cache table the deploy would crash with the site in maintenance
# mode (found by running this script against a fake host), and a
# release has no business flushing sessions' companions anyway.
$PHP artisan config:clear
$PHP artisan route:clear
$PHP artisan view:clear
$PHP artisan event:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache

$PHP artisan up
trap - ERR
echo "== Deployed: $(git rev-parse --short HEAD)"
