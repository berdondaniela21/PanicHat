<?php
// i-set mo muna yung $code at $message bago gamitin to
$title = "Error $code";
require __DIR__ . '/header.php';
?>
<div class="panel empty">
  <h1><?= h($code) ?></h1>
  <p><?= h($message) ?></p>
  <p><a class="btn" href="<?= url('index.php') ?>">Go to home</a></p>
</div>
<?php require __DIR__ . '/footer.php'; ?>
