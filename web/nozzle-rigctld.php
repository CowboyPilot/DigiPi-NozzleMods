<?php
// NozzleMods: start / stop / restart rigctld from the main screen, then go back to it.
$action = $_POST['rigctld'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($action, ['start', 'stop', 'restart'], true)) {
  shell_exec('sudo systemctl ' . $action . ' rigctld 2>&1');
  if ($action === 'stop') shell_exec('sudo systemctl reset-failed rigctld 2>&1');   // SIGKILL stop isn't a failure
  if ($action !== 'stop') sleep(1);   // let it settle (or fail) before the status is read
}
header('Location: /');
