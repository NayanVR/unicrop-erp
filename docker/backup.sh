#!/bin/sh
# Nightly backup of the two things the business cannot recreate: the database
# and the uploaded documents (PAN cards, Aadhaar, order attachments).
#
# Writes to /backups, which must be a volume that lives somewhere other than
# this host. A copy sitting on the same disk as the original is not a backup —
# it dies with the machine it is on.
set -e

KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
STAMP="$(date +%Y-%m-%d_%H%M)"
OUT="/backups"

mkdir -p "$OUT"

echo "[$(date)] backing up the database..."
mysqldump \
    --host="${DB_HOST:-mysql}" \
    --port="${DB_PORT:-3306}" \
    --user="${DB_USERNAME:-unicrop}" \
    --password="${DB_PASSWORD}" \
    --single-transaction \
    --quick \
    --routines \
    --no-tablespaces \
    "${DB_DATABASE:-unicrop}" \
    | gzip -9 > "$OUT/db_${STAMP}.sql.gz"

echo "[$(date)] backing up uploaded documents..."
tar -czf "$OUT/storage_${STAMP}.tar.gz" -C /var/www/html/storage app

# A zero-length dump means the backup failed quietly; better to notice now.
for f in "$OUT/db_${STAMP}.sql.gz" "$OUT/storage_${STAMP}.tar.gz"; do
    if [ ! -s "$f" ]; then
        echo "!! $f is empty — backup FAILED" >&2
        exit 1
    fi
done

echo "[$(date)] pruning backups older than ${KEEP_DAYS} days..."
find "$OUT" -name 'db_*.sql.gz'      -mtime "+${KEEP_DAYS}" -delete
find "$OUT" -name 'storage_*.tar.gz' -mtime "+${KEEP_DAYS}" -delete

echo "[$(date)] done: $(ls -lh "$OUT/db_${STAMP}.sql.gz" | awk '{print $5}') database, $(ls -lh "$OUT/storage_${STAMP}.tar.gz" | awk '{print $5}') documents"
