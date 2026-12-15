<?php
$back = '/cron';
$unlinked = count(array_filter($rows, static fn($j) => !$j['domain_id']));
?>
<div class="mb-4 flex flex-wrap items-end justify-between gap-3">
  <h1 class="h1 mb-0"><?= e(t('nav.cron')) ?></h1>
  <form method="get" action="/cron" class="flex items-center gap-2">
    <label class="text-sm text-slate-500" for="cron-filter"><?= e(t('cron.filter')) ?></label>
    <select class="input w-auto" id="cron-filter" name="domain" data-autosubmit>
      <option value="0"><?= e(t('cron.all_sites')) ?></option>
      <?php foreach ($domains as $d): $n = (int)($counts[$d['id']] ?? 0); ?><option value="<?= (int)$d['id'] ?>" <?= (int)$d['id'] === $filter ? 'selected' : '' ?>><?= e($d['name']) ?> (<?= $n ?>)</option><?php endforeach; ?>
    </select>
    <noscript><button class="btn-ghost border border-slate-300 dark:border-slate-700"><?= e(t('cron.filter_go')) ?></button></noscript>
  </form>
</div>
<?php if ($unlinked && !$filter): ?>
  <p class="mb-6 rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"><?= e(t('cron.unlinked_hint', ['n' => $unlinked])) ?></p>
<?php endif; ?>
<?php require __DIR__ . '/_run.php'; ?>
<?php $fixed = null; $pre = $filter; require __DIR__ . '/_form.php'; ?>
<?php $showSite = true; require __DIR__ . '/_list.php'; ?>
