<?php
// NozzleMods: shared by the profile pages (nozzle-radio.php, nozzle-backup.php). All changes go through
// nozzle-radio (run as root), which validates every value; these pages only build its arguments.
const NR = '/home/pi/NozzleMods/bin/nozzle-radio';

function nr(array $args, &$ok = null) {
  $cmd = 'sudo ' . NR;
  foreach ($args as $a) $cmd .= ' ' . escapeshellarg($a);
  exec($cmd . ' 2>&1', $out, $rc);
  $ok = ($rc === 0);
  return implode("\n", $out);
}
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES); }

$INTERFACES = [
  'usbradio'  => 'USB-connected radio (CAT)',
  'aioc'      => 'AIOC / CM108 / TOADs DI / AllScan URI',
  'digirig'   => 'DigiRig Mobile',
  'digipihat' => 'DigiPi Hat',
  'fepi'      => 'Fe-Pi Hat, GPIO12',
  'drapizero' => 'DRA Pi Zero Hat',
  'aiz'       => 'Audio Injector, GPIO12',
  'usbaudio'  => 'USB Audio, GPIO12',
  'custom'    => 'Custom (enter values below)',
];
$DISPLAYS = ['dsi' => 'DSI 800x480', 'hdmi' => 'HDMI', 'st7789' => 'ST7789 240x240',
             'ili9486' => 'ILI9486 320x480', 'mhs35' => 'MHS35 320x480', 'ili9341' => 'ILI9341 240x320'];
// VNC desktop sizes offered under "Custom Resolution" (common 4:3, 16:9 and 16:10 screens)
$VNC_SIZES = ['1280x720', '1280x800', '1366x768', '1440x900', '1600x900', '1600x1200',
              '1680x1050', '1920x1080', '1920x1200', '2560x1440'];
// same choices as DigiPi's Initialize page
$MODES = ['standby' => 'Standby', 'tnc' => 'APRS TNC', 'tnc300b' => 'APRS TNC HF', 'tracker' => 'APRS Tracker',
          'digipeater' => 'APRS Digipeater', 'webchat' => 'APRS WebChat', 'node' => 'AX.25 Node',
          'winlinkrms' => 'Winlink Server', 'wsjtx' => 'WSJTX', 'js8call' => 'JS8Call', 'sstv' => 'SSTV', 'fldigi' => 'FLDigi'];

function user_summary($u) {
  global $DISPLAYS, $MODES;
  $parts = array_filter([$u['GRID'] ?? '', ($u['LAT'] ?? '') . ', ' . ($u['LON'] ?? ''), 'GPS ' . ($u['GPS'] ?? '')]);
  $parts[] = 'screen ' . ($DISPLAYS[$u['DISPLAYTYPE'] ?? ''] ?? ($u['DISPLAYTYPE'] ?? ''));
  if (!empty($u['VNCSIZE'])) $parts[] = 'VNC ' . $u['VNCSIZE'];
  elseif (!empty($u['BIGVNC'])) $parts[] = 'VNC 1280x1024';
  $parts[] = 'boot: ' . ($MODES[$u['DEFAULTMODE'] ?? 'standby'] ?? $u['DEFAULTMODE']);
  if (!empty($u['APPPERSIST'])) $parts[] = 'App Persistence';
  return implode(' · ', $parts);
}

// Extra rigctld settings offered on the form (rigctld -C key=value).
// Valid values from `rigctl -L` (Hamlib 4.7). Keep in step with rigopt_rule in bin/nozzle-radio.
$RIG_OPTIONS = [
  'rts_state' => ['values' => 'Unset, ON, OFF',
                  'help'   => 'Holds the serial port RTS line ON or OFF (Unset leaves it alone). Use OFF when RTS keys the radio or upsets CAT.'],
  'stop_bits' => ['values' => '0 to 3, normally 1 or 2',
                  'help'   => 'Serial stop bits. Hamlib default is 1; some radios need 2.'],
  'commode'   => ['values' => '0 or 1',
                  'help'   => 'AnyTone AT-D578 only, needs "AT-D578 rigctld" below. 1 = COM mode: frequency, VFO and clock '
                            . 'control as well as PTT, but the radio shows EXTERNAL CABLE MODE and its display is locked while '
                            . 'connected. Frequency can only be set on Channel A in VFO mode. 0 (default) = PTT only, no lockout.'],
];
// Radio tweaks: built-in fixes a profile can switch on. Keep in step with apply_tweaks in bin/nozzle-radio.
$RIG_TWEAKS = [
  'audio44100'        => ['row'   => 'Audio',
                          'label' => 'Force 44.1kHz Audio',
                          'help'  => "For USB sound cards that can't run at 48 kHz (the Yaesu FT-710's resets if played at 48 kHz). "
                                   . "Sets ALSA's mixing rate to 44100 Hz, adds a default device that resamples to 44100 Hz (~/.asoundrc), "
                                   . "points ARDOP and WSJT-X at it, gives Xara a named device held at 44100 Hz (radio44k, also selectable in FLDigi), "
                                   . "and sets PipeWire (used by JS8Call) to 44100 Hz."],
  'direwolf_cat_baud' => ['row'   => 'Direwolf',
                          'label' => 'CAT baud for PTT',
                          'help'  => "Adds the baud rate above to Direwolf's PTT RIG line, for radios Direwolf can't key at Hamlib's default speed."],
  'atd578_rigctld'    => ['row'   => 'Hamlib',
                          'label' => 'AT-D578 rigctld',
                          'help'  => "For the AnyTone AT-D578: runs rigctld from the CowboyPilot Hamlib build, with the rewritten AT-D578 "
                                   . "backend (Hamlib 5.0, installed by NozzleMods next to DigiPi's own 4.7.2). Direwolf and Data2G are "
                                   . "pointed at rigctld too, so every app controls the radio through it."],
];
// Suggested settings per Hamlib rig number (radio/rig-presets.json)
$RIG_PRESETS = json_decode(@file_get_contents('/home/pi/NozzleMods/radio/rig-presets.json') ?: '{}', true) ?: [];
unset($RIG_PRESETS['_about']);

function summary($p) {
  $r = $p['RIGNUMBER'] ?? ''; $d = $p['DEVICEFILE'] ?? ''; $b = $p['BAUDRATE'] ?? '';
  if (ctype_digit($r))      $ptt = "CAT rig $r @ $b, $d";
  elseif ($r === 'CM108')   $ptt = "CM108 PTT, $d";
  elseif ($r === 'GPIO')    $ptt = "GPIO PTT";
  elseif ($r !== '')        $ptt = "$r PTT on $d";
  else                      $ptt = "radio not set";
  $parts = array_filter([$p['BANDS'] ?? '', $ptt]);
  $hat = $p['I2CAUDIO'] ?? '';
  if ($hat !== '' && $hat !== 'fepi') $parts[] = "audio hat $hat";
  if (!empty($p['FLRIG'])) $parts[] = 'flrig';
  if (!empty($p['RIGOPTS']) && ctype_digit($r)) $parts[] = 'rigctld ' . str_replace(',', ', ', $p['RIGOPTS']);
  global $RIG_TWEAKS;
  foreach (array_filter(explode(',', $p['TWEAKS'] ?? '')) as $t) $parts[] = $RIG_TWEAKS[$t]['label'] ?? $t;
  return implode(', ', $parts);
}
