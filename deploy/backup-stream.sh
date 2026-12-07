#!/usr/bin/env bash
# F163: the nightly backup's server side, run over SSH by the "Nightly backup" workflow.
#   bash deploy/backup-stream.sh dump    → the whole database, gzip, on stdout (nothing written on the server)
#   bash deploy/backup-stream.sh counts  → rows per table, "table count" lines, on stdout
# Runs at the lowest CPU and disk priority so the app is not slowed. Credentials come from shared/.env
# and are never printed.
set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-/var/www/dawat}"
env_get() { grep -E "^$1=" "$APP_DIR/shared/.env" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"; }
DB_HOST="$(env_get DB_HOST)"; DB_PORT="$(env_get DB_PORT)"; DB_NAME="$(env_get DB_DATABASE)"
DB_USER="$(env_get DB_USERNAME)"; DB_PASS="$(env_get DB_PASSWORD)"
CNF="$(mktemp)"; trap 'rm -f "$CNF"' EXIT
printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "${DB_HOST:-127.0.0.1}" "${DB_PORT:-3306}" "$DB_USER" "$DB_PASS" > "$CNF"
low() { nice -n 19 ionice -c3 "$@" 2>/dev/null || nice -n 19 "$@"; }

case "${1:-}" in
    dump)
        # One consistent snapshot without locking the tables (InnoDB).
        low mysqldump --defaults-extra-file="$CNF" --single-transaction --quick --skip-triggers \
            --no-tablespaces --hex-blob --default-character-set=utf8mb4 "$DB_NAME" | low gzip -9
        ;;
    counts)
        for t in $(mysql --defaults-extra-file="$CNF" -N -e "SELECT table_name FROM information_schema.tables WHERE table_schema='$DB_NAME' AND table_type='BASE TABLE' ORDER BY table_name"); do
            printf '%s %s\n' "$t" "$(mysql --defaults-extra-file="$CNF" -N -e "SELECT COUNT(*) FROM \`$DB_NAME\`.\`$t\`")"
        done
        ;;
    *)
        echo "usage: backup-stream.sh dump|counts" >&2; exit 2 ;;
esac
