<?php
/**
 * New job. Expects $domains (sites), $presets, $tz, $back; $fixed = the site when the form sits on a site's page,
 * $pre = site id to preselect in the list.
 */
$fixed = $fixed ?? null;
$pre = (int)($pre ?? 0);
?>
<form method="post" action="/cron" class="card mb-6 space-y-4"><?= csrf_field() ?>
  <input type="hidden" name="back" value="<?= e($back) ?>">
  <h2 class="h2"><?= e(t('cron.new')) ?></h2>
  <div class="grid gap-3 sm:grid-cols-6">
    <?php if ($fixed): ?><input type="hidden" name="domain_id" value="<?= (int)$fixed['id'] ?>">
    <?php else: ?>
    <div class="sm:col-span-2"><label class="label"><?= e(t('cron.site')) ?></label>
      <select class="input" name="domain_id" required><option value="" disabled <?= $pre ? '' : 'selected' ?>><?= e(t('cron.pick_site')) ?></option>
        <?php foreach ($domains as $d): ?><option value="<?= (int)$d['id'] ?>" <?= (int)$d['id'] === $pre ? 'selected' : '' ?>><?= e($d['name']) ?><?= isset($d['username']) && count(array_unique(array_column($domains, 'user_id'))) > 1 ? ' · ' . e($d['username']) : '' ?></option><?php endforeach; ?>
      </select></div>
    <?php endif; ?>
    <div class="sm:col-span-2"><label class="label"><?= e(t('cron.label')) ?></label><input class="input" name="label" maxlength="80" placeholder="<?= e(t('cron.label_ph')) ?>"></div>
    <div class="<?= $fixed ? 'sm:col-span-4' : 'sm:col-span-2' ?>"><label class="label"><?= e(t('cron.command')) ?></label><input class="input font-mono" name="command" placeholder="php artisan schedule:run" required maxlength="1000"></div>
  </div>
  <?php $bValue = '0 3 * * *'; require __DIR__ . '/_builder.php'; ?>
  <div class="grid gap-3 sm:grid-cols-6">
    <div class="sm:col-span-2"><label class="label"><?= e(t('cron.cwd')) ?></label>
      <select class="input" name="cwd"><option value="site"><?= e(t('cron.cwd_site')) ?></option><option value="home"><?= e(t('cron.cwd_home')) ?></option></select></div>
    <label class="flex items-end gap-2 pb-2 text-sm sm:col-span-2"><input type="checkbox" name="log_output" value="1" checked> <?= e(t('cron.log_output')) ?></label>
  </div>
  <div class="flex flex-wrap items-center justify-between gap-3">
    <p class="text-xs text-slate-500"><?= e(t('cron.hint')) ?> <?= e(t('cron.tz', ['tz' => $tz])) ?></p>
    <?php if (!$fixed && !$domains): ?><p class="text-sm text-amber-700 dark:text-amber-300"><?= e(t('cron.no_sites')) ?></p><?php else: ?><button class="btn"><?= e(t('common.add')) ?></button><?php endif; ?>
  </div>
</form>
