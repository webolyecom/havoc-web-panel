<?php $id = (int)$d['id']; ?>
<div class="max-w-2xl">
  <form method="post" action="/domains/<?= $id ?>/security" class="card space-y-3">
    <?= csrf_field() ?>
    <label class="flex items-center gap-2"><input type="checkbox" name="force_https" value="1" <?= $d['force_https'] ? 'checked' : '' ?>> <?= e(t('ssl.force')) ?></label>
    <label class="flex items-center gap-2"><input type="checkbox" name="hsts" value="1" <?= $d['hsts'] ? 'checked' : '' ?>> HSTS</label>
    <label class="flex items-center gap-2"><input type="checkbox" name="waf" value="1" <?= $d['waf'] ? 'checked' : '' ?>> ModSecurity / WAF</label>
    <label class="flex items-center gap-2"><input type="checkbox" name="logs_enabled" value="1" <?= $d['logs_enabled'] ? 'checked' : '' ?>> <?= e(t('domains.logs_enabled')) ?></label>
    <?php if (Havoc\Core\Auth::user()['role'] === 'admin'): ?>
    <div class="space-y-1.5 border-t border-slate-200 pt-3 dark:border-slate-700">
      <label class="flex items-center gap-2"><input type="checkbox" name="allow_exec" value="1" <?= !empty($d['allow_exec']) ? 'checked' : '' ?>> <?= e(t('sec.allow_exec')) ?></label>
      <p class="text-xs text-slate-500"><?= e(t('sec.allow_exec_hint')) ?></p>
      <p class="rounded-lg bg-amber-50 p-2.5 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"><?= e(t('sec.allow_exec_warn')) ?></p>
    </div>
    <?php elseif (!empty($d['allow_exec'])): ?>
    <p class="border-t border-slate-200 pt-3 text-sm dark:border-slate-700"><span class="badge badge-warn"><?= e(t('sec.allow_exec_on')) ?></span></p>
    <?php endif; ?>
    <button class="btn"><?= e(t('common.save')) ?></button>
  </form>
</div>
