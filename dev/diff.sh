#!/bin/bash
# Dev helper (runs on the Mac): list files on the DigiPi that changed since a snapshot.
#   dev/diff.sh <name>
# Covers the whole root filesystem plus /boot/firmware (not /tmp, /run, /var/log).
set -euo pipefail
DIGIPI="${DIGIPI:-pi@10.10.20.174}"
SNAPROOT="$(cd "$(dirname "$0")/../.." && pwd)/snapshots"
NAME="${1:?usage: diff.sh <name>}"
OLD="$SNAPROOT/$NAME/manifest.txt"
[[ -f "$OLD" ]] || { echo "No snapshot at $SNAPROOT/$NAME" >&2; exit 1; }
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT

ssh "$DIGIPI" 'sudo find / -xdev \( -path /tmp -o -path /var/tmp -o -path /var/log -o -path /run -o -path /proc -o -path /sys -o -path /dev \) -prune -o -type f -print0 \
  | sudo xargs -0 -P4 sha256sum' | sort -k2 > "$TMP/new"
ssh "$DIGIPI" 'sudo find /boot/firmware -type f -print0 | sudo xargs -0 sha256sum' | sort -k2 >> "$TMP/new"

# "hash  path" -> compare by path
awk '{h=$1; $1=""; sub(/^ +/,""); print $0 "\t" h}' "$OLD"      | sort > "$TMP/o"
awk '{h=$1; $1=""; sub(/^ +/,""); print $0 "\t" h}' "$TMP/new" | sort > "$TMP/n"
join -t $'\t' -a1 -a2 -e MISSING -o 0,1.2,2.2 "$TMP/o" "$TMP/n" | awk -F'\t' '
  $2=="MISSING" {print "+ " $1; next}
  $3=="MISSING" {print "- " $1; next}
  $2!=$3        {print "M " $1}'
