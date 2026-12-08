# NozzleMods for DigiPi

Add-ons for [KM6LYW's DigiPi](https://digipi.org). Tested on DigiPi 2.3-Beta5.

## Install

On the DigiPi, open a terminal as user `pi` (SSH, or the Shell link on the DigiPi web page) and paste:

```bash
curl -fsSL https://raw.githubusercontent.com/CowboyPilot/DigiPi-NozzleMods/main/install-nozzlemod.sh | bash
```

The installer makes the filesystem writable (`sudo remount`) itself and backs up every DigiPi file before changing
it. Stop any running mode first. At the end it lists what was installed (and anything that couldn't be, such as a
download that failed) and asks you to press a key to restart DigiPi. The restart returns the filesystem to
read-only and starts everything fresh; it also closes the Shell page or SSH session, so open the DigiPi web page
again a minute or two later. Run the same line again later to update.

On a DigiPi that hasn't been set up yet, the main screen then says **NozzleMods installed**, and offers
**Restore from Backup** next to DigiPi's **Initialize** link (see [Backup and restore](#backup-and-restore)).

To remove NozzleMods:

```bash
curl -fsSL https://raw.githubusercontent.com/CowboyPilot/DigiPi-NozzleMods/main/install-nozzlemod.sh | bash -s -- --uninstall
```

That restores every DigiPi file the installer changed and undoes the radio tweaks; your profiles stay in
`~/NozzleMods/radio`. It also ends with a summary and a restart.

## User and radio profiles

DigiPi's Initialize page sets up one station and one radio and can't safely be run again. NozzleMods adds a
**Profiles** page (link on the main screen) where you can:

<p>
<img src="docs/images/profiles-users.png" width="400" alt="Profiles page: the user profile in use, with Edit and New profile">
<img src="docs/images/user-edit.png" width="300" alt="Editing a user profile: callsign, passwords, grid, location, GPS, default mode, screen, VNC size, App Persistence, VARA">
</p>

- keep several **user profiles** (callsign plus a subtitle such as "QTH" or "Portable, no screen"; passwords,
  grid, location, GPS device, default mode at boot, screen type, VNC desktop size: mobile, large or a custom
  resolution up to 2560x1440) and switch between them;
- turn on **App Persistence** for a user: DigiPi keeps Pat's mailbox in memory, so mail received, sent or
  written since the last Save Configuration is lost when it restarts or loses power. With this on, that
  user's mailbox is copied to the SD card a few seconds after anything changes (received, sent, drafts and
  outbox, archived, deleted), when Pat is switched off, and when DigiPi shuts down or restarts. A sudden
  power cut can still lose the last few seconds;
- keep several **radio profiles** (rig, serial device, baud rate, PTT method, audio hat) and switch between them;
- switch on built-in fixes for radios that need them. **Force 44.1kHz Audio** is for USB sound cards that can't
  run at 48 kHz: it sets ALSA, PipeWire, ARDOP, WSJT-X, JS8Call and Xara to 44.1 kHz. It also adds a sound device
  called **radio44k** ("Radio sound card at 44.1 kHz") that holds the radio's card at 44.1 kHz whatever rate an app
  asks for; Xara uses it, and you can pick it in FLDigi's audio settings (leave FLDigi's sample rate on Native).
  Picking a Yaesu FT-710 turns it
  on, along with the CAT baud rate for Direwolf; a Xiegu G90 fills in its
  rigctld options; an AnyTone AT-D578 turns on **AT-D578 rigctld** (see below). Switching to another radio puts
  the stock files back;
- keep **mixer levels** per radio: set them in Audio, then press **Save mixer levels** on the Profiles page.
  They're put back at boot, when the radio is plugged in or turned on, and when you switch to that radio.
  Below that, **Plugged in now** lists the sound cards and serial/PTT devices DigiPi sees, to help you pick the
  right device for a radio profile;
- keep **WSJT-X / JS8Call / FLDigi / flrig settings** per radio: press **Save Configuration** on the main
  screen and they're stored for the radio in use.

<p>
<img src="docs/images/radio-tweaks.png" width="400" alt="Radio profile tweaks: Force 44.1kHz Audio, CAT baud for PTT, AT-D578 rigctld, flrig">
<img src="docs/images/profiles-mixer.png" width="400" alt="Mixer levels box with the Save mixer levels button">
</p>

Every switch rebuilds DigiPi's configuration from its original files and runs DigiPi's own
`localize.sh`, so repeated changes don't pile up. Stop the running mode before switching.
If you change the audio hat, DigiPi needs a restart.

WSJT-X, JS8Call and FLDigi default to rig control through rigctld (Hamlib NET rigctl, 127.0.0.1:4532), but
they don't start rigctld themselves. Either start it with the **Start** button next to rigctld on the main
screen before you open the app, or set the app up to control the radio directly in its own settings (then
press Save Configuration so that radio keeps it).

Data2G's input is set to the radio's sound card (the first USB card, else card 0) each time a profile is
applied, because Data2G can't open "(system default)" as an input. If the radio was off at that moment, Data2G
fills it in when it starts. Leave its output on the system default: with Force 44.1kHz Audio, picking the radio's
card as Data2G's output runs the card at 48 kHz, which a 44.1 kHz-only radio (FT-710) can't take. Data2G's settings aren't saved per radio yet: changes made in its own
settings page are reset when you save or switch a profile.

Works on a fresh DigiPi or one that's already been initialized (version 2.3-Beta5).

Tested on a Raspberry Pi 5, Pi 4, Pi 3B and Pi Zero 2 W. Data2G only runs on a Pi 4 or Pi 5: DigiPi itself
doesn't start it on slower boards.

## Backup and restore

**Backup / restore** (in the main screen's profile box, and on the Profiles page) saves profiles to a file on
your computer or phone, and brings them back, onto the same DigiPi or another one.

<p>
<img src="docs/images/backup.png" width="380" alt="Backup page: user profiles with their Winlink mail, radio profiles, Include Winlink password with a caution, Download backup">
<img src="docs/images/restore.png" width="380" alt="Restore review: a radio profile whose name already exists is marked red; with Overwrite and Skip choices; another set to Overwrite is marked amber">
</p>

- **Back up:** tick the user and radio profiles to include, and for each user their **Winlink (Pat) mail**.
  A radio profile brings its saved app settings (WSJT-X, JS8Call, FLDigi, flrig) and mixer levels. The file
  (`digipi-profiles-<date>.tar.gz`) downloads after a short progress screen.
- **Winlink password:** left out unless you tick **Include Winlink password**. It's then stored in plain text in
  the file, so keep the file somewhere safe. Restoring a backup without it keeps the password already on the
  DigiPi, or you enter it again in the user profile.
- **Restore:** upload a backup, and DigiPi shows each profile in it with its main settings. Tick the ones to
  import. If a name is already used on this DigiPi, it's marked: change the name, pick **Overwrite** to
  replace the profile here, or **Skip** to leave the one here as it is. Nothing changes until you press **Import**, and Cancel leaves everything as it was.
  Winlink mail is added to the callsign's mailbox; mail already there is kept. Overwriting the profile in use
  needs the running mode stopped first, and sets DigiPi up again like saving that profile does.
- **Use after importing:** pick a restored user and radio profile to switch to once the import is done. On a
  DigiPi that hasn't been set up yet (fresh SD card), **Restore from Backup** next to Initialize opens this page
  with the first ones already picked: Import sets DigiPi up with them instead of Initialize (the Initialize
  link goes away, and the blank profiles the installer made are removed). Then restart DigiPi when it asks.
- Restore only takes the files a backup is made of, and checks every setting the same way the Profiles page
  does, so a damaged or edited file is refused rather than half imported.

## Xara

The installer adds [Xara](https://github.com/CowboyPilot/xara) 1.3.0 (a VARA-compatible HF/FM modem):
`xara`, `xara-keygen` and `xara-monitor` go in `/usr/local/bin`. DigiPi already has the Xara FM and
Xara HF modes, so their switches appear on the main screen once it's installed. Your callsign, PTT and
VARA registration come from your profiles. When the radio is keyed through rigctld, switching Xara on waits
(up to 10 s) until rigctld answers, so Xara connects on the first try. Uninstalling removes the binaries.

> **About `xara-keygen`:** it is not a license key generator. It generates encoding table keys: the
> waveform "keying" tables Xara uses, built from a name you choose, so a group of stations using the same
> name hear only each other. It does not bypass licensing for any copyrighted software. A keying is not
> encryption either; on amateur bands, publish the keying name you use.

## AnyTone AT-D578 rigctld

DigiPi's Hamlib 4.7.2 has an early AT-D578 driver. The rewritten one (Hamlib/Hamlib#2088) is only in
Hamlib 5.0, which isn't released yet. The installer adds a self-contained build of it, made from
[CowboyPilot/Hamlib](https://github.com/CowboyPilot/Hamlib), as `/usr/local/bin/rigctld-atd578` (and
`rigctl-atd578`), next to DigiPi's own rigctld, which stays as it is. The build is downloaded from this repo's
[releases](https://github.com/CowboyPilot/DigiPi-NozzleMods/releases), so it only changes when NozzleMods moves
to a newer tested one, and it is checked against a pinned SHA-256.

Turn on **AT-D578 rigctld** in a radio profile (picking the AnyTone AT-D578, rig 37001, does it for you) and,
for that radio:
- rigctld runs the new build;
- Direwolf and Data2G control the radio through rigctld (127.0.0.1:4532) instead of opening it themselves, so
  every app uses the new driver. The Direwolf modes start rigctld when they need it.

<p>
<img src="docs/images/radio-edit.png" width="400" alt="AT-D578 radio profile: AnyTone D578A (37001), 115200 baud, rigctld option commode = 1">
</p>

By default the driver only keys PTT, like the hand mic, and leaves the radio's display alone. For frequency, VFO
and clock control as well, add the rigctld option **commode** = 1 (COM mode) to the profile. The radio then shows
"EXTERNAL CABLE MODE" and its display is locked while connected, and frequency can only be set on Channel A in VFO
mode (see the [driver notes](https://github.com/CowboyPilot/Hamlib/blob/master/rigs/anytone/README.md)). commode is
only used together with AT-D578 rigctld.

**AT-D578 Radio Control:** while the active radio uses AT-D578 rigctld, the main screen's link table has an
**AT-D578** link. It opens a terminal control panel (`at578menu`):

<p>
<img src="docs/images/at578menu.png" width="560" alt="at578menu: VFO A and VFO B side by side with channel, offset, tones, power, bandwidth and squelch; numbered keys for the active VFO">
</p>

The numbered keys change the active VFO: VFO/channel mode, frequency
or channel number, repeater offset (e.g. `+5`, `-0.6` MHz or simplex), CTCSS/DCS tones, TX power, bandwidth and
squelch. Key 1 swaps the active VFO, and 7 and 8 set the volume and speaker output (hand mic, internal or both)
for the whole radio. Offset and tones are stored
in the channel, so the radio only lets you change them in VFO mode. It works through the
running rigctld, so it can stay open next to Direwolf, Pat or WSJT-X. If rigctld isn't running, it starts its own
on the radio's serial port and stops it when you quit. Frequency, channel and settings changes need commode = 1.
Both VFOs are shown side by side: the menu turns on VFO arguments for its own connection only, so rigctld runs
without `--vfo` (which Pat's PTT doesn't work with) and other apps are unaffected.

Other radios and all the apps keep DigiPi's Hamlib 4.7.2. Uninstalling removes the build and puts everything back.

## Main screen

<p>
<img src="docs/images/main-screen.png" width="400" alt="DigiPi main screen with NozzleMods: running modes link to their pages, AT-D578 link, rigctld status running rigctld-atd578">
<img src="docs/images/profile-box.png" width="400" alt="Profile box: user, radio and app profile in use, Change profiles link">
</p>

- Each mode's web page link moves onto its switch: while a mode is on, its name becomes the link to its page.
  The link table underneath keeps only the tools that don't have a switch.
- **rigctld** status below the links: the running command with Stop and Restart buttons, or Stopped / Failed
  with a Start button.
- **Manual Setup Required** appears while WSJT-X, JS8Call or FLDigi is running, as a reminder that they don't
  start rigctld themselves.
- A profile box shows the user and radio profiles in use, with a link to change them. (App settings are
  saved with the radio profile for now; separate app profiles are planned.)
- With an AT-D578 profile in use, the **AT-D578** link opens the radio control panel (see above), and the
  rigctld line shows it running `rigctld-atd578` with the profile's options.

## Credits

- **VintageSalads** (DigiPi Discord) for the idea of switching between profiles, and for the profile UI
  that inspired ours.
- **KM6LYW** for [DigiPi](https://digipi.org), which all of this builds on.
