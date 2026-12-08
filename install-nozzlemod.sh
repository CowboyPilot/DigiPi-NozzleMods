#!/bin/bash
################################################################################
# NozzleMods Installer for DigiPi (KM6LYW)
#
# Adds extra features on top of a stock DigiPi install.
#
# Usage (on the DigiPi, as user pi):
#   curl -fsSL https://raw.githubusercontent.com/CowboyPilot/DigiPi-NozzleMods/main/install-nozzlemod.sh | bash
#   curl -fsSL https://raw.githubusercontent.com/CowboyPilot/DigiPi-NozzleMods/main/install-nozzlemod.sh | bash -s -- --uninstall
# or from a copy of the repo:
#   ./install-nozzlemod.sh            install / update
#   ./install-nozzlemod.sh --uninstall restore every file this script replaced
# Both end with a summary and restart DigiPi when a key is pressed: that returns the filesystem to
# read-only and loads everything fresh (and it closes the web Shell page, which runs inside lighttpd).
#
# DigiPi notes:
#   - The root filesystem is read-only by default. We run `sudo remount` to
#     make it writable; a reboot returns it to read-only.
#   - Every system file we overwrite is backed up first to $BACKUP_DIR, so
#     --uninstall can put the stock file back.
################################################################################

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]:-.}")" && pwd)"
REPO_TARBALL="https://github.com/CowboyPilot/DigiPi-NozzleMods/archive/refs/heads/${NOZZLE_BRANCH:-main}.tar.gz"
NOZZLE_DIR="/home/pi/NozzleMods"
BACKUP_DIR="${NOZZLE_DIR}/backup"
MANIFEST="${BACKUP_DIR}/manifest.txt"   # one installed path per line
WP_CONF="/etc/wireplumber/wireplumber.conf.d/nozzlemods-softmixer.conf"   # system-wide: read even before rc.local builds ~/.config
ALSA_DROPIN="/etc/systemd/system/alsa-restore.service.d/nozzlemods.conf"
PAT_DROPIN="/etc/systemd/system/pat.service.d/nozzlemods-mail.conf"
DATA2G_DROPIN="/etc/systemd/system/data2g.service.d/nozzlemods-audio.conf"
XARA_MODES="xarahf xarafm"   # each gets /etc/systemd/system/<mode>.service.d/nozzlemods-retry.conf
DIREWOLF_MODES="tnc tnc300b digipeater tracker node winlinkrms"   # each gets .../<mode>.service.d/nozzlemods-rigctld.conf

# Xara (VARA-compatible modem). DigiPi already has the xarafm / xarahf modes and shows their
# switches once /usr/local/bin/xara exists. Pinned: bump version and checksum together.
XARA_VERSION="1.3.0"
XARA_PKG="xara-${XARA_VERSION}-armv7-unknown-linux-gnueabihf"
XARA_URL="https://github.com/CowboyPilot/xara/releases/download/v${XARA_VERSION}/${XARA_PKG}.tar.xz"
XARA_SHA256="61c154be792be3347401d5032490bd20fd7f2a29e98be975b4a53959ae77e06c"
XARA_BINS="xara xara-keygen xara-monitor"

# AnyTone AT-D578 rigctld: a self-contained (static) build of CowboyPilot/Hamlib with the rewritten
# AT-D578 backend (Hamlib/Hamlib#2088, not in DigiPi's 4.7.2). Installed next to the stock rigctld,
# which stays; a radio profile's "AT-D578 rigctld" tweak points rigctld.service at it.
# Pinned: bump commit and checksum together.
ATD578_COMMIT="e861f6612"
ATD578_URL="https://github.com/CowboyPilot/DigiPi-NozzleMods/releases/download/rigctld-atd578-${ATD578_COMMIT:0:7}/rigctld-atd578-armhf-trixie-${ATD578_COMMIT}.tar.xz"
ATD578_SHA256="a0cf5a38dba6c7c01dad638e2fd4033c3df8441ac451639570fb598c3ba10aa0"

RED='\033[1;31m'; GREEN='\033[1;32m'; YELLOW='\033[1;33m'; BLUE='\033[1;34m'; NC='\033[0m'

print_header()  { echo; echo -e "${GREEN}== $1 ==${NC}"; echo; }
print_success() { echo -e "${GREEN}✓ $1${NC}"; }
print_error()   { echo -e "${RED}✗ $1${NC}"; }
print_warning() { echo -e "${YELLOW}! $1${NC}"; }
print_info()    { echo -e "${BLUE}→ $1${NC}"; }

# Summary shown at the end, just before the restart
STATUS=()
status_ok()   { STATUS+=("${GREEN}✓ $1${NC}"); }
status_warn() { STATUS+=("${YELLOW}! $1${NC}"); }

################################################################################
# Checks
################################################################################

require_digipi() {
  if [[ "$(id -un)" != "pi" ]]; then
    print_error "Run this as user pi (not root)."; exit 1
  fi
  if [[ ! -f /home/pi/localize.env || ! -d /var/www/html ]]; then
    print_error "This does not look like a DigiPi install."; exit 1
  fi
}

make_writable() {
  if findmnt -no OPTIONS / | grep -qw ro; then
    print_info "Making the filesystem writable (sudo remount)"
    sudo remount >/dev/null
  fi
}

################################################################################
# Install helpers: back up a stock file once, then put ours in place
################################################################################

# install_file <source in repo> <destination> [mode]
install_file() {
  local src="$1" dst="$2" mode="${3:-644}"
  local backup="${BACKUP_DIR}${dst}"
  if [[ -e "$dst" && ! -e "$backup" ]] && ! grep -qxF "$dst" "$MANIFEST" 2>/dev/null; then
    mkdir -p "$(dirname "$backup")"
    sudo cp -a "$dst" "$backup"
  fi
  sudo install -D -m "$mode" "$src" "$dst"
  grep -qxF "$dst" "$MANIFEST" 2>/dev/null || echo "$dst" >> "$MANIFEST"
}

# backup_once <destination>: keep the stock copy of a DigiPi file we're about to change
backup_once() {
  local dst="$1" backup="${BACKUP_DIR}$1"
  if [[ -e "$dst" && ! -e "$backup" ]] && ! grep -qxF "$dst" "$MANIFEST" 2>/dev/null; then
    mkdir -p "$(dirname "$backup")"
    sudo cp -a "$dst" "$backup"
  fi
  grep -qxF "$dst" "$MANIFEST" 2>/dev/null || echo "$dst" >> "$MANIFEST"
}

# insert_before <file> <anchor regex> <line> : add one line above the first anchor match,
# once (the line itself is the marker). Fails if the anchor isn't there.
insert_before() {
  local f="$1" anchor="$2" line="$3"
  sudo grep -qxF "$line" "$f" && return 0
  sudo grep -qE "$anchor" "$f" || { print_error "Can't find where to hook into $f"; return 1; }
  backup_once "$f"
  local tmp; tmp="$(mktemp)"
  # pass via ENVIRON: awk -v would eat the backslashes in the regex
  A="$anchor" L="$line" awk '!done && $0 ~ ENVIRON["A"] {print ENVIRON["L"]; done=1} {print}' "$f" > "$tmp"
  sudo cp "$tmp" "$f"; rm -f "$tmp"
}

digipi_version() {
  grep -o -- '-s "v[^"]*"' /etc/rc.local 2>/dev/null | head -1 | sed 's/-s "\(.*\)"/\1/'
}

uninstall() {
  print_header "Removing NozzleMods"
  make_writable
  [[ -f "$MANIFEST" ]] || { print_warning "Nothing installed."; exit 0; }
  # radio tweaks and rigctld options live in DigiPi's own files, outside the manifest
  if [[ -x "${NOZZLE_DIR}/bin/nozzle-radio" ]]; then
    sudo "${NOZZLE_DIR}/bin/nozzle-radio" cleanup >/dev/null && print_success "Removed radio tweaks and rigctld options"
  fi
  # App Persistence: the cleanup above turned the mailbox watchers off; this saves once more and stops
  sudo systemctl disable --now nozzle-pat-mail-shutdown.service >/dev/null 2>&1 || true
  local nrest=0 nrem=0
  while read -r dst; do
    if [[ -e "${BACKUP_DIR}${dst}" ]]; then
      sudo cp -a "${BACKUP_DIR}${dst}" "$dst"; print_success "Restored $dst"; nrest=$((nrest + 1))
    else
      sudo rm -f "$dst"; print_success "Removed $dst"; nrem=$((nrem + 1))
    fi
  done < "$MANIFEST"
  status_ok "Put back $nrest DigiPi files and removed $nrem NozzleMods files (Xara, AT-D578 rigctld, pages, settings)"
  # folders we made for the WirePlumber setting and the alsa-restore drop-in (only if empty)
  sudo rmdir "$(dirname "$WP_CONF")" "$(dirname "$ALSA_DROPIN")" "$(dirname "$PAT_DROPIN")" "$(dirname "$DATA2G_DROPIN")" /etc/wireplumber 2>/dev/null || true
  local m; for m in $XARA_MODES $DIREWOLF_MODES; do sudo rmdir "/etc/systemd/system/${m}.service.d" 2>/dev/null || true; done
  sudo systemctl daemon-reload
  rm -rf "$BACKUP_DIR"
  print_success "NozzleMods removed."
  if [[ -d "${NOZZLE_DIR}/radio/profiles" ]]; then
    status_ok "Your profiles are kept in ${NOZZLE_DIR}/radio (used again if you reinstall)"
    status_warn "They hold your passwords: to remove them too, run: sudo remount; rm -rf ${NOZZLE_DIR}"
  fi
}

################################################################################
# Features (one function per feature, called from main)
################################################################################

install_radio_profiles() {
  print_header "Radio profiles"
  local radio_dir="${NOZZLE_DIR}/radio" templates=""

  # nozzle-radio needs a stock copy of every file localize.sh edits.
  if [[ -d "${radio_dir}/templates" ]]; then
    print_info "Keeping existing stock templates"
  elif [[ -d "${SCRIPT_DIR}/radio/templates/$(digipi_version)" && -n "$(digipi_version)" ]]; then
    # A version we ship stock files for: use them even if not initialized, so radio fixes
    # someone already made by hand (alsa.conf, ardop.sh...) don't become the "stock" copy
    templates="${SCRIPT_DIR}/radio/templates/$(digipi_version)"
    print_success "Using stock config files for DigiPi $(digipi_version)"
  elif [[ ! -f /var/cache/digipi/localized.txt ]]; then
    # Not initialized yet: the live files are stock, copy them
    templates="$(mktemp -d)"
    local rel
    while IFS= read -r rel; do
      [[ -z "$rel" || "$rel" == \#* ]] && continue
      [[ -e "/$rel" ]] || { print_warning "Stock file missing: /$rel"; continue; }
      mkdir -p "${templates}/$(dirname "$rel")"
      sudo cp -a "/$rel" "${templates}/$rel"
    done < "${SCRIPT_DIR}/radio/template-files.txt"
    print_success "Copied stock config files from this DigiPi"
  else
    # Already initialized: use the stock files shipped for this DigiPi version
    local ver; ver="$(digipi_version)"
    templates="${SCRIPT_DIR}/radio/templates/${ver}"
    if [[ -z "$ver" || ! -d "$templates" ]]; then
      print_error "This DigiPi was already initialized and I have no stock files for version '${ver:-unknown}'."
      print_error "Radio profiles need either a fresh (not yet initialized) DigiPi or a supported version."
      return 1
    fi
    print_success "Using stock config files for DigiPi ${ver}"
  fi

  # Older installs: add template files that were added to the list since
  if [[ -d "${radio_dir}/templates" ]]; then
    local ver; ver="$(digipi_version)"
    local rel src
    while IFS= read -r rel; do
      [[ -z "$rel" || "$rel" == \#* || -e "${radio_dir}/templates/$rel" ]] && continue
      src="${SCRIPT_DIR}/radio/templates/${ver}/$rel"
      [[ -e "$src" ]] || src="/$rel"     # not bundled: assume the live file is still stock
      [[ -e "$src" ]] || { print_warning "Stock file missing: /$rel"; continue; }
      sudo mkdir -p "${radio_dir}/templates/$(dirname "$rel")"
      sudo cp -a "$src" "${radio_dir}/templates/$rel"
      print_success "Added stock template /$rel"
    done < "${SCRIPT_DIR}/radio/template-files.txt"
    sudo chown -R pi:pi "${radio_dir}/templates"
  fi

  install_file "${SCRIPT_DIR}/bin/nozzle-radio" "${NOZZLE_DIR}/bin/nozzle-radio" 755
  install_file "${SCRIPT_DIR}/web/nozzle-radio.php" /var/www/html/nozzle-radio.php
  install_file "${SCRIPT_DIR}/web/nozzle-radio-common.php" /var/www/html/nozzle-radio-common.php
  install_file "${SCRIPT_DIR}/web/nozzle-backup.php" /var/www/html/nozzle-backup.php
  install_file "${SCRIPT_DIR}/radio/rig-presets.json" "${NOZZLE_DIR}/radio/rig-presets.json"
  install_file "${SCRIPT_DIR}/web/nozzle-radio-row.php" /var/www/html/nozzle-radio-row.php
  install_file "${SCRIPT_DIR}/web/nozzle-mods.js" /var/www/html/nozzle-mods.js
  install_file "${SCRIPT_DIR}/web/nozzle-rigctld.php" /var/www/html/nozzle-rigctld.php
  install_file "${SCRIPT_DIR}/web/nozzle-at578.php" /var/www/html/nozzle-at578.php
  # lighttpd: request/reply bodies over 64 KB (profile backups) go to temp files: put them on the RAM disk
  install_file "${SCRIPT_DIR}/system/lighttpd-nozzlemods.conf" /etc/lighttpd/conf-enabled/99-nozzlemods.conf
  # Not restarted here: the Shell link on the DigiPi page runs inside lighttpd, so restarting it would
  # kill this installer. It takes effect at the restart at the end.
  if ! sudo /usr/sbin/lighttpd -tt -f /etc/lighttpd/lighttpd.conf >/dev/null 2>&1; then
    sudo rm -f /etc/lighttpd/conf-enabled/99-nozzlemods.conf
    print_warning "lighttpd didn't accept the upload setting: backups over 64 KB may fail to download or restore"
    status_warn "Web server setting for large backups not accepted: backups over 64 KB may fail"
  fi

  # Mixer levels belong to the radio profile: WirePlumber (JS8Call) must not reset the card's
  # mixer, and alsa-restore must not store the live levels at shutdown
  install_file "${SCRIPT_DIR}/system/alsa-restore-nostore.conf" "$ALSA_DROPIN"
  install_file "${SCRIPT_DIR}/system/wireplumber-softmixer.conf" "$WP_CONF"

  # App Persistence (user profile option): units that save Pat mail to the SD card. They do
  # nothing until a user turns it on; nozzle-radio enables the mailbox watcher per callsign.
  local u
  for u in nozzle-pat-mail@.path nozzle-pat-mail-sync.service nozzle-pat-mail-shutdown.service; do
    install_file "${SCRIPT_DIR}/system/$u" "/etc/systemd/system/$u"
  done
  install_file "${SCRIPT_DIR}/system/pat-mail-save.conf" "$PAT_DROPIN"
  # Data2G picks the radio's sound card as its input when it starts, if a profile switch couldn't
  install_file "${SCRIPT_DIR}/system/data2g-audio.conf" "$DATA2G_DROPIN"
  sudo systemctl daemon-reload
  sudo systemctl enable --now nozzle-pat-mail-shutdown.service >/dev/null 2>&1 \
    || print_warning "Couldn't enable the Pat mail shutdown save"

  local first_time=0; [[ -f "${radio_dir}/active" ]] || first_time=1
  sudo "${NOZZLE_DIR}/bin/nozzle-radio" init "${templates:-${radio_dir}/templates}" >/dev/null
  [[ -n "$templates" && "$templates" == /tmp/* ]] && sudo rm -rf "$templates"
  print_success "Profiles ready in ${radio_dir}"
  if [[ -f /var/cache/digipi/localized.txt ]]; then
    status_ok "User and radio profiles: \"Change profiles\" and \"Backup / restore\" on the main screen"
  else
    status_ok "User and radio profiles ready. DigiPi isn't set up yet: after the restart, use Initialize, or Restore from Backup to bring back profiles saved with NozzleMods"
  fi
  if [[ $first_time -eq 1 && -f /var/cache/digipi/localized.txt ]]; then
    print_info "Your current DigiPi settings were imported as a user and a radio profile."
    print_info "Radio tweaks and app defaults take effect the next time you save or switch a profile."
  fi

  # "Radio: <name>" row on the main screen, just above the Initialize link block
  insert_before /var/www/html/index.php 'if \(!file_exists\("/var/cache/digipi/localized.txt"\)\)' \
    "  @include 'nozzle-radio-row.php';  // NozzleMods"
  print_success "Added the Radio link to the main screen"
  status_ok "Main screen: profile box, rigctld status, mode links"

  # Save Configuration also stores the radio's app settings and mixer levels
  insert_before /home/pi/saveconfigs.sh '^echo "Reboot to make filesystem' \
    '[ -x /home/pi/NozzleMods/bin/nozzle-radio ] && sudo /home/pi/NozzleMods/bin/nozzle-radio capture  # NozzleMods'
  print_success "Hooked Save Configuration"
  status_ok "Save Configuration also saves the radio's app settings"
}

################################################################################
# Main
################################################################################

# Piped from curl: the rest of the repo isn't here. Fetch it into /tmp (RAM on DigiPi, so
# nothing is written to the read-only SD card), run the installer from there, clean up.
bootstrap() {
  [[ -f "${SCRIPT_DIR}/bin/nozzle-radio" ]] && return 0
  if [[ -n "${NOZZLE_BOOTSTRAPPED:-}" ]]; then print_error "The downloaded copy is incomplete."; exit 1; fi
  local tmp rc=0
  tmp="$(mktemp -d /tmp/nozzlemods.XXXXXX)"
  print_info "Downloading NozzleMods (${NOZZLE_BRANCH:-main})..."
  if ! curl -fsSL "$REPO_TARBALL" | tar -xz -C "$tmp" --strip-components=1; then
    rm -rf "$tmp"; print_error "Download failed: is the DigiPi online?"; exit 1
  fi
  NOZZLE_BOOTSTRAPPED=1 bash "${tmp}/install-nozzlemod.sh" "$@" </dev/null || rc=$?
  rm -rf "$tmp"
  exit "$rc"
}

# End: summary, then restart on a key press. The restart returns the filesystem to read-only and
# loads everything fresh. It also closes the web Shell page (its terminal runs inside lighttpd), which
# is why nothing restarts lighttpd before this.
finish() {
  local title="$1" line
  print_header "$title"
  for line in "${STATUS[@]}"; do echo -e "$line"; done
  # dev/deploy.sh only (over SSH): no restart, just load the new web server setting
  if [[ "${NOZZLE_DEV_NO_REBOOT:-}" == 1 ]]; then
    sudo systemctl restart lighttpd 2>/dev/null || true
    print_warning "Not restarting (dev). The filesystem stays writable until the next reboot."; return 0
  fi
  echo
  # one line per paragraph: the terminal wraps it (the Shell page is narrow)
  echo "DigiPi now restarts to finish. This puts the SD card back to read-only and starts everything fresh, so nothing is left running from before."
  echo
  echo "This window (the Shell page or SSH) will disconnect. Open the DigiPi web page again in a minute or two."
  echo
  if (: </dev/tty) 2>/dev/null; then       # stdin is the curl pipe: ask the terminal itself
    echo -ne "${YELLOW}Press any key to restart DigiPi...${NC}"
    read -rsn1 </dev/tty || true
    echo
  else
    print_info "Restarting in 10 seconds..."; sleep 10
  fi
  print_info "Restarting now."
  sudo systemctl reboot
}

install_xara() {
  print_header "Xara"
  # retry a start that races rigctld (see system/xara-retry.conf)
  local m
  for m in $XARA_MODES; do
    install_file "${SCRIPT_DIR}/system/xara-retry.conf" "/etc/systemd/system/${m}.service.d/nozzlemods-retry.conf"
  done
  local have; have="$(/usr/local/bin/xara --version 2>/dev/null | head -1 || true)"
  if [[ "$have" == "xara ${XARA_VERSION}" ]] && grep -qxF /usr/local/bin/xara "$MANIFEST" 2>/dev/null; then
    print_success "Xara ${XARA_VERSION} already installed"; status_ok "Xara ${XARA_VERSION} (already installed)"; return 0
  fi
  local tmp; tmp="$(mktemp -d /tmp/xara.XXXXXX)"
  print_info "Downloading Xara ${XARA_VERSION}..."
  if ! curl -fsSL -o "${tmp}/xara.tar.xz" "$XARA_URL"; then
    rm -rf "$tmp"; print_warning "Couldn't download Xara: skipped (run the installer again when online)."
    status_warn "Xara NOT installed: couldn't download it (run the installer again when online)"; return 0
  fi
  if ! echo "${XARA_SHA256}  ${tmp}/xara.tar.xz" | sha256sum -c --quiet - 2>/dev/null; then
    rm -rf "$tmp"; print_error "Xara download doesn't match its checksum: skipped."
    status_warn "Xara NOT installed: the download didn't match its checksum"; return 0
  fi
  tar -xJf "${tmp}/xara.tar.xz" -C "$tmp"
  local b
  for b in $XARA_BINS; do
    install_file "${tmp}/${XARA_PKG}/${b}" "/usr/local/bin/${b}" 755
  done
  rm -rf "$tmp"
  print_success "Installed Xara ${XARA_VERSION}: Xara FM and Xara HF are now on the main screen"
  status_ok "Xara ${XARA_VERSION}: Xara FM and Xara HF switches on the main screen"
}

install_atd578_rigctld() {
  print_header "AnyTone AT-D578 rigctld"
  # terminal control panel (main screen link "AT-D578" while a profile uses the AT-D578 rigctld)
  install_file "${SCRIPT_DIR}/bin/at578menu" /usr/local/bin/at578menu 755
  # Direwolf modes start rigctld when a profile sends their PTT through it (see system/direwolf-rigctld.conf)
  local m
  for m in $DIREWOLF_MODES; do
    [[ -f "/etc/systemd/system/${m}.service" ]] || continue
    install_file "${SCRIPT_DIR}/system/direwolf-rigctld.conf" "/etc/systemd/system/${m}.service.d/nozzlemods-rigctld.conf"
  done
  local have; have="$(/usr/local/bin/rigctld-atd578 --version 2>/dev/null | head -1 || true)"
  if [[ "$have" == *"SHA=${ATD578_COMMIT:0:7}"* ]] && grep -qxF /usr/local/bin/rigctld-atd578 "$MANIFEST" 2>/dev/null; then
    print_success "AT-D578 rigctld already installed"; status_ok "AT-D578 rigctld (already installed)"; return 0
  fi
  local tmp; tmp="$(mktemp -d /tmp/atd578.XXXXXX)"
  print_info "Downloading the AT-D578 rigctld..."
  if ! curl -fsSL -o "${tmp}/rigctld.tar.xz" "$ATD578_URL"; then
    rm -rf "$tmp"; print_warning "Couldn't download the AT-D578 rigctld: skipped (run the installer again when online)."
    status_warn "AT-D578 rigctld NOT installed: couldn't download it (run the installer again when online)"; return 0
  fi
  if ! echo "${ATD578_SHA256}  ${tmp}/rigctld.tar.xz" | sha256sum -c --quiet - 2>/dev/null; then
    rm -rf "$tmp"; print_error "AT-D578 rigctld download doesn't match its checksum: skipped."
    status_warn "AT-D578 rigctld NOT installed: the download didn't match its checksum"; return 0
  fi
  tar -xJf "${tmp}/rigctld.tar.xz" -C "$tmp"
  install_file "${tmp}/rigctld" /usr/local/bin/rigctld-atd578 755
  install_file "${tmp}/rigctl"  /usr/local/bin/rigctl-atd578 755
  rm -rf "$tmp"
  print_success "Installed the AT-D578 rigctld: turn on \"AT-D578 rigctld\" in an AnyTone radio profile to use it"
  status_ok "AT-D578 rigctld (turn on \"AT-D578 rigctld\" in an AnyTone radio profile)"
}

main() {
  require_digipi
  local a do_uninstall=0
  for a in "$@"; do
    case "$a" in
      --uninstall) do_uninstall=1 ;;
      *) print_error "Unknown option: $a"; exit 1 ;;
    esac
  done
  if [[ $do_uninstall -eq 1 ]]; then uninstall; finish "NozzleMods removed"; exit 0; fi

  print_header "NozzleMods for DigiPi"
  make_writable
  mkdir -p "$BACKUP_DIR"; touch "$MANIFEST"

  install_radio_profiles
  install_xara
  install_atd578_rigctld

  sudo systemctl daemon-reload
  finish "NozzleMods installed"
}

bootstrap "$@"
main "$@"
