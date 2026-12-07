#!/bin/bash
# Dev helper (runs on the Mac): put the DigiPi's config roots back to a saved snapshot.
#   dev/restore.sh <name>            restore, then reboot the Pi
#   dev/restore.sh <name> --no-reboot
#
# Files under the tracked roots that are not in the snapshot are deleted; everything else
# is extracted from the snapshot. Kept as they are on the Pi (so you stay connected):
# ~/.ssh, ~/NozzleMods-src, Wi-Fi connections, SSH host keys.
set -euo pipefail
DIGIPI="${DIGIPI:-pi@10.10.20.174}"
SNAPROOT="$(cd "$(dirname "$0")/../.." && pwd)/snapshots"
NAME="${1:?usage: restore.sh <name> [--no-reboot]}"
SRC="$SNAPROOT/$NAME"
[[ -f "$SRC/files.tar.gz" ]] || { echo "No snapshot at $SRC" >&2; exit 1; }

ROOTS="home/pi etc usr/local/etc var/www/html boot/firmware var/cache/digipi"
KEEP='^(home/pi/\.ssh|home/pi/NozzleMods-src|etc/NetworkManager/system-connections|etc/ssh/ssh_host_)'
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

ssh "$DIGIPI" 'findmnt -no OPTIONS / | grep -qw ro && sudo remount >/dev/null || true'

echo "→ Finding files added since the snapshot"
# macOS tar escapes non-ASCII names (\305...), so list the archive with Python instead
python3 -I -c 'import sys,tarfile
for m in tarfile.open(sys.argv[1]): print(m.name.rstrip("/"))' "$SRC/files.tar.gz" | LC_ALL=C sort -u > "$TMP/snap"
ssh "$DIGIPI" "cd / && sudo find $ROOTS" | LC_ALL=C sort -u > "$TMP/now"
LC_ALL=C comm -13 "$TMP/snap" "$TMP/now" | grep -Ev "$KEEP" | sort -r > "$TMP/extra" || true
if [[ -s "$TMP/extra" ]]; then
  echo "  removing $(wc -l < "$TMP/extra" | tr -d ' ') path(s):"; sed 's/^/    \//' "$TMP/extra" | head -40
  ssh "$DIGIPI" 'cd / && sudo xargs -d "\n" rm -rf --' < "$TMP/extra"
fi

echo "→ Extracting snapshot"
ssh "$DIGIPI" "cd / && sudo tar --numeric-owner -xzpf - \
  --exclude=home/pi/.ssh --exclude=home/pi/NozzleMods-src \
  --exclude=etc/NetworkManager/system-connections --exclude='etc/ssh/ssh_host_*'" < "$SRC/files.tar.gz"
ssh "$DIGIPI" 'sudo systemctl daemon-reload && sync'

if [[ "${2:-}" == "--no-reboot" ]]; then
  echo "✓ Restored '$NAME'. Reboot the Pi before testing (configs in /run are rebuilt at boot)."
else
  echo "✓ Restored '$NAME'. Rebooting the Pi."
  ssh "$DIGIPI" 'sudo systemctl reboot' || true
fi
