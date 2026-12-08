// NozzleMods for DigiPi: main screen tweaks (loaded from nozzle-radio-row.php).
//
// Modes with an on/off switch get their web UI link on the switch's title while the
// mode is running, instead of in the link table below. The link table keeps only the
// tools that aren't switched on and off, re-flowed into rows of three.
(function () {
  // switch name (the checkbox's name, = systemd service) -> how to spot its link
  var MODE_LINKS = {
    pat:      function (u) { return u.port === '8080'; },
    webchat:  '/webchat.php',
    xarafm:   '/xaraui.php',
    xarahf:   '/xaraui.php',
    ardop:    '/ardopui.php',
    data2g:   '/data2g.php',
    mercury:  '/mercuryui.php',
    modem73:  '/modem73-setup.php',
    wsjtx:    '/ft8',
    sstv:     '/tv',
    fldigi:   '/fld',
    js8call:  '/js8',
    ragtime:  '/rag'
  };

  function matches(rule, a) {
    var u;
    try { u = new URL(a.href, location.href); } catch (e) { return false; }
    if (typeof rule === 'function') return rule(u);
    return u.pathname.replace(/\/$/, '') === rule;
  }

  function run() {
    var sysinfo = document.querySelector('a[href*="sysinfo.php"]');
    var linkTable = sysinfo && sysinfo.closest('table');
    if (!linkTable) return;
    // DigiPi not set up yet: its Initialize row stays as it is, with our Restore from Backup next to it
    var init = linkTable.querySelector('a[href="/setup.php"]');
    var initRow = init && init.closest('tr');
    var restore = linkTable.querySelector('a.nr-restore');
    if (init && restore) {
      init.parentNode.insertBefore(document.createTextNode(' \u00a0\u00b7\u00a0 '), init.nextSibling);
      init.parentNode.insertBefore(restore, init.nextSibling.nextSibling);
      restore.hidden = false;
    }
    var links = Array.prototype.slice.call(linkTable.querySelectorAll('a'))
      .filter(function (a) { return !a.closest('.nr-profile') && !(initRow && initRow.contains(a)); });
    var used = [];

    document.querySelectorAll('input.switch-input[type=checkbox]').forEach(function (box) {
      var rule = MODE_LINKS[box.name];
      if (!rule) return;
      var link = links.filter(function (a) { return matches(rule, a); })[0];
      if (!link) return;
      if (used.indexOf(link) < 0) used.push(link);
      if (!box.checked) return;                       // only a running mode gets a link
      var row = box.closest('tr'), cell = row && row.cells[1];
      var label = cell && (cell.querySelector('font') || cell);
      if (!label || label.querySelector('a')) return;
      var a = document.createElement('a');
      a.href = link.href;
      if (link.target) a.target = link.target;
      a.title = link.title || 'Open';
      a.className = 'nr-modelink';
      while (label.firstChild) a.appendChild(label.firstChild);
      label.appendChild(a);
    });

    // re-flow what's left of the link table into rows of three, above the profile box
    var keep = links.filter(function (a) { return used.indexOf(a) < 0; });
    // our own tool links (nozzle-radio-row.php), e.g. AT-D578 Radio Control
    linkTable.querySelectorAll('a.nr-addlink').forEach(function (a) { keep.push(a); });
    var profileRow = linkTable.querySelector('.nr-profile');
    profileRow = profileRow && profileRow.closest('tr');
    var rigRow = linkTable.querySelector('tr.nr-rigctld');
    Array.prototype.slice.call(linkTable.rows).forEach(function (tr) {
      if (tr !== profileRow && tr !== rigRow && tr !== initRow && (tr.querySelector('a') || !tr.textContent.trim())) tr.remove();
    });
    var body = linkTable.tBodies[0] || linkTable;
    for (var i = 0; i < keep.length; i += 3) {
      var tr = document.createElement('tr');
      for (var j = i; j < i + 3; j++) {
        var td = document.createElement('td');
        td.width = '100px';
        if (keep[j]) td.appendChild(keep[j]);
        tr.appendChild(td);
      }
      body.insertBefore(tr, rigRow || profileRow || null);
    }

  }

  var css = document.createElement('style');
  css.textContent = 'a.nr-modelink { color: #0645ad; text-decoration: underline; }' +
'';
  document.head.appendChild(css);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run);
  else run();
})();
