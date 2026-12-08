<?php
// NozzleMods: "Radio: <name>" row on DigiPi's main screen (included from index.php)
$nr_dir = '/home/pi/NozzleMods/radio';

// nr_value(env file, key): read one value written with bash printf %q
function nr_value($file, $key) {
  foreach (@file($file) ?: [] as $line) {
    if (strpos($line, "$key=") !== 0) continue;
    $raw = trim(substr($line, strlen($key) + 1));
    if ($raw === "''") return '';   // %q writes an empty value as ''
    return (strpos($raw, "$'") === 0) ? '' : preg_replace('/\\\\(.)/', '$1', $raw);
  }
  return '';
}
function nr_active($dir, $marker, $sub, $env) {
  $id = trim(@file_get_contents("$dir/$marker") ?: '');
  return preg_match('/^[a-z0-9-]+$/', $id) ? "$dir/$sub/$id/$env" : '';
}

$nr_uf = nr_active($nr_dir, 'active-user', 'users', 'user.env');
$nr_user = $nr_uf ? nr_value($nr_uf, 'CALL') : '';
$nr_subtitle = $nr_uf ? nr_value($nr_uf, 'SUBTITLE') : '';
if ($nr_subtitle !== '') $nr_user .= " ($nr_subtitle)";
$nr_pf = nr_active($nr_dir, 'active', 'profiles', 'profile.env');
$nr_radio = $nr_pf ? nr_value($nr_pf, 'NAME') : '';

$nr_h = fn($v, $empty) => htmlspecialchars($v !== '' ? $v : $empty);

// extra tool links for the link table (nozzle-mods.js moves them there): AT-D578 control panel while the
// active radio uses the AT-D578 rigctld
$nr_addlinks = '';
if ($nr_pf && in_array('atd578_rigctld', explode(',', nr_value($nr_pf, 'TWEAKS')), true) && file_exists('/usr/local/bin/at578menu'))
  $nr_addlinks .= '<a class="nr-addlink" href="/nozzle-at578.php" target="at578" title="AT-D578 Radio Control"><strong>AT-D578</strong></a>';

// rigctld: state, and the command it runs (program name without its path)
$nr_state = trim(shell_exec('systemctl is-active rigctld 2>/dev/null') ?? '');
// rigctld.service stops with SIGKILL, which systemd records as "failed": that's a normal stop
if ($nr_state === 'failed' && trim(shell_exec('systemctl show -p Result --value rigctld 2>/dev/null') ?? '') === 'signal')
  $nr_state = 'inactive';
$nr_cmd = '';
if ($nr_state === 'active') {
  $nr_pid = trim(shell_exec('systemctl show -p MainPID --value rigctld 2>/dev/null') ?? '');
  if (ctype_digit($nr_pid) && $nr_pid !== '0')
    $nr_cmd = trim(str_replace("\0", ' ', @file_get_contents("/proc/$nr_pid/cmdline") ?: ''));
}
$nr_conf = '';
foreach (@file('/etc/systemd/system/rigctld.service') ?: [] as $nr_line)
  if (strpos($nr_line, 'ExecStart=') === 0) $nr_conf = preg_replace('#^\S*/#', '', trim(substr($nr_line, 10)));
$nr_cmd = $nr_cmd === '' ? $nr_conf : preg_replace('#^\S*/#', '', $nr_cmd);
$nr_stale = $nr_state === 'active' && $nr_conf !== '' && preg_replace('/\s+/', ' ', $nr_cmd) !== preg_replace('/\s+/', ' ', $nr_conf);
$nr_btn = fn($a, $label) => '<button type="submit" name="rigctld" value="' . $a . '" style="font-size:0.8em">' . $label . '</button> ';
if ($nr_state === 'active') {
  $nr_status = '<font color="#228822"><strong>Running:</strong></font>';
  $nr_buttons = $nr_btn('stop', 'Stop') . $nr_btn('restart', 'Restart')
              . '<br><code style="font-size:0.85em">' . htmlspecialchars($nr_cmd) . '</code>';
  if ($nr_stale) $nr_buttons .= '<br><font size="-1" color="#b36b00" title="Configured: ' . htmlspecialchars($nr_conf) . '">(radio profile changed: restart to apply)</font>';
} else {
  $nr_label = ['failed' => 'Failed', 'activating' => 'Starting', 'deactivating' => 'Stopping'][$nr_state] ?? 'Stopped';
  $nr_status = '<font color="' . ($nr_state === 'failed' ? '#cc2222' : '#666666') . '"><strong>' . $nr_label . '</strong></font>';
  $nr_buttons = $nr_btn('start', 'Start');
}
// modes that keep their own rig settings: flag them while they're running
$nr_manual = [];
foreach (['wsjtx' => 'WSJTX', 'js8call' => 'JS8Call', 'fldigi' => 'FLDigi'] as $nr_unit => $nr_label)
  if (trim(shell_exec('systemctl is-active ' . $nr_unit . ' 2>/dev/null') ?? '') === 'active') $nr_manual[] = $nr_label;
$nr_manualline = $nr_manual
  ? '<br><font color="#b36b00" title="' . htmlspecialchars(implode(', ', $nr_manual))
    . ' does not start rigctld. It is set to use it (Hamlib NET rigctl, 127.0.0.1:4532): start rigctld above, or set the radio in the app\'s own settings, then Save Configuration.">'
    . '<strong>Manual Setup Required</strong> (' . htmlspecialchars(implode(', ', $nr_manual)) . ')</font>'
  : '';

$nr_rigline = '<tr class="nr-rigctld"><td colspan=3>'
   . '<form action="/nozzle-rigctld.php" method="post" style="margin:6px 0 0 0">'
   . '<strong>rigctld</strong>: ' . $nr_status . ' ' . $nr_buttons . $nr_manualline . '</form></td></tr>';
// not set up yet (DigiPi's Initialize link shows below): say NozzleMods is installed, and offer to set up
// from a backup instead (nozzle-mods.js puts that link next to Initialize)
if (!file_exists('/var/cache/digipi/localized.txt')) {
  echo '<tr><td colspan=3>'
     . '<div class="nr-profile" style="border: 1px solid #bbb; border-radius: 4px; padding: 6px 8px; margin: 6px 0;">'
     . '<strong>NozzleMods installed.</strong> Set DigiPi up with <strong>Initialize</strong>, or bring your user and radio '
     . 'profiles back from a NozzleMods backup with <strong>Restore from Backup</strong>.'
     . '<a class="nr-restore" href="/nozzle-backup.php" target="radio" title="Set DigiPi up from a NozzleMods profile backup" hidden>'
     . '<font color="#33dd33"><strong>Restore from Backup</strong></font></a>'
     . '</div></td></tr>'
     . '<script src="/nozzle-mods.js"></script>';
  return;
}
echo $nr_rigline
   . '<tr><td colspan=3>'
   . '<div class="nr-profile" style="border: 1px solid #bbb; border-radius: 4px; padding: 6px 8px; margin: 6px 0;">'
   . '<strong>User Profile</strong>: ' . $nr_h($nr_user, 'not set') . '<br>'
   . '<strong>Radio Profile</strong>: ' . $nr_h($nr_radio, 'not set') . '<br>'
   // placeholder: app settings are still stored with the radio profile (see App profiles in the roadmap)
   . '<strong>App Profile</strong>: <font color="#888">saved with the radio profile</font><br>'
   . '<a href="/nozzle-radio.php" target="radio" title="Pick or edit the user and radio profiles">'
   . '<font size="-1">Change profiles</font></a> <font size="-1" color="#888">&middot;</font> '
   . '<a href="/nozzle-backup.php" target="radio" title="Save profiles to a file, or restore them"><font size="-1">Backup / restore</font></a>'
   . ($nr_addlinks !== '' ? '<span hidden>' . $nr_addlinks . '</span>' : '')
   . '</div></td></tr>'
   . '<script src="/nozzle-mods.js"></script>';
