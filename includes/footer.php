</main>
<?php if (($me ?? null) && in_array($me['role'], STAFF, true) && !$me['must_change']): ?>
  <div class="overlay" id="alarm" role="alertdialog" aria-live="assertive">
    <div class="alarm">
      <header><span>EMERGENCY ALERT</span><a class="btn sm" href="<?= url('alerts.php') ?>">All alerts</a></header>
      <div class="items"></div>
    </div>
  </div>
<?php endif; ?>
<div class="toasts" id="toasts"></div>
</body>
</html>
