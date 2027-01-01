#!/usr/bin/env bash
# Restore an encrypted MailHub backup. DESTRUCTIVE: requires RESTORE_CONFIRM=1.
# Usage: RESTORE_CONFIRM=1 BACKUP_ENCRYPTION_KEY_FILE=/path/key \
#        COMPOSE_FILE=... scripts/restore.sh <db-*.sql.enc> [attachments-*.tar.gz.enc]
#
# Set RESTORE_DATABASE=<name> to restore the database into a separate database
# (e.g. for a restore test); this mode refuses an attachments restore and does
# not stop live services.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

if [[ "${RESTORE_CONFIRM:-0}" != "1" ]]; then
    echo "error: set RESTORE_CONFIRM=1 to confirm restoring (this overwrites data)" >&2
    exit 1
fi

if [[ $# -lt 1 || $# -gt 2 ]]; then
    echo "usage: RESTORE_CONFIRM=1 BACKUP_ENCRYPTION_KEY_FILE=... COMPOSE_FILE=... $0 <db.enc> [attachments.tar.gz.enc]" >&2
    exit 1
fi

DB_FILE="$1"
ATT_FILE="${2:-}"
KEY_FILE="${BACKUP_ENCRYPTION_KEY_FILE:-}"
RESTORE_DATABASE="${RESTORE_DATABASE:-}"

if [[ -z "$KEY_FILE" || ! -r "$KEY_FILE" ]]; then
    echo "error: BACKUP_ENCRYPTION_KEY_FILE must point to a readable backup key file" >&2
    exit 1
fi

if [[ ! -r "$DB_FILE" ]]; then
    echo "error: cannot read database backup: $DB_FILE" >&2
    exit 1
fi

if [[ -n "$RESTORE_DATABASE" && -n "$ATT_FILE" ]]; then
    echo "error: attachments restore is not supported with RESTORE_DATABASE (use a full restore without RESTORE_DATABASE)" >&2
    exit 1
fi

if [[ -n "$RESTORE_DATABASE" ]]; then
    LIVE_DB="$(docker compose exec -T db sh -c 'printf %s "$POSTGRES_DB"')"
    if [[ "$RESTORE_DATABASE" == "$LIVE_DB" ]]; then
        echo "error: RESTORE_DATABASE must differ from the live database ($LIVE_DB)" >&2
        exit 1
    fi
fi

if [[ -n "$ATT_FILE" && ! -r "$ATT_FILE" ]]; then
    echo "error: cannot read attachments backup: $ATT_FILE" >&2
    exit 1
fi

# Verify the exact files being restored against checksums next to the backup.
DB_BASE="$(basename "$DB_FILE")"
case "$DB_BASE" in
    db-*.sql.enc) ;;
    *)
        echo "error: database backup must be named db-<stamp>.sql.enc" >&2
        exit 1
        ;;
esac
STAMP="${DB_BASE#db-}"
STAMP="${STAMP%.sql.enc}"
SUM_FILE="$(dirname "$DB_FILE")/checksums-$STAMP.sha256"

if [[ ! -r "$SUM_FILE" ]]; then
    echo "error: checksum file not found: $SUM_FILE" >&2
    exit 1
fi

if [[ -n "$ATT_FILE" && "$(basename "$ATT_FILE")" != "attachments-$STAMP.tar.gz.enc" ]]; then
    echo "error: attachments backup must match the database backup stamp (attachments-$STAMP.tar.gz.enc)" >&2
    exit 1
fi

verify_checksum() {
    local file="$1"
    local base expected actual
    base="$(basename "$file")"
    expected="$(awk -v name="$base" '{ n=$2; sub(/^\*/, "", n); if (n == name) { print $1; exit } }' "$SUM_FILE")"
    if [[ -z "$expected" ]]; then
        echo "error: no checksum entry for $base in $SUM_FILE" >&2
        exit 1
    fi
    actual="$(sha256sum "$file" | awk '{print $1}')"
    if [[ "$actual" != "$expected" ]]; then
        echo "error: checksum mismatch for $base" >&2
        exit 1
    fi
}

echo "Verifying checksums..."
verify_checksum "$DB_FILE"
if [[ -n "$ATT_FILE" ]]; then
    verify_checksum "$ATT_FILE"
fi

openssl_dec=(openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass "file:$KEY_FILE")
TMP_ATT=""
STOPPED_SERVICES=0
cleanup() {
    if [[ -n "$TMP_ATT" ]]; then
        rm -f "$TMP_ATT"
    fi
    if [[ "$STOPPED_SERVICES" == "1" ]]; then
        echo "Starting nginx/worker/scheduler..."
        docker compose start nginx worker scheduler || true
    fi
}
trap cleanup EXIT

# Decrypt and validate attachments before touching the database.
if [[ -n "$ATT_FILE" ]]; then
    echo "Decrypting and validating attachments..."
    TMP_ATT="$(mktemp)"
    chmod 600 "$TMP_ATT"
    "${openssl_dec[@]}" -in "$ATT_FILE" -out "$TMP_ATT"
    tar -tzf "$TMP_ATT" >/dev/null
fi

if [[ -z "$RESTORE_DATABASE" ]]; then
    echo "Stopping nginx/worker/scheduler during restore..."
    docker compose stop nginx worker scheduler || true
    STOPPED_SERVICES=1
fi

echo "Restoring database..."
"${openssl_dec[@]}" -in "$DB_FILE" \
    | docker compose exec -T -e "RESTORE_DATABASE=$RESTORE_DATABASE" db sh -c \
        'psql -U "$POSTGRES_USER" -d "${RESTORE_DATABASE:-$POSTGRES_DB}" --single-transaction -v ON_ERROR_STOP=1'

if [[ -n "$ATT_FILE" ]]; then
    echo "Restoring attachments..."
    docker compose exec -T php sh -c 'rm -rf /app/var/attachments.restore && mkdir -p /app/var/attachments.restore'
    docker compose cp "$TMP_ATT" php:/tmp/mailhub-attachments-restore.tar.gz
    docker compose exec -T php sh -c \
        'tar -C /app/var/attachments.restore --strip-components=1 -xzf /tmp/mailhub-attachments-restore.tar.gz && rm -f /tmp/mailhub-attachments-restore.tar.gz'
    docker compose exec -T php sh -c \
        'rm -rf /app/var/attachments.previous && if [ -d /app/var/attachments ]; then mv /app/var/attachments /app/var/attachments.previous; fi && mv /app/var/attachments.restore /app/var/attachments && rm -rf /app/var/attachments.previous'
fi

echo "Restore complete. Check /health and run a sync test."
