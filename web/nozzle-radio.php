<?php
// NozzleMods: radio profiles for DigiPi. All changes go through nozzle-radio (run as root),
// which validates every value; this page only builds its arguments.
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

// Serial and HID devices plugged in now: [device => description]
function detected_devices() {
  $devs = [];
  foreach (glob('/dev/serial/by-id/*') ?: [] as $link) {
    $name = basename($link);
    $label = preg_replace(['/^usb-/', '/_[0-9A-Fa-f]{6,}(?=-if)/', '/-port\d+$/', '/_/'], ['', '', '', ' '], $name);
    $devs[basename(readlink($link))] = $label;
  }
  foreach (array_merge(glob('/dev/ttyUSB*') ?: [], glob('/dev/ttyACM*') ?: []) as $d)
    $devs[basename($d)] = $devs[basename($d)] ?? 'serial port';
  foreach (glob('/sys/class/hidraw/hidraw*') ?: [] as $h) {
    $label = 'HID device';
    foreach (@file("$h/device/uevent") ?: [] as $line)
      if (strpos($line, 'HID_NAME=') === 0) $label = trim(substr($line, 9));
    $devs[basename($h)] = $label;
  }
  ksort($devs, SORT_NATURAL);
  return $devs;
}

// Hamlib rigs from DigiPi's riglist.txt (fixed-width columns): [manufacturer => [[number, model, status]]]
function rig_list() {
  $lines = @file('/var/www/html/riglist.txt', FILE_IGNORE_NEW_LINES) ?: [];
  if (!$lines) return [];
  $hdr = $lines[0];
  $cMfg = strpos($hdr, 'Mfg'); $cModel = strpos($hdr, 'Model'); $cVer = strpos($hdr, 'Version'); $cStat = strpos($hdr, 'Status');
  if ($cMfg === false || $cModel === false || $cVer === false) return [];
  $rigs = [];
  foreach (array_slice($lines, 1) as $l) {
    $num = trim(substr($l, 0, $cMfg));
    if (!ctype_digit($num)) continue;          // RTS / DTR rows are PTT methods, not rigs
    $mfg   = trim(substr($l, $cMfg, $cModel - $cMfg));
    $model = trim(substr($l, $cModel, $cVer - $cModel));
    $stat  = $cStat !== false ? trim(substr($l, $cStat, 12)) : '';
    if ($mfg === '' || $model === '') continue;
    $rigs[$mfg][] = [$num, $model, $stat];
  }
  uksort($rigs, 'strcasecmp');
  foreach ($rigs as &$models) usort($models, fn($a, $b) => strnatcasecmp($a[1], $b[1]));
  return $rigs;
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

// ---------------------------------------------------------------- actions
$msg = ''; $ok = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['action'] ?? '';
  $force = !empty($_POST['force']) ? ['--force'] : [];
  switch ($act) {
    case 'use':
      $msg = nr(array_merge(['use', $_POST['id'] ?? ''], $force), $ok); break;
    case 'save':
      $args = ['set', $_POST['id'] ?? ''];
      foreach (['NAME','NOTES','BANDS','INTERFACE','BAUDRATE','I2CAUDIO'] as $k)
        if (isset($_POST[$k])) $args[] = $k . '=' . trim($_POST[$k]);
      $rig = $_POST['RIGNUMBER'] ?? '';
      if ($rig === '__other') $rig = $_POST['RIGNUMBER_OTHER'] ?? '';
      if (trim($rig) !== '') $args[] = 'RIGNUMBER=' . trim($rig);
      $opts = [];
      foreach ($_POST['RIGOPT_KEY'] ?? [] as $i => $k) {
        $v = trim($_POST['RIGOPT_VAL'][$i] ?? '');
        if ($k !== '' && $v !== '') $opts[] = "$k=$v";
      }
      $args[] = 'RIGOPTS=' . implode(',', $opts);
      $tw = array_values(array_intersect(array_keys($RIG_TWEAKS), (array)($_POST['TWEAKS'] ?? [])));
      $args[] = 'TWEAKS=' . implode(',', $tw);
      $dev = $_POST['DEVICEFILE'] ?? '';
      if ($dev === '__other') $dev = $_POST['DEVICEFILE_OTHER'] ?? '';
      if (trim($dev) !== '') $args[] = 'DEVICEFILE=' . trim($dev);
      $args[] = 'FLRIG=' . (isset($_POST['FLRIG']) ? '1' : '');
      $msg = nr(array_merge($args, $force), $ok);
      break;
    case 'new':
      $id = trim(nr(['new', trim($_POST['name'] ?? ''), $_POST['from'] ?? ''], $ok));
      if ($ok) { header('Location: ?edit=' . urlencode($id)); exit; }
      $msg = $id; break;
    case 'delete':
      $msg = nr(['delete', $_POST['id'] ?? ''], $ok); break;
    case 'user-use':
      $msg = nr(array_merge(['user-use', $_POST['id'] ?? ''], $force), $ok); break;
    case 'user-save':
      $args = ['user-set', $_POST['id'] ?? ''];
      foreach (['CALL','SUBTITLE','APRSPASS','GRID','LAT','LON','GPS','DEFAULTMODE','DISPLAYTYPE'] as $k)
        if (isset($_POST[$k])) $args[] = $k . '=' . trim($_POST[$k]);
      foreach (['WLPASS','NODEPASS'] as $k)   // blank = keep the current password
        if (trim($_POST[$k] ?? '') !== '') $args[] = $k . '=' . trim($_POST[$k]);
      $vnc = $_POST['VNCMODE'] ?? 'mobile';
      $size = in_array($_POST['VNCSIZE'] ?? '', $VNC_SIZES, true) ? $_POST['VNCSIZE'] : '';
      if ($vnc === 'custom' && $size === '') $vnc = 'mobile';
      $args[] = 'BIGVNC=' . ($vnc === 'large' ? '1' : '');
      $args[] = 'VNCSIZE=' . ($vnc === 'custom' ? $size : '');
      $args[] = 'XARAREGISTERED=' . (isset($_POST['XARAREGISTERED']) ? 'yes' : 'no');
      $args[] = 'APPPERSIST=' . (isset($_POST['APPPERSIST']) ? '1' : '');
      $msg = nr(array_merge($args, $force), $ok); break;
    case 'user-new':
      $id = trim(nr(['user-new', trim($_POST['call'] ?? '')], $ok));
      if ($ok) { header('Location: ?user=' . urlencode($id)); exit; }
      $msg = $id; break;
    case 'user-delete':
      $msg = nr(['user-delete', $_POST['id'] ?? ''], $ok); break;
    case 'levels-save':
      $msg = nr(['levels-save'], $ok); break;
    case 'reboot':
      shell_exec('sudo /sbin/shutdown -r 0');
      $msg = 'Restarting DigiPi...'; break;
  }
}

$state = json_decode(nr(['json']), true) ?: ['profiles' => [], 'users' => [], 'active' => '', 'active_user' => ''];
$byId = [];
foreach ($state['profiles'] as $p) $byId[$p['id']] = $p;
$active  = $byId[$state['active']] ?? null;
$usersById = [];
foreach ($state['users'] as $u) $usersById[$u['id']] = $u;
$activeUser = $usersById[$state['active_user']] ?? null;
$stationSet = ($activeUser['CALL'] ?? 'KX6XXX') !== 'KX6XXX';
$running = $state['running_modes'] ?? [];
$edit    = $_GET['edit'] ?? null;
$editP   = ($edit !== null && isset($byId[$edit])) ? $byId[$edit] : null;
$editU   = $_GET['user'] ?? null;
$editU   = ($editU !== null && isset($usersById[$editU])) ? $usersById[$editU] : null;
if (!$editP && !$editU && !$stationSet && $activeUser) $editU = $activeUser;   // first run: ask for the callsign
?>
<?php include 'header.php' ?>
<style>
  .nr        { width: 400px; font-size: 0.95em; }
  .nr fieldset { border: 1px solid #ccc; margin: 12px 0; padding: 6px 10px; }
  .nr legend { font-weight: bold; }
  .nr .prof  { border-bottom: 1px solid #ddd; padding: 8px 4px; display: flex; align-items: center; }
  .nr .prof:last-of-type { border-bottom: 0; }
  .nr .prof.active { background: #e6f2e0; }
  .nr .prof .info { flex: 1; margin: 0; }
  .nr .sub   { color: #555; font-size: 0.9em; }
  .nr .note  { color: #777; font-size: 0.85em; }
  .nr .msg   { background: #f4f4f4; border-left: 4px solid #6a6; padding: 6px; white-space: pre-wrap; font-size: 0.85em; }
  .nr .msg.err { border-left-color: #c33; }
  .nr .warn  { background: #fff4d6; padding: 6px; border-left: 4px solid #e0a800; }
  .nr table td { padding: 2px 4px; vertical-align: top; }
  .nr li { overflow-wrap: anywhere; }
  .nr .optrow { margin-bottom: 4px; }
  .nr .optrow select { width: 45%; }
  .nr .optrow input.optval { width: 35%; }
  .nr input[type=text], .nr input[type=password], .nr select { width: 100%; box-sizing: border-box; }
</style>
<div class="nr">
<h3>Profiles</h3>
<p class="sub">Changing or editing a profile starts nothing and transmits nothing. Stop the
running mode first; each mode reads the radio when it starts.</p>

<?php if ($msg !== ''): ?>
  <div class="msg <?= $ok ? '' : 'err' ?>"><?= h($msg) ?></div>
<?php endif; ?>

<?php if ($running): ?>
  <div class="warn">Running now: <strong><?= h(implode(', ', $running)) ?></strong>.
  Stop it on the main screen before changing radios.</div>
<?php endif; ?>

<?php if (!empty($state['reboot_required'])): ?>
  <div class="warn">The audio hat setting changed. Restart DigiPi for it to take effect.
    <form method="post" style="display:inline"><button name="action" value="reboot">Restart now</button></form></div>
<?php endif; ?>

<?php if ($editP): /* ------------------------------------------------ edit form */ ?>
<fieldset><legend>Edit: <?= h($editP['NAME']) ?></legend>
<form method="post" action="nozzle-radio.php">
<input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= h($editP['id']) ?>">
<table width="100%">
<tr><td>Name</td><td><input type="text" name="NAME" maxlength="40" value="<?= h($editP['NAME']) ?>"></td></tr>
<tr><td>Bands</td><td><input type="text" name="BANDS" maxlength="30" placeholder="HF, VHF/UHF" value="<?= h($editP['BANDS'] ?? '') ?>"></td></tr>
<tr><td>Notes</td><td><input type="text" name="NOTES" maxlength="120" value="<?= h($editP['NOTES'] ?? '') ?>"></td></tr>
<tr><td>Interface</td><td><select name="INTERFACE" id="iface" onchange="nrIface()">
<?php foreach ($INTERFACES as $k => $label): ?>
  <option value="<?= h($k) ?>" <?= ($editP['INTERFACE'] ?? '') === $k ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?>
</select></td></tr>
<tr id="devrow"><td>Device</td><td>
<?php $devs = detected_devices(); $cur = $editP['DEVICEFILE'] ?? ''; ?>
<select name="DEVICEFILE" id="devsel" onchange="nrDev()">
<?php foreach ($devs as $d => $label): ?>
  <option value="<?= h($d) ?>" <?= $d === $cur ? 'selected' : '' ?>><?= h("$d - $label") ?></option>
<?php endforeach; ?>
<?php if ($cur !== '' && !isset($devs[$cur])): ?>
  <option value="<?= h($cur) ?>" selected><?= h("$cur - not plugged in now") ?></option>
<?php endif; ?>
  <option value="__other">Other...</option>
</select>
<input type="text" name="DEVICEFILE_OTHER" id="devother" placeholder="ttyUSB0" style="display:none; margin-top:4px">
<span class="note" id="devnote"></span></td></tr>
<tbody id="manual">
<?php
  $rigs = rig_list();
  $rigs['PTT only'] = [['CM108', 'CM108 / AIOC (hidraw)', ''], ['GPIO', 'GPIO12', ''], ['RTS', 'RTS on serial port', ''], ['DTR', 'DTR on serial port', '']];
  $curRig = $editP['RIGNUMBER'] ?? '';
  $curMfg = '';
  foreach ($rigs as $m => $models) foreach ($models as $r) if ($r[0] === $curRig) $curMfg = $m;
?>
<tr><td>Make</td><td><select id="rigmfg" onchange="nrMfg()">
<?php foreach (array_keys($rigs) as $m): ?>
  <option value="<?= h($m) ?>" <?= $m === $curMfg ? 'selected' : '' ?>><?= h($m) ?></option>
<?php endforeach; ?>
  <option value="__other" <?= $curMfg === '' ? 'selected' : '' ?>>Other (enter rig number)</option>
</select></td></tr>
<tr><td>Model</td><td><select name="RIGNUMBER" id="rigmodel" onchange="nrModel(true)"></select>
  <input type="text" name="RIGNUMBER_OTHER" id="rigother" value="<?= h($curMfg === '' ? $curRig : '') ?>" placeholder="Hamlib rig number" style="display:none">
  <span class="note" id="rignote"></span></td></tr>
<script>
var NR_RIGS = <?= json_encode($rigs, JSON_HEX_TAG | JSON_HEX_AMP) ?>, NR_CURRIG = <?= json_encode($curRig) ?>;
function nrMfg() {
  var mfg = document.getElementById('rigmfg').value, sel = document.getElementById('rigmodel');
  sel.innerHTML = '';
  if (mfg === '__other') {
    sel.innerHTML = '<option value="__other">-</option>';
  } else {
    (NR_RIGS[mfg] || []).forEach(function (r) {
      var o = document.createElement('option');
      o.value = r[0];
      o.textContent = r[1] + (/^\d+$/.test(r[0]) ? ' (' + r[0] + ')' : '') + (r[2] && r[2] !== 'Stable' ? ' - ' + r[2] : '');
      if (r[0] === NR_CURRIG) o.selected = true;
      sel.appendChild(o);
    });
  }
  sel.style.display = mfg === '__other' ? 'none' : '';
  document.getElementById('rigother').style.display = mfg === '__other' ? '' : 'none';
  nrModel(nrLoaded);
}
var nrLoaded = false;
function nrModel(userChange) {
  var v = document.getElementById('rigmodel').value;
  if (userChange) nrPreset(v);
  document.getElementById('rignote').innerHTML = /^\d+$/.test(v)
    ? 'Hamlib rig ' + v + ' (<a href="riglist.txt" target="riglist">full list</a>)'
    : (document.getElementById('rigmfg').value === '__other' ? 'Hamlib number, or CM108, GPIO, RTS, DTR' : '');
}
nrMfg();
</script>
<tr><td>Baud rate</td><td><input type="text" name="BAUDRATE" id="baud" value="<?= h($editP['BAUDRATE'] ?? '') ?>"></td></tr>
<tr><td>rigctld options</td><td>
  <div id="rigopts"></div>
  <button type="button" onclick="nrOptAdd('', '')">Add option</button>
  <div class="note" id="presetnote"></div>
  <div class="note">Passed to rigctld, which Pat, SSTV, Data2G and VARA start. Only for Hamlib rigs.</div>
</td></tr>
</tbody>
<script>
var NR_OPTS = <?= json_encode($RIG_OPTIONS, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
var NR_PRESETS = <?= json_encode((object)$RIG_PRESETS, JSON_HEX_TAG | JSON_HEX_AMP) ?>;
var NR_LASTPRESET = null;
function nrOptAdd(key, val) {
  var row = document.createElement('div');
  row.className = 'optrow';
  var sel = document.createElement('select');
  sel.name = 'RIGOPT_KEY[]';
  Object.keys(NR_OPTS).forEach(function (k) {
    var o = document.createElement('option'); o.value = k; o.textContent = k;
    if (k === key) o.selected = true;
    sel.appendChild(o);
  });
  var inp = document.createElement('input');
  inp.type = 'text'; inp.name = 'RIGOPT_VAL[]'; inp.value = val; inp.className = 'optval';
  var del = document.createElement('button');
  del.type = 'button'; del.textContent = '\u00d7'; del.title = 'Remove';
  del.onclick = function () { row.remove(); };
  var help = document.createElement('div'); help.className = 'note';
  sel.onchange = function () { nrOptHelp(sel, inp, help); };
  row.append(sel, inp, del, help);
  document.getElementById('rigopts').appendChild(row);
  nrOptHelp(sel, inp, help);
}
function nrOptHelp(sel, inp, help) {
  var d = NR_OPTS[sel.value];
  inp.placeholder = d.values; inp.title = 'Valid: ' + d.values;
  help.textContent = 'Valid: ' + d.values + '. ' + d.help;
}
function nrTweaksNow() {
  return Array.prototype.map.call(document.querySelectorAll('input.tweak:checked'), function (c) { return c.value; }).join(',');
}
function nrOptsNow() {
  var out = {};
  document.querySelectorAll('#rigopts .optrow').forEach(function (r) {
    var v = r.querySelector('input').value.trim();
    if (v !== '') out[r.querySelector('select').value] = v;
  });
  return JSON.stringify(out) + '|' + nrTweaksNow();
}
// picking a model fills in its suggested settings; options that only came from the
// previous model's suggestion are cleared first
function nrPreset(rig) {
  var note = document.getElementById('presetnote'), p = NR_PRESETS[rig];
  if (NR_LASTPRESET !== null && nrOptsNow() === NR_LASTPRESET) {
    document.getElementById('rigopts').innerHTML = '';
    document.querySelectorAll('input.tweak').forEach(function (c) { c.checked = false; });
  }
  NR_LASTPRESET = null; note.textContent = '';
  if (!p) return;
  document.getElementById('rigopts').innerHTML = '';
  Object.keys(p.options || {}).forEach(function (k) { if (NR_OPTS[k]) nrOptAdd(k, p.options[k]); });
  document.querySelectorAll('input.tweak').forEach(function (c) { c.checked = (p.tweaks || []).indexOf(c.value) >= 0; });
  if (p.baud) document.getElementById('baud').value = p.baud;
  NR_LASTPRESET = nrOptsNow();
  note.textContent = 'Suggested settings for ' + (p.name || 'this rig') + ' filled in. Change them if your setup differs.';
}
(<?= json_encode($editP['RIGOPTS'] ?? '') ?>).split(',').forEach(function (pair) {
  var i = pair.indexOf('=');
  if (i > 0 && NR_OPTS[pair.slice(0, i)]) nrOptAdd(pair.slice(0, i), pair.slice(i + 1));
});
nrLoaded = true;
</script>
<?php $curTw = array_filter(explode(',', $editP['TWEAKS'] ?? '')); foreach ($RIG_TWEAKS as $k => $t): ?>
<tr><td><?= h($t['row']) ?></td><td>
  <label title="<?= h($t['help']) ?>" style="display:block"><input type="checkbox" name="TWEAKS[]" value="<?= h($k) ?>" class="tweak"
    <?= in_array($k, $curTw, true) ? 'checked' : '' ?>> <?= h($t['label']) ?></label>
  <div class="note" style="margin:0 0 4px 22px"><?= h($t['help']) ?></div>
</td></tr>
<?php endforeach; ?>
<tbody id="hatrow">
<tr><td>Audio hat</td><td><select name="I2CAUDIO">
<?php foreach (['fepi' => 'None / Fe-Pi (default)', 'aiz' => 'Audio Injector', 'drapizero' => 'DRA Pi Zero'] as $k => $label): ?>
  <option value="<?= h($k) ?>" <?= ($editP['I2CAUDIO'] ?? 'fepi') === $k ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?></select>
  <span class="note">I2C sound hat; changing it needs a restart</span></td></tr>
</tbody>
<tr><td>flrig</td><td><label><input type="checkbox" name="FLRIG" <?= !empty($editP['FLRIG']) ? 'checked' : '' ?>> Start flrig in the VNC desktop</label></td></tr>
</table>
<div class="warn" style="margin-top:6px">WSJT-X, JS8Call and FLDigi don't start rigctld: they're set to reach
  the radio through it (Hamlib NET rigctl, 127.0.0.1:4532), so start rigctld on the main screen first. To set them up
  another way, change the app's own settings, then press <em>Save Configuration</em> on the main screen so it's kept with this radio.</div>
<?php if ($editP['id'] === $state['active']): ?>
  <p class="note">This is the radio in use: saving rebuilds the configuration now.</p>
<?php endif; ?>
<button type="submit">Save</button> <a href="nozzle-radio.php">Cancel</a>
</form>
<?php if ($editP['id'] !== $state['active']): ?>
<form method="post" action="nozzle-radio.php" onsubmit="return confirm('Delete this radio profile?')" style="margin-top:8px">
  <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= h($editP['id']) ?>">
  <button type="submit">Delete profile</button>
</form>
<?php endif; ?>
</fieldset>
<script>
// presets that only use GPIO PTT don't need a device
var NR_GPIO = ['fepi', 'drapizero', 'aiz', 'usbaudio'];
function nrPick(re) {           // select the first detected device whose label matches
  var sel = document.getElementById('devsel');
  if (re.test(sel.options[sel.selectedIndex].text)) return;
  for (var i = 0; i < sel.options.length; i++)
    if (re.test(sel.options[i].text)) { sel.selectedIndex = i; break; }
  nrDev();
}
function nrIface() {
  var v = document.getElementById('iface').value;
  document.getElementById('manual').style.display = (v === 'usbradio' || v === 'custom') ? '' : 'none';
  document.getElementById('hatrow').style.display = v === 'custom' ? '' : 'none';
  document.getElementById('devrow').style.display = NR_GPIO.indexOf(v) >= 0 ? 'none' : '';
  var note = '';
  if (v === 'aioc') { note = 'CM108 PTT: pick the radio\'s sound card, not a keyboard or mouse.';
                      nrPick(/^hidraw\d+ - .*(C-Media|CM108|AIOC|All-In-One|URI|Audio)/i); }
  else if (v === 'digirig' || v === 'digipihat') { note = 'Serial port used for RTS/DTR PTT.'; nrPick(/^tty(USB|ACM)/); }
  else if (v === 'usbradio') note = 'The radio\'s CAT port (for dual ports, usually the first / Enhanced one).';
  document.getElementById('devnote').textContent = note;
}
function nrDev() {
  document.getElementById('devother').style.display =
    document.getElementById('devsel').value === '__other' ? '' : 'none';
}
nrIface(); nrDev();
</script>

<?php elseif ($editU): $st = $editU; /* ---------------------------- user form */ ?>
<fieldset><legend>Edit user: <?= h($st['CALL']) ?><?= $st['SUBTITLE'] !== '' ? ' (' . h($st['SUBTITLE']) . ')' : '' ?></legend>
<?php if (!$stationSet): ?><p class="warn">Enter your callsign and station details first.</p><?php endif; ?>
<form method="post" action="nozzle-radio.php">
<input type="hidden" name="action" value="user-save"><input type="hidden" name="id" value="<?= h($st['id']) ?>">
<table width="100%">
<tr><td>Callsign</td><td><input type="text" name="CALL" value="<?= h($st['CALL'] ?? '') ?>"> <span class="note">base call, no SSID</span></td></tr>
<tr><td>Subtitle</td><td><input type="text" name="SUBTITLE" maxlength="40" placeholder="QTH, Portable, no screen..." value="<?= h($st['SUBTITLE'] ?? '') ?>"></td></tr>
<tr><td>Winlink password</td><td><input type="password" name="WLPASS" placeholder="<?= !empty($st['WLPASS_SET']) ? '(unchanged)' : '' ?>">
  <span class="note"><a href="https://www.winlink.org/user" target="winlink">Create account</a></span></td></tr>
<tr><td>APRS password</td><td><input type="text" name="APRSPASS" value="<?= h($st['APRSPASS'] ?? '') ?>">
  <span class="note"><a href="https://n5dux.com/ham/aprs-passcode/" target="aprspass">Generate</a></span></td></tr>
<tr><td>Grid square</td><td><input type="text" name="GRID" value="<?= h($st['GRID'] ?? '') ?>">
  <span class="note"><a href="https://www.levinecentral.com/ham/grid_square.php" target="grid">Find</a></span></td></tr>
<tr><td>Latitude</td><td><input type="text" name="LAT" value="<?= h($st['LAT'] ?? '') ?>">
  <span class="note"><a href="https://www.latlong.net" target="gps">Locate</a> (12.3456)</span></td></tr>
<tr><td>Longitude</td><td><input type="text" name="LON" value="<?= h($st['LON'] ?? '') ?>"> <span class="note">(-123.4567)</span></td></tr>
<tr><td>GPS device</td><td><input type="text" name="GPS" value="<?= h($st['GPS'] ?? '') ?>"> <span class="note">ttyACM1, ttyUSB0</span></td></tr>
<tr><td>AX.25 node password</td><td><input type="password" name="NODEPASS" placeholder="<?= !empty($st['NODEPASS_SET']) ? '(unchanged)' : '' ?>"></td></tr>
<tr><td>Default mode</td><td><select name="DEFAULTMODE">
<?php foreach ($MODES as $k => $label): ?>
  <option value="<?= h($k) ?>" <?= ($st['DEFAULTMODE'] ?? 'standby') === $k ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?></select> <span class="note">mode started at boot</span></td></tr>
<tr><td>Screen type</td><td><select name="DISPLAYTYPE">
<?php foreach ($DISPLAYS as $k => $label): ?>
  <option value="<?= h($k) ?>" <?= ($st['DISPLAYTYPE'] ?? '') === $k ? 'selected' : '' ?>><?= h($label) ?></option>
<?php endforeach; ?></select></td></tr>
<?php $vncMode = !empty($st['VNCSIZE']) ? 'custom' : (!empty($st['BIGVNC']) ? 'large' : 'mobile'); ?>
<tr><td>VNC display</td><td>
  <select name="VNCMODE" id="vncmode" onchange="document.getElementById('vncsize').style.display = this.value === 'custom' ? '' : 'none'">
    <option value="mobile" <?= $vncMode === 'mobile' ? 'selected' : '' ?>>Mobile Display (1024x768)</option>
    <option value="large"  <?= $vncMode === 'large'  ? 'selected' : '' ?>>Large Display (1280x1024)</option>
    <option value="custom" <?= $vncMode === 'custom' ? 'selected' : '' ?>>Custom Resolution</option>
  </select>
  <select name="VNCSIZE" id="vncsize" style="<?= $vncMode === 'custom' ? '' : 'display:none' ?>">
<?php foreach ($VNC_SIZES as $sz): ?>
    <option value="<?= h($sz) ?>" <?= ($st['VNCSIZE'] ?? '1920x1080') === $sz ? 'selected' : '' ?>><?= h($sz) ?></option>
<?php endforeach; ?>
  </select>
  <div class="note">Desktop size of the VNC apps (WSJT-X, JS8Call, FLDigi, SSTV). Takes effect the next time one
  starts. Bigger sizes need more CPU: keep Mobile on a Pi Zero 2 W.</div></td></tr>
<tr><td>App Persistence</td><td><label><input type="checkbox" name="APPPERSIST" <?= !empty($st['APPPERSIST']) ? 'checked' : '' ?>>
  Save Pat mail to the SD card as it changes</label>
  <div class="note">DigiPi keeps Pat's mailbox in memory: mail received, sent or written since the last Save
  Configuration is lost when it restarts or loses power. With this on, this user's mailbox is copied to the SD
  card a few seconds after anything is received, sent, written (drafts and outbox) or deleted, when Pat is
  switched off, and when DigiPi shuts down or restarts.</div></td></tr>
<?php if (file_exists('/usr/local/bin/xara')): ?>
<tr><td>VARA full speed</td><td><label><input type="checkbox" name="XARAREGISTERED" <?= ($st['XARAREGISTERED'] ?? '') === 'yes' ? 'checked' : '' ?>> I have a VARA registration</label></td></tr>
<?php else: ?>
<input type="hidden" name="XARAREGISTERED" value="<?= ($st['XARAREGISTERED'] ?? '') === 'yes' ? 'on' : '' ?>" <?= ($st['XARAREGISTERED'] ?? '') === 'yes' ? '' : 'disabled' ?>>
<?php endif; ?>
</table>
<p class="note">Passwords may use letters, digits and . _ + = ! # % ^ * ~ : , ? -</p>
<?php if ($st['id'] === $state['active_user']): ?>
  <p class="note">This is the user profile in use: saving rebuilds the configuration now.</p>
<?php endif; ?>
<button type="submit">Save</button> <?php if ($stationSet): ?><a href="nozzle-radio.php">Cancel</a><?php endif; ?>
</form>
<?php if ($st['id'] !== $state['active_user']): ?>
<form method="post" action="nozzle-radio.php" onsubmit="return confirm('Delete this user profile?')" style="margin-top:8px">
  <input type="hidden" name="action" value="user-delete"><input type="hidden" name="id" value="<?= h($st['id']) ?>">
  <button type="submit">Delete profile</button>
</form>
<?php endif; ?>
</fieldset>

<?php else: /* --------------------------------------------------------- main view */ ?>
<fieldset><legend>User</legend>
<?php foreach ($state['users'] as $u): $isActive = $u['id'] === $state['active_user']; ?>
  <div class="prof <?= $isActive ? 'active' : '' ?>">
    <div class="info">
      <strong><?= h($u['CALL']) ?></strong><?= $u['SUBTITLE'] !== '' ? ' &ndash; ' . h($u['SUBTITLE']) : '' ?><?= $isActive ? ' (in use)' : '' ?><br>
      <span class="sub"><?= h(user_summary($u)) ?></span>
    </div>
    <?php if (!$isActive): ?>
      <form method="post" action="nozzle-radio.php" style="margin:0 6px">
        <input type="hidden" name="action" value="user-use"><input type="hidden" name="id" value="<?= h($u['id']) ?>">
        <button type="submit">Use</button>
      </form>
    <?php endif; ?>
    <a href="?user=<?= urlencode($u['id']) ?>">Edit</a>
  </div>
<?php endforeach; ?>
<form method="post" action="nozzle-radio.php" style="margin-top:10px">
  <input type="hidden" name="action" value="user-new">
  <input type="text" name="call" maxlength="8" placeholder="Callsign" style="width:60%">
  <button type="submit">New profile</button>
  <div class="note">Starts as a copy of the user profile in use.</div>
</form>
</fieldset>

<fieldset><legend>Radio</legend>
<?php foreach ($state['profiles'] as $p): $isActive = $p['id'] === $state['active']; ?>
  <div class="prof <?= $isActive ? 'active' : '' ?>">
    <div class="info">
      <strong><?= h($p['NAME']) ?></strong><?= $isActive ? ' (in use)' : '' ?><br>
      <span class="sub"><?= h(summary($p)) ?></span>
      <?php if (!empty($p['NOTES'])): ?><br><span class="note"><?= h($p['NOTES']) ?></span><?php endif; ?>
    </div>
    <?php if (!$isActive): ?>
      <form method="post" action="nozzle-radio.php" style="margin:0 6px">
        <input type="hidden" name="action" value="use"><input type="hidden" name="id" value="<?= h($p['id']) ?>">
        <button type="submit">Use</button>
      </form>
    <?php endif; ?>
    <a href="?edit=<?= urlencode($p['id']) ?>">Edit</a>
  </div>
<?php endforeach; ?>
<form method="post" action="nozzle-radio.php" style="margin-top:10px">
  <input type="hidden" name="action" value="new">
  <input type="text" name="name" maxlength="40" placeholder="New radio name" style="width:60%">
  <button type="submit">New profile</button>
  <div class="note">Starts as a copy of the radio in use.</div>
  <div class="warn" style="margin-top:6px">WSJT-X, JS8Call and FLDigi don't start rigctld: they're set to reach
  the radio through it (Hamlib NET rigctl, 127.0.0.1:4532), so start rigctld on the main screen first. To set them up
  another way, change the app's own settings, then press <em>Save Configuration</em> on the main screen so it's kept with this radio.</div>
</form>
</fieldset>

<fieldset><legend>Mixer levels</legend>
  <p class="sub">Set levels in <a href="alsa.php" target="audio">Audio</a>, then save them here. Each radio keeps its own
  levels: they're put back at boot, when the radio's sound card is plugged in or turned on, and when you switch to
  this radio. Until you save, the levels last only until the next reboot.</p>
  <p class="sub">App settings (WSJT-X, JS8Call, FLDigi, flrig) are separate: <em>Save Configuration</em> on the main
  screen stores those with the radio in use.</p>
  <form method="post" action="nozzle-radio.php"><input type="hidden" name="action" value="levels-save">
  <button type="submit">Save mixer levels for <?= h($active['NAME'] ?? 'this radio') ?></button></form>
</fieldset>
<?php endif; ?>

<fieldset><legend>Plugged in now</legend>
<div class="sub">Sound cards</div><ul>
<?php
  $cards = @file('/proc/asound/cards') ?: [];
  $n = 0;
  foreach ($cards as $line)
    if (preg_match('/^\s*\d+\s+\[(\S+)\s*\]:\s*(.*?)\s*-\s*(.*)$/', $line, $m)) { echo '<li>' . h($m[1] . ': ' . $m[3]) . '</li>'; $n++; }
  if (!$n) echo '<li>none</li>';
?></ul>
<div class="sub">Serial and PTT devices</div><ul>
<?php
  $seen = [];
  foreach (glob('/dev/serial/by-id/*') ?: [] as $link) {
    $dev = basename(readlink($link)); $seen[$dev] = true;
    echo '<li>' . h(basename($link)) . ' (' . h($dev) . ')</li>';
  }
  foreach (array_merge(glob('/dev/ttyUSB*') ?: [], glob('/dev/ttyACM*') ?: [], glob('/dev/hidraw*') ?: []) as $d)
    if (!isset($seen[basename($d)])) echo '<li>' . h(basename($d)) . '</li>';
  if (!$seen && !glob('/dev/hidraw*') && !glob('/dev/ttyUSB*') && !glob('/dev/ttyACM*')) echo '<li>none</li>';
?></ul>
</fieldset>
</div>
</body></html>
