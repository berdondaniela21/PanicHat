<?php
// taas na part ng page + menu. i-set muna yung $title bago i-include to
$me = current_user();
$active = $me && !$me['must_change'];
$page = basename($_SERVER['SCRIPT_NAME']);
$unread = $me ? (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$me['id']]) : 0;
$s = settings();
$app = [
    'base' => BASE_URL,
    'role' => $active ? $me['role'] : null,
    'csrf' => csrf_token(),
    'settings' => ['sound' => $s['sound'], 'sound_repeat' => (bool)$s['sound_repeat']],
];
?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($title ?? 'Panic Hat') ?> · Panic Hat</title>
  <link rel="stylesheet" href="<?= url('assets/style.css') ?>">
  <script>window.APP = <?= json_encode($app) ?>;</script>
  <script src="<?= url('assets/app.js') ?>"></script>
</head>
<body>
<?php if ($active): ?>
  <nav class="nav">
    <span class="brand"><span class="dot"></span>Panic Hat</span>
    <?php if (in_array($me['role'], STAFF, true)): ?>
      <?= nav_link('monitor.php', 'Monitor') ?>
      <?= nav_link('alerts.php', 'Alerts', ['alert.php'], '<span class="count" id="alertCount"></span>') ?>
      <?= nav_link('workers.php', 'Workers', ['worker_form.php']) ?>
      <?= nav_link('devices.php', 'Devices', ['device_form.php']) ?>
      <?php
      $more = [['incidents.php', 'Incidents', []], ['voice_test.php', 'Voice', []]];
      if ($me['role'] === 'admin') {
          $more[] = ['users.php', 'Accounts', ['user_form.php']];
          $more[] = ['settings.php', 'Settings', []];
          $more[] = ['audit.php', 'Audit log', []];
          if (SIM_ENABLED) $more[] = ['sim.php', 'Simulator', []];
      }
      $moreOn = false;
      foreach ($more as [$f, , $also]) { if (in_array($page, array_merge([$f], $also), true)) $moreOn = true; }
      ?>
      <details class="more">
        <summary class="link<?= $moreOn ? ' on' : '' ?>">More ▾</summary>
        <div class="menu"><?php foreach ($more as [$f, $label, $also]) echo nav_link($f, $label, $also); ?></div>
      </details>
    <?php else: ?>
      <?= nav_link('me.php', 'My status') ?>
      <?= nav_link('me_alerts.php', 'My alerts') ?>
      <?= nav_link('me_profile.php', 'My profile', ['password.php']) ?>
    <?php endif; ?>
    <span class="spacer"></span>
    <span class="live" id="live">Connecting...</span>
    <?= nav_link('notifications.php', 'Notifications', [], '<span class="count" id="notifCount" data-n="' . $unread . '">' . ($unread ?: '') . '</span>') ?>
    <span class="who"><?= h($me['name']) ?> · <?= h($me['role']) ?></span>
    <form method="post" action="<?= url('logout.php') ?>"><?= csrf_field() ?><button class="linkbtn">Log out</button></form>
  </nav>
  <div class="soundbar" id="soundbar">Click anywhere to enable alarm sounds.</div>
<?php endif; ?>
<main>
<?php foreach (take_flashes() as [$kind, $msg]): ?>
  <div class="flash <?= h($kind) ?>"><?= h($msg) ?></div>
<?php endforeach; ?>
