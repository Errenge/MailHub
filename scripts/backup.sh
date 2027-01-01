#!/usr/bin/env bash
# Encrypted MailHub backup: PostgreSQL dump + attachment archive.
# Runs on the host from the project/runtime directory (respects COMPOSE_FILE).
# Requires: bash, docker compose, openssl, sha256sum.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

BACKUP_DIR="${BACKUP_DIR:-$ROOT/var/backups}"
RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"
KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"

if [[ -z "$KEY_FILE" || ! -r "$KEY_FILE" ]]; then
    echo "error: BACKUP_ENCRYPTION_KEY_FILE must point to a readable backup key file" >&2
    exit 1
fi

ROOT_REAL="$(realpath -m "$ROOT")"
BACKUP_REAL="$(realpath -m "$BACKUP_DIR")"
KEY_REAL="$(realpath "$KEY_FILE")"

case "$KEY_REAL" in
    "$ROOT_REAL"/*)
        echo "error: backup key must be stored outside the project directory" >&2
        exit 1
        ;;
esac

case "$KEY_REAL" in
    "$BACKUP_REAL"/*)
        echo "error: backup key must not be stored inside the backup directory" >&2
        exit 1
        ;;
esac

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"
umask 077

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
DB_NAME="db-$STAMP.sql.enc"
ATT_NAME="attachments-$STAMP.tar.gz.enc"
DB_FILE="$BACKUP_DIR/$DB_NAME"
ATT_FILE="$BACKUP_DIR/$ATT_NAME"
SUM_FILE="$BACKUP_DIR/checksums-$STAMP.sha256"

openssl_enc=(openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass "file:$KEY_FILE")

echo "Backing up database..."
docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists' \
    | "${openssl_enc[@]}" -out "$DB_FILE"

echo "Backing up attachments..."
docker compose exec -T php sh -c 'mkdir -p /app/var/attachments && tar -C /app/var -czf - attachments' \
    | "${openssl_enc[@]}" -out "$ATT_FILE"

# Store checksums relative to the backup directory so they remain verifiable
# after copying the files to another machine.
(cd "$BACKUP_DIR" && sha256sum "$DB_NAME" "$ATT_NAME") > "$SUM_FILE"

echo "Pruning backups older than $RETENTION_DAYS days..."
find "$BACKUP_DIR" -maxdepth 1 -type f \
    \( -name 'db-*.sql.enc' -o -name 'attachments-*.tar.gz.enc' -o -name 'checksums-*.sha256' \) \
    -mtime +"$RETENTION_DAYS" -delete

echo "Backup complete:"
echo "  $DB_FILE"
echo "  $ATT_FILE"
echo "  $SUM_FILE"
