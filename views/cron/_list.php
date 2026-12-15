<?php
/** Job cards. Expects $rows, $domains (sites a job may move to), $back, $presets; $showSite = print the site name. */
$showSite = $showSite ?? true;
?>
<div class="space-y-3">
<?php foreach ($rows as $j): $x = Havoc\Services\CronService::explain($j['schedule']); $bf = '<input type="hidden" name="back" value="' . e($back) . '">'; ?>
  <div class="card space-y-2 p-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <p class="font-medium"><?= e($j['label'] !== '' ? $j['label'] : t('cron.unnamed')) ?>
          <span class="ml-1 badge <?= $j['enabled'] ? 'badge-ok' : 'badge-warn' ?>"><?= e(t($j['enabled'] ? 'cron.on' : 'cron.off')) ?></span>
          <?php if ($j['log_output']): ?><span class="badge badge-ok"><?= e(t('cron.logging')) ?></span><?php endif; ?></p>
        <p class="mt-1 text-sm"><code class="font-mono"><?= e($j['schedule']) ?></code> · <?= e($x['text']) ?></p>
        <?php if ($j['enabled'] && $x['next']): ?><p class="text-xs text-slate-500"><?= e(t('cron.next')) ?>: <?= e(implode(' · ', $x['next'])) ?></p><?php endif; ?>
        <p class="mt-1 break-all font-mono text-xs text-slate-600 dark:text-slate-400"><?= e($j['command']) ?></p>
        <p class="mt-1 flex flex-wrap items-center gap-1.5 text-xs text-slate-400">
          <?php if ($showSite): ?><?php if ($j['domain']): ?><a class="badge hover:text-brand" href="/domains/<?= (int)$j['domain_id'] ?>/cron"><?= e($j['domain']) ?></a><?php else: ?><span class="badge badge-warn"><?= e(t('cron.unlinked')) ?></span><?php endif; ?><?php endif; ?>
          <span><?= e(t($j['run_in_home'] ? 'cron.in_home' : 'cron.in_site')) ?></span> · <span><?= e($j['username']) ?></span></p>
      </div>
      <div class="flex flex-wrap gap-1">
        <form method="post" action="/cron/<?= (int)$j['id'] ?>/run" data-confirm="<?= e(t('cron.run_confirm')) ?>"><?= csrf_field() ?><?= $bf ?><button class="btn-ghost border border-slate-300 text-xs dark:border-slate-700">▶ <?= e(t('cron.run_now')) ?></button></form>
        <?php if ($j['log_output']): ?><a class="btn-ghost border border-slate-300 text-xs dark:border-slate-700" href="/cron/<?= (int)$j['id'] ?>/log"><?= e(t('cron.view_log')) ?></a><?php endif; ?>
        <form method="post" action="/cron/<?= (int)$j['id'] ?>/toggle"><?= csrf_field() ?><?= $bf ?><button class="btn-ghost border border-slate-300 text-xs dark:border-slate-700"><?= e(t($j['enabled'] ? 'cron.pause' : 'cron.resume')) ?></button></form>
        <form method="post" action="/cron/<?= (int)$j['id'] ?>/delete" data-confirm="<?= e(t('common.confirm')) ?>"><?= csrf_field() ?><?= $bf ?><button class="btn-ghost text-xs text-red-600"><?= e(t('common.delete')) ?></button></form>
      </div>
    </div>
    <details <?= $j['domain'] ? '' : 'open' ?>><summary class="cursor-pointer text-sm text-brand"><?= e(t('common.edit')) ?></summary>
      <form method="post" action="/cron/<?= (int)$j['id'] ?>" class="mt-3 space-y-3"><?= csrf_field() ?><?= $bf ?>
        <div class="grid gap-3 sm:grid-cols-6">
          <div class="sm:col-span-2"><label class="label"><?= e(t('cron.label')) ?></label><input class="input" name="label" maxlength="80" value="<?= e($j['label']) ?>"></div>
          <div class="sm:col-span-4"><label class="label"><?= e(t('cron.command')) ?></label><input class="input font-mono" name="command" value="<?= e($j['command']) ?>" required maxlength="1000"></div>
        </div>
        <?php $bValue = $j['schedule']; require __DIR__ . '/_builder.php'; ?>
        <div class="grid gap-3 sm:grid-cols-6">
          <div class="sm:col-span-2"><label class="label"><?= e(t('cron.site')) ?></label>
            <select class="input" name="domain_id" required><?php if (!$j['domain_id']): ?><option value="" selected disabled><?= e(t('cron.pick_site')) ?></option><?php endif; ?>
              <?php foreach ($domains as $d): if ((int)$d['user_id'] !== (int)$j['user_id']) continue; ?><option value="<?= (int)$d['id'] ?>" <?= (int)$d['id'] === (int)$j['domain_id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option><?php endforeach; ?></select></div>
          <div class="sm:col-span-2"><label class="label"><?= e(t('cron.cwd')) ?></label>
            <select class="input" name="cwd"><option value="site"><?= e(t('cron.cwd_site')) ?></option><option value="home" <?= $j['run_in_home'] ? 'selected' : '' ?>><?= e(t('cron.cwd_home')) ?></option></select></div>
          <label class="flex items-end gap-2 pb-2 text-sm sm:col-span-1"><input type="checkbox" name="log_output" value="1" <?= $j['log_output'] ? 'checked' : '' ?>> <?= e(t('cron.log_output')) ?></label>
          <div class="flex items-end sm:col-span-1"><button class="btn w-full"><?= e(t('common.save')) ?></button></div>
        </div>
      </form>
    </details>
  </div>
<?php endforeach; ?>
<?php if (!$rows): ?><p class="card py-8 text-center text-slate-400"><?= e(t('cron.empty')) ?></p><?php endif; ?>
</div>
<script src="<?= e(asset('cron.js')) ?>" defer></script>
