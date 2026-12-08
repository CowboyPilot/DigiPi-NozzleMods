<?php
// NozzleMods: AT-D578 Radio Control. Opens /usr/local/bin/at578menu in a web terminal (ttyd), the way
// DigiPi's alsa.php opens alsamixer. The menu uses the running rigctld (127.0.0.1:4532); if rigctld isn't
// running it starts a private one on the radio's serial port and stops it on exit.
$port = 7692;
$dev = 'ttyUSB0';
foreach (@file('/home/pi/localize.env') ?: [] as $line)
  if (preg_match('/^NEWDEVICEFILE=([A-Za-z0-9_-]{1,32})\s*$/', $line, $m)) $dev = $m[1];

// one menu at a time: a new visit replaces the old terminal (and its private rigctld, if any)
exec("pkill -f '[t]tyd .*-p $port ' > /dev/null 2>&1");   // [t]: don't match this shell itself
usleep(500000);
$menu = 'sudo -u pi env TERM=xterm-256color AT578_PORT=' . escapeshellarg("/dev/$dev")
      . ' RIGCTLD=/usr/local/bin/rigctld-atd578 /usr/local/bin/at578menu';
// -o: exit when the browser tab closes; -s SIGTERM lets the menu clean up
exec("/usr/bin/ttyd -P 19 -t titleFixed=AT-D578 -W -p $port -o -t fontSize=14"
   . " -t 'theme={ \"foreground\": \"white\", \"background\": \"black\" }' -s SIGTERM $menu > /dev/null 2>&1 &");
sleep(1);
?>
<html>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>DigiPi AT-D578</title>
<body>
<font face="sans">
<p><br/>Forwarding to
<script>
var u = window.location.protocol + '//' + window.location.hostname + ':<?= $port ?>';
document.write('<a href="' + u + '">' + u + '</a>');
window.location.href = u;
</script>
</font>
</body>
</html>
