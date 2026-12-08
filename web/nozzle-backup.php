<?php
// NozzleMods: back up user and radio profiles to a file, and restore them from one.
// nozzle-radio (run as root) builds the backup, checks an uploaded one, and imports what the user picks:
//   backup -> /tmp/nozzle-backup-*.tar.gz, sent here and deleted
//   upload -> /tmp/nozzle-upload-<token>.tar.gz, sent by the browser in pieces under 64 KB (lighttpd keeps
//             bigger request bodies in /var/cache/lighttpd/uploads, which is on DigiPi's read-only root)
//   restore-stage <token> -> /tmp/nozzle-restore-<token>/, listed by restore-list, imported by restore-apply
require __DIR__ . '/nozzle-radio-common.php';

const UPLOAD_MAX = 64 * 1024 * 1024;   // same limit as nozzle-radio's unpacker

function json_out($a) { header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($a); exit; }
function token_ok($t) { return is_string($t) && preg_match('/^[a-f0-9]{24}$/', $t); }
// nozzle-radio's error lines ("ERROR: ..."), else everything it printed
function nr_error($out) {
  preg_match_all('/^ERROR: (.*)$/m', $out, $m);
  return $m[1] ? implode("\n", $m[1]) : trim($out);
}
// messages in a callsign's Pat mailbox (live copy in /run, else the SD card one)
function mail_count($call) {
  foreach (["/run/.local/share/pat/mailbox/$call", "/home/pi/local/share/pat/mailbox/$call"] as $d)
    if (is_dir($d)) return count(glob("$d/{in,out,sent,archive}/*", GLOB_BRACE) ?: []);
  return 0;
}

// ---------------------------------------------------------------- upload, piece by piece (JSON API)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['upload'])) {
  $step = $_GET['upload'];
  if ($step === 'start') {
    $t = bin2hex(random_bytes(12));
    $f = "/tmp/nozzle-upload-$t.tar.gz";
    if (@file_put_contents($f, '') === false) json_out(['error' => "Couldn't start the upload"]);
    chmod($f, 0600);
    json_out(['token' => $t]);
  }
  $t = $_GET['token'] ?? '';
  if (!token_ok($t)) json_out(['error' => 'Bad upload token']);
  $f = "/tmp/nozzle-upload-$t.tar.gz";
  if ($step === 'chunk') {
    clearstatcache();
    if (!is_file($f) || is_link($f)) json_out(['error' => 'This upload has expired: start again']);
    $off = (int)($_GET['offset'] ?? -1);
    if ($off !== filesize($f)) json_out(['error' => 'Upload out of step: start again']);
    $data = file_get_contents('php://input');
    if ($off + strlen($data) > UPLOAD_MAX) { @unlink($f); json_out(['error' => 'The file is too large for a profile backup']); }
    file_put_contents($f, $data, FILE_APPEND);
    json_out(['size' => $off + strlen($data)]);
  }
  if ($step === 'done') {
    $out = nr(['restore-stage', $t], $ok);
    json_out($ok ? ['ok' => true] : ['error' => nr_error($out)]);
  }
  json_out(['error' => 'Unknown upload step']);
}

// ---------------------------------------------------------------- actions
$msg = ''; $ok = true; $done = false; $setupDone = false;
$localized = file_exists('/var/cache/digipi/localized.txt');
$token = $_GET['restore'] ?? '';
if (!token_ok($token)) $token = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $act = $_POST['action'] ?? '';
  if ($act === 'backup') {
    $args = ['backup'];
    $users = array_map('strval', (array)($_POST['users'] ?? []));
    foreach ($users as $id) array_push($args, '--user', $id);
    foreach ((array)($_POST['mail'] ?? []) as $id) if (in_array($id, $users, true)) array_push($args, '--mail', (string)$id);
    foreach ((array)($_POST['radios'] ?? []) as $id) array_push($args, '--radio', (string)$id);
    if (!empty($_POST['wlpass'])) $args[] = '--wlpass';
    $out = nr($args, $ok);
    $lines = preg_split('/\n/', trim($out));
    $path = end($lines);
    if (!$ok || !preg_match('#^/tmp/nozzle-backup-[A-Za-z0-9]{6}\.tar\.gz$#', $path) || !is_file($path)) {
      http_response_code(400);
      json_out(['error' => nr_error($out) ?: 'The backup failed']);
    }
    $name = 'digipi-profiles-' . date('Y-m-d-Hi') . '.tar.gz';
    header('Content-Type: application/gzip');
    header('Content-Length: ' . filesize($path));
    // the page's own fetch() reads the file itself: an "attachment" reply would be taken over as a download
    if (!empty($_POST['js'])) header('X-Backup-Name: ' . $name);
    else header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    readfile($path);
    @unlink($path);
    exit;
  }
  // after restoring onto a DigiPi that wasn't set up yet: restart, like DigiPi's Initialize asks for
  if ($act === 'restart') {
    shell_exec('sudo /sbin/shutdown -r 0');
    $msg = 'DigiPi is restarting. Open the main screen again in a minute or two.'; $done = true;
  }
  $pt = $_POST['token'] ?? '';
  if (token_ok($pt)) {
    if ($act === 'cancel') {
      nr(['restore-cancel', $pt]);
      header('Location: nozzle-backup.php'); exit;
    }
    if ($act === 'import') {
      $args = ['restore-apply', $pt];
      // a name already used here: dup = overwrite (replace the profile here) or skip (leave it, import nothing)
      foreach ((array)($_POST['u'] ?? []) as $id => $r) {
        if (empty($r['pick']) || ($r['dup'] ?? '') === 'skip') continue;
        array_push($args, '--user', (string)$id, ($r['dup'] ?? '') === 'overwrite' ? 'overwrite' : 'new',
                   !empty($r['mail']) ? '1' : '0', trim((string)($r['name'] ?? '')));
      }
      foreach ((array)($_POST['r'] ?? []) as $id => $r) {
        if (empty($r['pick']) || ($r['dup'] ?? '') === 'skip') continue;
        array_push($args, '--radio', (string)$id, ($r['dup'] ?? '') === 'overwrite' ? 'overwrite' : 'new', trim((string)($r['name'] ?? '')));
      }
      // profiles to use afterwards: only ones actually being imported
      foreach (['useu' => ['--user', '--use-user'], 'user' => ['--radio', '--use-radio']] as $f => [$opt, $use]) {
        $want = (string)($_POST[$f] ?? '');
        if ($want === '') continue;
        for ($i = 2; $i < count($args) - 1; $i++) if ($args[$i] === $opt && $args[$i + 1] === $want) { array_push($args, $use, $want); break; }
      }
      $wasLocalized = $localized;
      $out = nr($args, $ok);
      if ($ok) { $msg = trim($out); $done = true; $token = ''; $setupDone = !$wasLocalized && file_exists('/var/cache/digipi/localized.txt'); }
      else     { $msg = nr_error($out); $token = $pt; }
    }
  }
}

$state = json_decode(nr(['json']), true) ?: ['profiles' => [], 'users' => [], 'active' => '', 'active_user' => ''];
$running = $state['running_modes'] ?? [];
$staged = null;
if ($token !== '' && !$done) {
  $out = nr(['restore-list', $token], $lok);
  $staged = $lok ? json_decode($out, true) : null;
  if (!$staged) { $msg = nr_error($out) ?: 'This restore has expired: upload the backup again.'; $ok = false; $token = ''; }
}
// names already on this DigiPi (user: callsign + subtitle; radio: name), for the duplicate check
$haveUsers = []; foreach ($state['users'] as $u) $haveUsers[strtolower(trim(($u['CALL'] ?? '') . "\t" . ($u['SUBTITLE'] ?? '')))] = $u['id'];
$haveRadios = []; foreach ($state['profiles'] as $p) $haveRadios[strtolower(trim($p['NAME'] ?? ''))] = $p['id'];
$STATE_LABELS = ['home/pi/config/WSJT-X.ini' => 'WSJT-X', 'home/pi/config/JS8Call.ini' => 'JS8Call',
                 'home/pi/fldigi/fldigi_def.xml' => 'FLDigi', 'home/pi/flrig' => 'flrig', 'var/lib/alsa/asound.state' => 'mixer levels'];
?>
<?php include 'header.php' ?>
<style>
  .nb        { width: 400px; font-size: 0.95em; }
  .nb fieldset { border: 1px solid #ccc; margin: 12px 0; padding: 6px 10px; }
  .nb legend { font-weight: bold; }
  .nb .item  { border-bottom: 1px solid #ddd; padding: 8px 4px; }
  .nb .item:last-of-type { border-bottom: 0; }
  .nb .item.off { opacity: 0.55; }
  .nb .sub   { color: #555; font-size: 0.9em; margin-top: 6px; }
  .nb .note  { color: #777; font-size: 0.85em; }
  .nb .opt   { margin: 4px 0 0 24px; font-size: 0.9em; }
  .nb .msg   { background: #f4f4f4; border-left: 4px solid #6a6; padding: 6px; white-space: pre-wrap; font-size: 0.85em; }
  .nb .msg.err { border-left-color: #c33; }
  .nb .warn  { background: #fff4d6; padding: 6px; border-left: 4px solid #e0a800; margin: 8px 0; }
  .nb .bad   { color: #b00; font-size: 0.85em; }
  .nb input[type=text] { width: 100%; box-sizing: border-box; }
  .nb input.dup  { border: 2px solid #c33; background: #fdeaea; }
  .nb input.over { border: 2px solid #e0a800; background: #fff8e1; }
  .nb .dupmsg { display: none; font-size: 0.85em; margin-top: 3px; color: #b00; }
  .nb .dupmsg.show { display: block; }
  .nb .dupmsg.over { color: #8a6d00; }
  #nb-busy { display: none; position: fixed; inset: 0; background: rgba(255,255,255,0.92); z-index: 10; }
  #nb-busy div { width: 320px; margin: 120px 0 0 40px; font-family: sans-serif; }
  #nb-busy progress { width: 100%; height: 18px; }
</style>
<div class="nb">
<h3>Backup and restore</h3>
<p class="sub">Save your user and radio profiles to a file, or bring them back from one. Nothing on
DigiPi changes until you press Import. <a href="nozzle-radio.php">Back to Profiles</a></p>

<?php if ($msg !== ''): ?>
  <div class="msg <?= $ok ? '' : 'err' ?>"><?= h($msg) ?></div>
<?php endif; ?>
<?php if ($setupDone): ?>
  <div class="warn">DigiPi is now set up with the restored profiles. Restart it for every setting to take effect.</div>
  <form method="post" action="nozzle-backup.php"><input type="hidden" name="action" value="restart">
  <p><button type="submit">Restart DigiPi</button></p></form>
<?php endif; ?>
<?php if ($done): ?>
  <p><a href="nozzle-radio.php">Back to Profiles</a> &middot; <a href="/">Main screen</a></p>
<?php endif; ?>

<?php if ($staged): /* ------------------------------------------------ review an uploaded backup */
  $man = $staged['manifest'] ?? [];
  $wl = !empty($man['wlpass']);
?>
<fieldset><legend>Restore</legend>
<div class="note">Backup from <?= h($man['created'] ?? 'unknown date') ?><?= !empty($man['digipi']) ? ' (DigiPi ' . h($man['digipi']) . ')' : '' ?>.
Tick what to import. A name that's already used here is marked: change it, pick Overwrite to replace
the profile on this DigiPi, or Skip to leave it as it is.</div>
<?php if ($running): ?>
  <div class="warn">Running now: <strong><?= h(implode(', ', $running)) ?></strong>. To overwrite a profile in use,
  stop it on the main screen first.</div>
<?php endif; ?>
<form method="post" action="nozzle-backup.php?restore=<?= h($token) ?>" id="nb-import">
<input type="hidden" name="action" value="import"><input type="hidden" name="token" value="<?= h($token) ?>">

<?php if ($staged['users']): ?>
<div class="sub"><strong>User profiles</strong></div>
<?php foreach ($staged['users'] as $u): $v = $u['vals']; $id = $u['id']; $bad = $u['error'] !== '';
  $call = strtoupper($v['CALL'] ?? ''); $mc = $staged['mail'][$call] ?? 0; ?>
  <div class="item <?= $bad ? 'off' : '' ?>">
    <label><input type="checkbox" name="u[<?= h($id) ?>][pick]" value="1" class="nb-pick" <?= $bad ? 'disabled' : 'checked' ?>>
      <strong><?= h($call) ?></strong></label>
    <?php if ($bad): ?>
      <div class="bad">Can't be imported: <?= h($u['error']) ?></div>
    <?php else: ?>
      <div class="sub">Name (subtitle)</div>
      <input type="text" maxlength="40" name="u[<?= h($id) ?>][name]" value="<?= h($v['SUBTITLE'] ?? '') ?>"
             class="nb-name" data-kind="u" data-prefix="<?= h(strtolower($call)) ?>">
      <div class="dupmsg"><span class="nb-dupt"></span>
        <span class="nb-overl"><label><input type="radio" name="u[<?= h($id) ?>][dup]" value="overwrite" class="nb-over"> Overwrite</label>
        <label><input type="radio" name="u[<?= h($id) ?>][dup]" value="skip" class="nb-skip"> Skip</label></span></div>
      <div class="note"><?= h(user_summary($v)) ?></div>
      <div class="note">Winlink password: <?= !empty($v['WLPASS_SET']) ? 'included'
        : 'not in this backup (overwriting keeps the one on this DigiPi; a new profile needs it entered again)' ?></div>
      <?php if ($mc): ?>
        <div class="opt"><label><input type="checkbox" name="u[<?= h($id) ?>][mail]" value="1" checked>
          Winlink mail: <?= (int)$mc ?> message<?= $mc == 1 ? '' : 's' ?></label>
          <div class="note">Added to <?= h($call) ?>'s mailbox; mail already here is kept.</div></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
<?php endforeach; endif; ?>

<?php if ($staged['radios']): ?>
<div class="sub"><strong>Radio profiles</strong></div>
<?php foreach ($staged['radios'] as $r): $v = $r['vals']; $id = $r['id']; $bad = $r['error'] !== ''; ?>
  <div class="item <?= $bad ? 'off' : '' ?>">
    <label><input type="checkbox" name="r[<?= h($id) ?>][pick]" value="1" class="nb-pick" <?= $bad ? 'disabled' : 'checked' ?>>
      <strong><?= h($v['NAME'] ?? $id) ?></strong></label>
    <?php if ($bad): ?>
      <div class="bad">Can't be imported: <?= h($r['error']) ?></div>
    <?php else: ?>
      <div class="sub">Name</div>
      <input type="text" maxlength="40" name="r[<?= h($id) ?>][name]" value="<?= h($v['NAME'] ?? '') ?>" class="nb-name" data-kind="r">
      <div class="dupmsg"><span class="nb-dupt"></span>
        <span class="nb-overl"><label><input type="radio" name="r[<?= h($id) ?>][dup]" value="overwrite" class="nb-over"> Overwrite</label>
        <label><input type="radio" name="r[<?= h($id) ?>][dup]" value="skip" class="nb-skip"> Skip</label></span></div>
      <div class="note"><?= h(summary($v)) ?></div>
      <?php $apps = array_values(array_filter(array_map(fn($s) => $STATE_LABELS[$s] ?? null, $r['state'] ?? []))); ?>
      <div class="note">Saved settings: <?= $apps ? h(implode(', ', $apps)) : 'none' ?></div>
    <?php endif; ?>
  </div>
<?php endforeach; endif; ?>

<div class="sub"><strong>Use after importing</strong></div>
<?php if (!$localized): ?>
  <div class="warn">This DigiPi hasn't been set up yet. Pick the user and radio profile to use, and Import sets
  DigiPi up with them instead of Initialize.</div>
<?php endif; ?>
<?php $firstOk = function ($list) { foreach ($list as $x) if ($x['error'] === '') return $x['id']; return ''; }; ?>
<?php foreach (['useu' => ['User', 'users', 'u'], 'user' => ['Radio', 'radios', 'r']] as $f => [$label, $list, $kind]):
  $def = $localized ? '' : $firstOk($staged[$list]); ?>
  <div class="opt"><?= $label ?>: <select name="<?= $f ?>" class="nb-use" data-kind="<?= $kind ?>">
    <option value=""><?= $localized ? 'keep the one in use now' : 'none (set up later)' ?></option>
    <?php foreach ($staged[$list] as $x): if ($x['error'] !== '') continue; $v = $x['vals'];
      $txt = $kind === 'u' ? strtoupper($v['CALL'] ?? '') . (($v['SUBTITLE'] ?? '') !== '' ? ' (' . $v['SUBTITLE'] . ')' : '') : ($v['NAME'] ?? $x['id']); ?>
      <option value="<?= h($x['id']) ?>" <?= $x['id'] === $def ? 'selected' : '' ?>><?= h($txt) ?></option>
    <?php endforeach; ?>
  </select></div>
<?php endforeach; ?>
<div class="note">Picking one switches DigiPi to it after the import, like on the Profiles page (stop the running mode first).</div>

<p><button type="submit" id="nb-go">Import</button>
   <button type="submit" name="action" value="cancel" formnovalidate onclick="nbCancel=true">Cancel</button></p>
</form>
</fieldset>
<script>
var NB_HAVE = <?= json_encode(['u' => (object)$haveUsers, 'r' => (object)$haveRadios], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
var NB_ACTIVE = <?= json_encode(['u' => $state['active_user'] ?? '', 'r' => $state['active'] ?? ''], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
var nbCancel = false;
function nbKey(inp) {
  var n = inp.value.trim().toLowerCase();
  return inp.dataset.kind === 'u' ? (inp.dataset.prefix + '\t' + n).trim() : n;
}
function nbCheck() {
  var names = document.querySelectorAll('.nb-name'), seen = {}, blocked = false;
  names.forEach(function (inp) {
    var item = inp.closest('.item'), pick = item.querySelector('.nb-pick'), skip = item.querySelector('.nb-skip');
    if (pick.checked && !skip.checked) { var k = inp.dataset.kind + ':' + nbKey(inp); seen[k] = (seen[k] || 0) + 1; }
  });
  names.forEach(function (inp) {
    var item = inp.closest('.item'), pick = item.querySelector('.nb-pick'), msg = item.querySelector('.dupmsg'),
        over = item.querySelector('.nb-over'), skip = item.querySelector('.nb-skip'),
        overl = item.querySelector('.nb-overl'), txt = item.querySelector('.nb-dupt');
    var kind = inp.dataset.kind, key = nbKey(inp), have = NB_HAVE[kind][key];
    if (have === undefined) { over.checked = false; skip.checked = false; }   // renamed: nothing to choose
    var twice = pick.checked && !skip.checked && seen[kind + ':' + key] > 1;
    var empty = kind === 'r' && inp.value.trim() === '';
    inp.classList.remove('dup', 'over'); msg.classList.remove('show', 'over');
    item.classList.toggle('off', !pick.checked || skip.checked);
    if (!pick.checked) return;
    if (empty) {
      txt.textContent = 'Enter a name.'; overl.style.display = 'none'; msg.classList.add('show'); inp.classList.add('dup'); blocked = true;
    } else if (twice) {
      txt.textContent = 'Two profiles in this import have this name. '; overl.style.display = 'none';
      msg.classList.add('show'); inp.classList.add('dup'); blocked = true;
    } else if (have !== undefined) {
      overl.style.display = '';
      msg.classList.add('show');
      if (skip.checked) {
        txt.textContent = 'Skipped: the profile on this DigiPi stays as it is. ';
      } else if (over.checked) {
        txt.textContent = 'Will replace the profile on this DigiPi' +
          (have === NB_ACTIVE[kind] ? ' (in use: DigiPi is set up again after importing). ' : '. ');
        msg.classList.add('over'); inp.classList.add('over');
      } else {
        txt.textContent = (kind === 'u' ? 'A user profile' : 'A radio profile') + ' with this name already exists. Change the name, or pick: ';
        inp.classList.add('dup'); blocked = true;
      }
    }
  });
  document.querySelectorAll('.nb-use').forEach(function (sel) {
    Array.prototype.forEach.call(sel.options, function (o) {
      if (!o.value) return;
      var pick = document.querySelector('input[name="' + sel.dataset.kind + '[' + o.value + '][pick]"]');
      var sk = pick && pick.closest('.item').querySelector('.nb-skip');
      o.disabled = !pick || !pick.checked || !!(sk && sk.checked);
      if (o.disabled && o.selected) sel.value = '';
    });
  });
  var any = false;
  document.querySelectorAll('.nb-pick:checked').forEach(function (p) {
    var sk = p.closest('.item').querySelector('.nb-skip');
    if (!sk || !sk.checked) any = true;
  });
  document.getElementById('nb-go').disabled = blocked || !any;
}
document.querySelectorAll('.nb-name').forEach(function (e) { e.addEventListener('input', nbCheck); });
document.querySelectorAll('.nb-pick, .nb-over, .nb-skip').forEach(function (e) { e.addEventListener('change', nbCheck); });
document.getElementById('nb-import').addEventListener('submit', function (e) {
  if (nbCancel) return;
  nbBusy('Importing...', 'Setting up the profiles you picked.', -1);
});
nbCheck();
</script>

<?php elseif (!$done): /* ------------------------------------------------ backup + upload */ ?>
<fieldset><legend>Back up</legend>
<form method="post" action="nozzle-backup.php" id="nb-backup">
<input type="hidden" name="action" value="backup">
<div class="sub"><strong>User profiles</strong></div>
<?php foreach ($state['users'] as $u): $call = strtoupper($u['CALL'] ?? ''); $mc = mail_count($call); ?>
  <div class="item">
    <label><input type="checkbox" name="users[]" value="<?= h($u['id']) ?>" class="nb-user" checked>
      <strong><?= h($call) ?></strong><?= ($u['SUBTITLE'] ?? '') !== '' ? ' &ndash; ' . h($u['SUBTITLE']) : '' ?></label>
    <div class="opt"><label><input type="checkbox" name="mail[]" value="<?= h($u['id']) ?>" class="nb-mail" <?= $mc ? 'checked' : 'disabled' ?>>
      Winlink mail (<?= $mc ? (int)$mc . ' message' . ($mc == 1 ? '' : 's') : 'none' ?>)</label></div>
  </div>
<?php endforeach; ?>
<div class="sub"><strong>Radio profiles</strong></div>
<?php foreach ($state['profiles'] as $p): ?>
  <div class="item">
    <label><input type="checkbox" name="radios[]" value="<?= h($p['id']) ?>" checked> <strong><?= h($p['NAME']) ?></strong></label>
    <div class="note"><?= h(summary($p)) ?><?= !empty($p['has_state']) ? '; app settings and mixer levels saved' : '' ?></div>
  </div>
<?php endforeach; ?>
<div class="warn"><label><input type="checkbox" name="wlpass" value="1"> <strong>Include Winlink password</strong></label>
  <div class="note">Caution: it's stored in plain text in the backup file, so anyone who gets the file can read it.
  Without it, restoring keeps the password already on the DigiPi, or you enter it again.</div></div>
<div class="note">App settings (WSJT-X, JS8Call, FLDigi, flrig) are the ones stored with Save Configuration.</div>
<p><button type="submit">Download backup</button></p>
</form>
</fieldset>

<fieldset><legend>Restore</legend>
<form id="nb-upload">
<input type="file" id="nb-file" accept=".gz,.tgz,application/gzip,application/x-gzip">
<p><button type="submit">Upload backup</button></p>
</form>
<div class="note">Pick a backup made on this page. You'll see what's in it and choose what to import next.</div>
</fieldset>
<script>
// a user's Winlink mail can only go with that user
document.querySelectorAll('.nb-user').forEach(function (u) {
  u.addEventListener('change', function () {
    var m = u.closest('.item').querySelector('.nb-mail');
    if (!m || m.dataset.none) return;
    m.disabled = !u.checked; m.checked = u.checked;
  });
});
document.querySelectorAll('.nb-mail:disabled').forEach(function (m) { m.dataset.none = 1; });

document.getElementById('nb-backup').addEventListener('submit', async function (e) {
  if (!window.fetch || !window.ReadableStream) return;    // old browser: plain form download
  e.preventDefault();
  var f = e.target;
  if (!f.querySelector('input[name="users[]"]:checked, input[name="radios[]"]:checked')) { alert('Pick at least one profile.'); return; }
  nbBusy('Preparing your backup...', 'Download will start shortly.', -1);
  try {
    var fd = new FormData(f); fd.append('js', '1');
    var r = await fetch('nozzle-backup.php', { method: 'POST', body: fd });
    if (!r.ok || (r.headers.get('Content-Type') || '').indexOf('json') >= 0) {
      var j = await r.json().catch(function () { return {}; });
      throw new Error(j.error || 'The backup failed.');
    }
    var total = +r.headers.get('Content-Length') || 0, got = 0, parts = [], rd = r.body.getReader();
    nbBusy('Downloading backup...', 'Download will start shortly.', 0);
    for (;;) {
      var c = await rd.read();
      if (c.done) break;
      parts.push(c.value); got += c.value.length;
      nbProgress(got, total);
    }
    var name = r.headers.get('X-Backup-Name') || 'digipi-profiles.tar.gz';
    var a = document.createElement('a');
    a.href = URL.createObjectURL(new Blob(parts, { type: 'application/gzip' }));
    a.download = name; document.body.appendChild(a); a.click();
    setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 2000);
    nbBusy('Backup ready', name + ' (' + Math.ceil(got / 1024) + ' KB). Keep it somewhere safe.', 1);
    setTimeout(nbIdle, 3500);
  } catch (err) { nbFail(err.message); }
});

document.getElementById('nb-upload').addEventListener('submit', async function (e) {
  e.preventDefault();
  var file = document.getElementById('nb-file').files[0];
  if (!file) { alert('Pick a backup file first.'); return; }
  if (file.size > <?= UPLOAD_MAX ?>) { alert('That file is too large for a profile backup.'); return; }
  async function post(q, body) {
    var r = await fetch('nozzle-backup.php?' + q, { method: 'POST', body: body || '',
      headers: { 'Content-Type': 'application/octet-stream' } });
    var j = await r.json().catch(function () { return { error: 'DigiPi didn\'t answer (' + r.status + ')' }; });
    if (j.error) throw new Error(j.error);
    return j;
  }
  try {
    nbBusy('Uploading backup...', file.name, 0);
    var t = (await post('upload=start')).token, CH = 60 * 1024;   // pieces under lighttpd's 64 KB in-memory limit
    for (var off = 0; off < file.size; off += CH) {
      await post('upload=chunk&token=' + t + '&offset=' + off, file.slice(off, off + CH));
      nbProgress(Math.min(off + CH, file.size), file.size);
    }
    nbBusy('Checking the backup...', file.name, -1);
    await post('upload=done&token=' + t);
    location.href = 'nozzle-backup.php?restore=' + t;
  } catch (err) { nbFail(err.message); }
});
</script>
<?php endif; ?>
</div>

<div id="nb-busy"><div>
  <h3 id="nb-busy-t"></h3>
  <p id="nb-busy-m"></p>
  <progress id="nb-busy-p" max="1"></progress>
  <p class="note" id="nb-busy-n"></p>
  <p><button type="button" id="nb-busy-x" onclick="nbIdle()" style="display:none">Close</button></p>
</div></div>
<script>
// progress screen: v < 0 = busy without a known size
function nbBusy(title, text, v) {
  document.getElementById('nb-busy').style.display = 'block';
  document.getElementById('nb-busy-t').textContent = title;
  document.getElementById('nb-busy-m').textContent = text;
  document.getElementById('nb-busy-n').textContent = '';
  document.getElementById('nb-busy-x').style.display = 'none';
  var p = document.getElementById('nb-busy-p');
  if (v < 0) p.removeAttribute('value'); else p.value = v;
}
function nbProgress(got, total) {
  var p = document.getElementById('nb-busy-p');
  if (total) { p.value = got / total; document.getElementById('nb-busy-n').textContent = Math.round(100 * got / total) + '%'; }
  else document.getElementById('nb-busy-n').textContent = Math.ceil(got / 1024) + ' KB';
}
function nbFail(text) {
  nbBusy('Something went wrong', text, 0);
  document.getElementById('nb-busy-x').style.display = '';
}
function nbIdle() { document.getElementById('nb-busy').style.display = 'none'; }
</script>
</body>
</html>
