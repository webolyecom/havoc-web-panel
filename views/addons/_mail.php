<?php
$mx = $mail ?? [];
$svc = $d['services'] ?? [];
$up = $svc && !in_array(false, array_map(static fn($s) => $s === 'active', $svc), true);
$wm = $d['webmail'] ?? [];
$chk = $mx['check'] ?? null;
?>
<div class="card space-y-4">
  <div class="flex items-center justify-between"><h2 class="h2 mb-0"><?= e(t('mail.server')) ?></h2>
    <?php if (!empty($d['installed']) && !$busy): ?><span class="badge <?= $up ? 'badge-ok' : 'badge-warn' ?>"><?= e(t($up ? 'addon.running' : 'mail.partly')) ?></span><?php endif; ?></div>
<?php if (empty($d['installed'])): ?>
  <p class="text-sm text-slate-600 dark:text-slate-300"><?= e(t('mail.install_hint')) ?></p>
  <ul class="list-disc space-y-1 pl-5 text-sm text-slate-600 dark:text-slate-300">
    <li><?= e(t('mail.req_host', ['host' => $d['host'] ?: '—'])) ?> <?= !empty($d['host']) && !empty($d['cert']) ? '✓' : '✗' ?></li>
    <li><?= e(t('mail.req_ptr')) ?></li>
    <li><?= e(t('mail.req_25')) ?></li>
    <li><?= e(t('mail.req_ram')) ?></li>
  </ul>
  <?php if (!$busy): ?>
    <?php if (empty($d['host']) || empty($d['cert'])): ?>
      <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"><?= e(t('mail.need_host')) ?> <a class="link" href="/server/settings"><?= e(t('mail.go_settings')) ?></a></p>
    <?php else: ?>
      <form method="post" action="/addons/mail/install" data-confirm="<?= e(t('mail.install_confirm', ['host' => $d['host']])) ?>"><?= csrf_field() ?><button class="btn"><?= e(t('addon.install', ['name' => t('mail.title')])) ?></button></form>
    <?php endif; ?>
  <?php endif; ?>
<?php elseif (!$busy): ?>
  <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
    <div><dt class="text-xs text-slate-500"><?= e(t('mail.host')) ?></dt><dd class="font-mono text-xs font-medium"><?= e($d['host']) ?></dd></div>
    <?php foreach (['postfix' => 'Postfix (SMTP)', 'dovecot' => 'Dovecot (IMAP)', 'rspamd' => 'Rspamd'] as $k => $l): ?>
    <div><dt class="text-xs text-slate-500"><?= e($l) ?></dt><dd><span class="badge <?= ($svc[$k] ?? '') === 'active' ? 'badge-ok' : 'badge-warn' ?>"><?= e(t(($svc[$k] ?? '') === 'active' ? 'addon.running' : 'addon.stopped')) ?></span></dd></div>
    <?php endforeach; ?>
    <div><dt class="text-xs text-slate-500"><?= e(t('mail.sites')) ?></dt><dd class="font-medium"><?= count($mx['domains'] ?? []) ?></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('mail.mailboxes')) ?></dt><dd class="font-medium"><?= array_sum(array_map('intval', array_column($mx['domains'] ?? [], 'boxes'))) ?></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('mail.storage')) ?></dt><dd class="font-medium"><?= e(bytes((int)($d['storage'] ?? 0))) ?></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('mail.queue')) ?></dt><dd class="font-medium"><?= (int)$d['queue'] ?></dd></div>
  </dl>
  <div class="flex flex-wrap gap-2">
    <form method="post" action="/addons/mail/service/restart"><?= csrf_field() ?><button class="btn-ghost border border-slate-300 dark:border-slate-700"><?= e(t('mail.restart_smtp')) ?></button></form>
  </div>
<?php endif; ?>
</div>

<?php if (!empty($d['installed']) && !$busy): ?>
<div class="card space-y-3" id="webmail">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="h2 mb-0">Webmail <span class="text-sm font-normal text-slate-400">Roundcube <?= e($wm['version'] ?? '') ?></span></h2>
    <?php if (!empty($wm['installed'])): ?><span class="badge <?= !empty($wm['enabled']) ? 'badge-ok' : '' ?>"><?= e(t(!empty($wm['enabled']) ? 'mail.wm_on' : 'mail.wm_off')) ?></span><?php endif; ?>
  </div>
  <?php if (empty($wm['installed'])): ?>
    <p class="text-sm text-slate-500"><?= e(t('mail.wm_missing')) ?></p>
    <form method="post" action="/addons/mail/webmail/install"><?= csrf_field() ?><button class="btn"><?= e(t('mail.wm_install')) ?></button></form>
  <?php else: ?>
    <p class="text-sm text-slate-600 dark:text-slate-300"><?= e(t('mail.wm_hint')) ?>
      <?php if (!empty($wm['enabled'])): ?><a class="link font-mono" href="/webmail/" target="_blank" rel="noopener">https://<?= e($d['host']) ?>/webmail/</a><?php endif; ?></p>
    <div class="flex flex-wrap gap-2">
      <?php if (!empty($wm['enabled'])): ?>
        <form method="post" action="/addons/mail/webmail/off" data-confirm="<?= e(t('mail.wm_off_confirm')) ?>"><?= csrf_field() ?><button class="btn-danger"><?= e(t('mail.wm_disable')) ?></button></form>
      <?php else: ?>
        <form method="post" action="/addons/mail/webmail/on"><?= csrf_field() ?><button class="btn"><?= e(t('mail.wm_enable')) ?></button></form>
      <?php endif; ?>
      <form method="post" action="/addons/mail/webmail/install" data-confirm="<?= e(t('mail.wm_update_confirm')) ?>"><?= csrf_field() ?><button class="btn-ghost border border-slate-300 dark:border-slate-700"><?= e(t('mail.wm_update')) ?></button></form>
    </div>
  <?php endif; ?>
</div>

<div class="card space-y-3" id="checks">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="h2 mb-0"><?= e(t('mail.checks')) ?></h2>
    <form method="post" action="/addons/mail/check"><?= csrf_field() ?><button class="btn-ghost border border-slate-300 dark:border-slate-700"><?= e(t('mail.check_now')) ?></button></form>
  </div>
  <?php if ($chk): $ptrOk = $chk['ptr'] !== '' && $chk['ptr'] === strtolower($chk['host']); ?>
  <ul class="space-y-2 text-sm">
    <li><?= $ptrOk ? '✅' : '⚠️' ?> <?= e(t('mail.chk_ptr', ['ip' => $chk['ip'], 'ptr' => $chk['ptr'] ?: '—', 'host' => $chk['host']])) ?><?php if (!$ptrOk): ?><span class="block text-xs text-slate-500"><?= e(t('mail.chk_ptr_fix', ['ip' => $chk['ip'], 'host' => $chk['host']])) ?></span><?php endif; ?></li>
    <li><?= $chk['host_ok'] ? '✅' : '⚠️' ?> <?= e(t('mail.chk_host', ['host' => $chk['host'], 'ip' => $chk['ip']])) ?></li>
    <li><?= $chk['port25'] ? '✅' : '⚠️' ?> <?= e(t($chk['port25'] ? 'mail.chk_25_ok' : 'mail.chk_25_bad')) ?></li>
  </ul>
  <?php else: ?><p class="text-sm text-slate-500"><?= e(t('mail.checks_hint')) ?></p><?php endif; ?>
</div>

<div class="card space-y-3">
  <h2 class="h2 mb-0"><?= e(t('mail.sites')) ?></h2>
  <?php if (!empty($mx['domains'])): ?>
  <table class="table">
    <thead><tr><th><?= e(t('domains.name')) ?></th><th><?= e(t('domains.owner')) ?></th><th><?= e(t('mail.mailboxes')) ?></th><th><?= e(t('mail.forwarders')) ?></th><th></th></tr></thead>
    <tbody><?php foreach ($mx['domains'] as $x): ?>
      <tr><td class="font-medium"><?= e($x['name']) ?></td><td class="text-sm"><?= e($x['username']) ?></td><td><?= (int)$x['boxes'] ?></td><td><?= (int)$x['fwd'] ?></td>
        <td class="text-right"><a class="btn-ghost border border-slate-300 text-xs dark:border-slate-700" href="/domains/<?= (int)$x['id'] ?>/mail"><?= e(t('mail.manage')) ?></a></td></tr>
    <?php endforeach; ?></tbody>
  </table>
  <?php endif; ?>
  <p class="text-sm text-slate-500"><?= e(t('mail.sites_hint')) ?></p>
</div>
<?php endif; ?>
