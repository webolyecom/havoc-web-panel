<?php /** Output of "Run now". Expects $run (or null). */ if ($run): ?>
<div class="card mb-6 space-y-2">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="h2"><?= e(t('cron.run_result')) ?>: <span class="font-mono text-sm"><?= e(mb_strimwidth($run['label'], 0, 80, '…')) ?></span></h2>
    <span class="badge <?= $run['code'] === 0 ? 'badge-ok' : 'badge-warn' ?>"><?= $run['timeout'] ? e(t('cron.timed_out')) : e(t('cron.exit_code', ['code' => $run['code']])) ?> · <?= e((string)$run['seconds']) ?> s</span>
  </div>
  <pre class="max-h-80 overflow-auto whitespace-pre-wrap break-all rounded bg-slate-900 p-3 font-mono text-xs text-green-300"><?= $run['output'] === '' ? e(t('cron.no_output')) : e($run['output']) ?></pre>
  <?php if ($run['truncated']): ?><p class="text-xs text-slate-500"><?= e(t('cron.truncated')) ?></p><?php endif; ?>
</div>
<?php endif; ?>
