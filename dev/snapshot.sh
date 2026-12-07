#!/bin/bash
# Dev helper (runs on the Mac): save the DigiPi's config state to ../snapshots/<name>/
#   dev/snapshot.sh <name>
#
# Saves:
#   files.tar.gz  - every file under the tracked roots below (restorable with dev/restore.sh)
#   manifest.txt  - sha256 of every file on the root filesystem (for dev/diff.sh)
#
# Snapshots hold Wi-Fi passwords etc.: they live outside the project folder and must
# never be committed.
set -euo pipefail
DIGIPI="${DIGIPI:-pi@10.10.20.174}"
SNAPROOT="$(cd "$(dirname "$0")/../.." && pwd)/snapshots"
NAME="${1:?usage: snapshot.sh <name>}"
DEST="$SNAPROOT/$NAME"
[[ -e "$DEST" ]] && { echo "Snapshot '$NAME' already exists: $DEST" >&2; exit 1; }
mkdir -p "$DEST"

# Paths are relative to / and must match dev/restore.sh
ROOTS="home/pi etc usr/local/etc var/www/html boot/firmware var/cache/digipi"

echo "→ Archiving config roots"
ssh "$DIGIPI" "cd / && sudo tar --numeric-owner --exclude=home/pi/NozzleMods-src -czpf - $ROOTS" > "$DEST/files.tar.gz"

echo "→ Hashing the root filesystem"
ssh "$DIGIPI" 'sudo find / -xdev \( -path /tmp -o -path /var/tmp -o -path /var/log -o -path /run -o -path /proc -o -path /sys -o -path /dev \) -prune -o -type f -print0 \
  | sudo xargs -0 -P4 sha256sum' | sort -k2 > "$DEST/manifest.txt"
ssh "$DIGIPI" 'sudo find /boot/firmware -type f -print0 | sudo xargs -0 sha256sum' | sort -k2 >> "$DEST/manifest.txt"

{ date; ssh "$DIGIPI" 'hostname; cat /proc/device-tree/model; echo; ls /var/cache/digipi/'; } > "$DEST/info.txt"
echo "✓ Saved $DEST ($(du -sh "$DEST" | cut -f1))"
