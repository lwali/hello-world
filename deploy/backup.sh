#!/usr/bin/env bash
# Nightly backup of Ghala: the whole database and the files of the members'
# chat, kept for KEEP_DAYS days. Run as root from cron (deploy/cron-ghala).
#
#   APP_DIR      where Ghala is installed          (default /var/www/ghala)
#   BACKUP_DIR   where the backups are kept        (default /var/backups/ghala)
#   DB_NAME      the database                      (default: DB_DATABASE of .env)
#   KEEP_DAYS    how long a backup is kept         (default 14)
#   OFFSITE_CMD  a command run with the two new files as arguments, to copy them
#                off the server, for example "rclone copy --include-from - ..."
#                or a script of your own. A backup that stays on the same
#                server is lost with the server: set this before going live.
#
# To bring a backup back, on an empty database owned by ghala_owner:
#   pg_restore --no-owner --role=ghala_owner -d ghala ghala-<date>.dump
#   tar -xzf chat-<date>.tar.gz -C /var/www/ghala/storage/app/private
set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/ghala}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/ghala}"
KEEP_DAYS="${KEEP_DAYS:-14}"
DB_NAME="${DB_NAME:-$(grep -E '^DB_DATABASE=' "$APP_DIR/.env" | cut -d= -f2- | tr -d '"\r')}"
STAMP="$(date +%Y-%m-%d-%H%M)"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

# the database, as the server's own postgres user: every table of every church, roles' grants included
DUMP="$BACKUP_DIR/ghala-$STAMP.dump"
sudo -u postgres pg_dump --format=custom --file=/tmp/ghala-$STAMP.dump "$DB_NAME"
mv /tmp/ghala-$STAMP.dump "$DUMP"

# the chat's photos and PDFs (they are not in the database)
FILES="$BACKUP_DIR/chat-$STAMP.tar.gz"
mkdir -p "$APP_DIR/storage/app/private/chat"
tar -czf "$FILES" -C "$APP_DIR/storage/app/private" chat

chmod 600 "$DUMP" "$FILES"

# a dump that cannot be read is not a backup
pg_restore --list "$DUMP" > /dev/null

if [ -n "${OFFSITE_CMD:-}" ]; then
  $OFFSITE_CMD "$DUMP" "$FILES"
fi

find "$BACKUP_DIR" -type f \( -name 'ghala-*.dump' -o -name 'chat-*.tar.gz' \) -mtime +"$KEEP_DAYS" -delete

# the mark the platform admin's Server check looks for
touch "$APP_DIR/storage/app/backup.last"
chown www-data: "$APP_DIR/storage/app/backup.last" 2>/dev/null || true

echo "$(date '+%F %T') backup done: $DUMP ($(du -h "$DUMP" | cut -f1)), $FILES ($(du -h "$FILES" | cut -f1))"
