<?php
$back = '/domains/' . (int)$d['id'] . '/cron';
require __DIR__ . '/../../cron/_run.php';
$fixed = $d;
require __DIR__ . '/../../cron/_form.php';
$showSite = false;
require __DIR__ . '/../../cron/_list.php';
?>
<p class="mt-4 text-sm"><a class="link" href="/cron?domain=<?= (int)$d['id'] ?>"><?= e(t('cron.all_jobs')) ?> &rarr;</a></p>
