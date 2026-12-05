#!/usr/bin/env bash
# Full copy of the live database and the live code, kept on the server (run by the "Backup live" workflow).
#   APP_DIR=/var/www/dawat LABEL=before-staging bash deploy/backup-live.sh
# Writes <app_dir>/shared/backups/:
#   dawat-<stamp>-<label>.sql.gz   the whole database (mysqldump, one consistent snapshot)
#   code-<stamp>-<label>/          the live release folder as it is now (vendor and built assets included)
#   dawat-<stamp>-<label>.counts   rows per table at the time of the copy
# Then checks the copy: restores it into a throw-away database and compares every table's row count.
# Prints no data, only names, sizes and counts. Database credentials come from shared/.env and are never echoed.
set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-/var/www/dawat}"
LABEL="$(printf '%s' "${LABEL:-manual}" | tr -cd 'a-z0-9-' | cut -c1-30)"
STAMP="$(TZ=Asia/Dhaka date +%Y-%m-%d-%H%M)"
DIR="$APP_DIR/shared/backups"
NAME="dawat-$STAMP-${LABEL:-manual}"
mkdir -p "$DIR"; chmod 700 "$DIR"

env_get() { grep -E "^$1=" "$APP_DIR/shared/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
DB_HOST="$(env_get DB_HOST)"; DB_PORT="$(env_get DB_PORT)"; DB_NAME="$(env_get DB_DATABASE)"
DB_USER="$(env_get DB_USERNAME)"; DB_PASS="$(env_get DB_PASSWORD)"
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" "$DB_USER" "$DB_PASS" > "$CNF"
mysql_() { mysql --defaults-extra-file="$CNF" "$@"; }

counts() { # rows per table, exact, in a fixed order
    local db="$1"
    for t in $(mysql_ -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$db' AND table_type='BASE TABLE' ORDER BY table_name"); do
        printf '%s %s\n' "$t" "$(mysql_ -N -e "SELECT COUNT(*) FROM \`$db\`.\`$t\`")"
    done
}

echo "== database: copying"
counts "$DB_NAME" > "$DIR/$NAME.counts"
mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --skip-triggers \
    --no-tablespaces --hex-blob --default-character-set=utf8mb4 "$DB_NAME" | gzip -9 > "$DIR/$NAME.sql.gz"
gzip -t "$DIR/$NAME.sql.gz"
zcat "$DIR/$NAME.sql.gz" | tail -1 | grep -q 'Dump completed' || { echo "copy is not complete"; exit 1; }
echo "file: $DIR/$NAME.sql.gz ($(du -h "$DIR/$NAME.sql.gz" | cut -f1)), tables: $(wc -l < "$DIR/$NAME.counts")"

echo "== database: checking the copy"
CHECK="dawat_backup_check_$$"
if mysql_ -e "CREATE DATABASE \`$CHECK\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" 2>/dev/null; then
    zcat "$DIR/$NAME.sql.gz" | mysql_ "$CHECK"
    counts "$CHECK" > "$DIR/$NAME.check"
    mysql_ -e "DROP DATABASE \`$CHECK\`"
    if diff -q "$DIR/$NAME.counts" "$DIR/$NAME.check" >/dev/null; then
        echo "restored into a test database: every table's row count matches the live one"
    else
        echo "row counts that differ (live → copy) — rows written during the copy show up here:"
        diff "$DIR/$NAME.counts" "$DIR/$NAME.check" | head -20 || true
    fi
    rm -f "$DIR/$NAME.check"
else
    echo "the database user may not create a test database; checked the file is whole instead"
    echo "tables in the copy: $(zcat "$DIR/$NAME.sql.gz" | grep -c '^CREATE TABLE')"
fi
echo "rows per table at the copy:"
cat "$DIR/$NAME.counts"

echo "== code: copying the live release"
LIVE="$(readlink -f "$APP_DIR/current")"
mkdir -p "$DIR/code-$STAMP-${LABEL:-manual}"
# the release minus its links to shared storage and .env (those stay as they are)
tar -C "$LIVE" --exclude=./storage --exclude=./.env -cf - . | tar -C "$DIR/code-$STAMP-${LABEL:-manual}" -xf -
echo "live release: $(basename "$LIVE") → $DIR/code-$STAMP-${LABEL:-manual} ($(du -sh "$DIR/code-$STAMP-${LABEL:-manual}" | cut -f1))"
[ -f "$LIVE/REVISION" ] && echo "commit: $(cat "$LIVE/REVISION")"

echo "== backups kept on the server"
ls -lh "$DIR" | tail -n +2
df -h "$DIR" | tail -1
