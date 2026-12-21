<?php
$m = $mail ?? [];
$id = (int)$d['id'];
$isAdmin = Havoc\Core\Auth::user()['role'] === 'admin';
?>
<?php if (empty($m['installed'])): ?>
<div class="card space-y-2">
  <p class="text-sm text-slate-600 dark:text-slate-300"><?= e(t('mail.not_installed')) ?></p>
  <?php if ($isAdmin): ?><a class="btn inline-flex" href="/addons/mail"><?= e(t('mail.go_addon')) ?></a><?php endif; ?>
</div>
<?php elseif (empty($m['enabled'])): ?>
<div class="card space-y-3">
  <h2 class="h2 mb-0"><?= e(t('mail.enable_title', ['d' => $d['name']])) ?></h2>
  <p class="text-sm text-slate-600 dark:text-slate-300"><?= e(t('mail.enable_hint', ['host' => $m['host']])) ?></p>
  <?php if ($d['type'] === 'alias'): ?><p class="text-sm text-amber-700 dark:text-amber-300"><?= e(t('mail.e_alias')) ?></p>
  <?php else: ?><form method="post" action="/domains/<?= $id ?>/mail/enable"><?= csrf_field() ?><button class="btn"><?= e(t('mail.enable')) ?></button></form><?php endif; ?>
</div>
<?php else:
  $usage = $m['usage'] ?? [];
  $okAll = !in_array(false, $m['dns_ok'] ?? [false], true);
?>
<div class="space-y-6">
  <div class="card space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="h2 mb-0"><?= e(t('mail.title')) ?> · <?= e($d['name']) ?></h2>
      <div class="flex flex-wrap items-center gap-2">
        <a class="btn-ghost border border-slate-300 text-sm dark:border-slate-700" href="/webmail/" target="_blank" rel="noopener"><?= e(t('mail.open_webmail')) ?> ↗</a>
        <form method="post" action="/domains/<?= $id ?>/mail/disable" data-confirm="<?= e(t('mail.disable_confirm', ['d' => $d['name']])) ?>"><?= csrf_field() ?><button class="btn-ghost text-sm text-red-600"><?= e(t('mail.disable')) ?></button></form>
      </div>
    </div>
    <dl class="grid gap-3 text-sm sm:grid-cols-3">
      <div><dt class="text-xs text-slate-500"><?= e(t('mail.incoming')) ?></dt><dd class="font-mono text-xs"><?= e($m['host']) ?> · IMAP 993 (SSL) · POP3 995 (SSL)</dd></div>
      <div><dt class="text-xs text-slate-500"><?= e(t('mail.outgoing')) ?></dt><dd class="font-mono text-xs"><?= e($m['host']) ?> · SMTP 587 (STARTTLS) · 465 (SSL)</dd></div>
      <div><dt class="text-xs text-slate-500"><?= e(t('mail.username')) ?></dt><dd class="text-xs"><?= e(t('mail.username_full')) ?></dd></div>
    </dl>
  </div>

  <div class="card space-y-3" id="dns">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="h2 mb-0"><?= e(t('mail.dns_title')) ?> <?php if ($okAll): ?><span class="badge badge-ok"><?= e(t('mail.dns_ok')) ?></span><?php else: ?><span class="badge badge-warn"><?= e(t('mail.dns_missing')) ?></span><?php endif; ?></h2>
      <?php if ((int)$d['dns_enabled'] && !$okAll): ?><form method="post" action="/domains/<?= $id ?>/mail/dns"><?= csrf_field() ?><button class="btn"><?= e(t('mail.dns_add')) ?></button></form><?php endif; ?>
    </div>
    <p class="text-sm text-slate-500"><?= e(t((int)$d['dns_enabled'] ? 'mail.dns_hint_panel' : 'mail.dns_hint_ext')) ?></p>
    <div class="overflow-x-auto"><table class="table">
      <thead><tr><th><?= e(t('mail.dns_type')) ?></th><th><?= e(t('mail.dns_name')) ?></th><th><?= e(t('mail.dns_value')) ?></th><th></th></tr></thead>
      <tbody>
      <?php foreach ($m['records'] ?? [] as $i => $r): $fq = $r['name'] === '@' ? $d['name'] : $r['name'] . '.' . $d['name']; ?>
        <tr>
          <td class="whitespace-nowrap font-mono text-xs"><?= e($r['type']) ?><?= $r['prio'] !== null ? ' ' . (int)$r['prio'] : '' ?></td>
          <td class="font-mono text-xs"><?= e($fq) ?></td>
          <td class="max-w-md"><code class="block break-all text-xs" data-copy-text><?= e($r['value']) ?></code></td>
          <td class="whitespace-nowrap text-right"><?php if (!empty($m['dns_ok'][$i])): ?><span class="badge badge-ok">✓</span><?php else: ?><span class="badge badge-warn"><?= e(t('mail.dns_not_found')) ?></span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <p class="text-xs text-slate-500"><?= e(t('mail.dns_note', ['host' => $m['host']])) ?></p>
  </div>

  <div class="card space-y-4" id="mailboxes">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <h2 class="h2 mb-0"><?= e(t('mail.mailboxes')) ?></h2>
      <?php if ($m['limit'] !== null): ?><span class="text-xs text-slate-500"><?= e(t('mail.limit', ['used' => $m['used'], 'max' => $m['limit']])) ?></span><?php endif; ?>
    </div>
    <form method="post" action="/domains/<?= $id ?>/mail/mailboxes" class="grid gap-3 sm:grid-cols-12"><?= csrf_field() ?>
      <div class="sm:col-span-4"><label class="label"><?= e(t('mail.address')) ?></label>
        <div class="flex items-center gap-1"><input class="input" name="local" required maxlength="64" placeholder="info" autocomplete="off"><span class="text-sm text-slate-500">@<?= e($d['name']) ?></span></div></div>
      <div class="sm:col-span-4"><label class="label"><?= e(t('mail.password')) ?></label><input class="input" type="password" name="password" required minlength="<?= Havoc\Services\MailService::MIN_PASSWORD ?>" autocomplete="new-password"></div>
      <div class="sm:col-span-2"><label class="label"><?= e(t('mail.quota')) ?></label><input class="input" type="number" name="quota_mb" value="1024" min="0" step="128"></div>
      <div class="flex items-end sm:col-span-2"><button class="btn w-full"><?= e(t('mail.add_mailbox')) ?></button></div>
    </form>
    <p class="text-xs text-slate-500"><?= e(t('mail.quota_hint', ['n' => Havoc\Services\MailService::MIN_PASSWORD])) ?></p>
    <?php if (!empty($m['mailboxes'])): ?>
    <div class="space-y-2">
    <?php foreach ($m['mailboxes'] as $b): $addr = $b['local_part'] . '@' . $d['name']; $u = $usage[$addr] ?? null; ?>
      <details class="rounded-lg border border-slate-200 dark:border-slate-700">
        <summary class="flex cursor-pointer flex-wrap items-center gap-x-3 gap-y-1 px-3 py-2 text-sm">
          <span class="font-medium"><?= e($addr) ?></span>
          <?php if (!$b['enabled']): ?><span class="badge badge-warn"><?= e(t('mail.mb_off')) ?></span><?php endif; ?>
          <span class="ml-auto text-xs text-slate-500"><?= $u ? e(bytes($u['used'])) : '0 B' ?> / <?= (int)$b['quota_mb'] ? e(bytes((int)$b['quota_mb'] * 1048576)) : e(t('mail.unlimited')) ?></span>
        </summary>
        <div class="flex flex-wrap items-end gap-3 border-t border-slate-200 px-3 py-3 dark:border-slate-700">
          <form method="post" action="/domains/<?= $id ?>/mail/mailboxes/<?= (int)$b['id'] ?>" class="flex flex-1 flex-wrap items-end gap-3"><?= csrf_field() ?>
            <div class="min-w-[12rem] flex-1"><label class="label"><?= e(t('mail.new_password')) ?></label><input class="input" type="password" name="password" minlength="<?= Havoc\Services\MailService::MIN_PASSWORD ?>" autocomplete="new-password" placeholder="<?= e(t('mail.keep_password')) ?>"></div>
            <div class="w-32"><label class="label"><?= e(t('mail.quota')) ?></label><input class="input" type="number" name="quota_mb" value="<?= (int)$b['quota_mb'] ?>" min="0" step="128"></div>
            <label class="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" name="enabled" value="1" <?= $b['enabled'] ? 'checked' : '' ?>> <?= e(t('mail.can_login')) ?></label>
            <button class="btn"><?= e(t('common.save')) ?></button>
          </form>
          <form method="post" action="/domains/<?= $id ?>/mail/mailboxes/<?= (int)$b['id'] ?>/delete" data-confirm="<?= e(t('mail.mb_delete_confirm', ['a' => $addr])) ?>"><?= csrf_field() ?><button class="btn-ghost text-sm text-red-600"><?= e(t('common.delete')) ?></button></form>
        </div>
      </details>
    <?php endforeach; ?>
    </div>
    <?php else: ?><p class="text-sm text-slate-500"><?= e(t('mail.no_mailboxes')) ?></p><?php endif; ?>
  </div>

  <div class="card space-y-4" id="forwarders">
    <h2 class="h2 mb-0"><?= e(t('mail.forwarders')) ?></h2>
    <form method="post" action="/domains/<?= $id ?>/mail/forwarders" class="grid gap-3 sm:grid-cols-12"><?= csrf_field() ?>
      <div class="sm:col-span-4"><label class="label"><?= e(t('mail.address')) ?></label>
        <div class="flex items-center gap-1"><input class="input" name="local" required maxlength="64" placeholder="sales" autocomplete="off"><span class="text-sm text-slate-500">@<?= e($d['name']) ?></span></div></div>
      <div class="sm:col-span-6"><label class="label"><?= e(t('mail.forward_to')) ?></label><input class="input" name="to" required placeholder="ali@example.com, ayse@example.com"></div>
      <div class="flex items-end sm:col-span-2"><button class="btn w-full"><?= e(t('common.add')) ?></button></div>
    </form>
    <p class="text-xs text-slate-500"><?= e(t('mail.fw_hint')) ?></p>
    <?php if (!empty($m['forwarders'])): ?>
    <table class="table"><tbody>
    <?php foreach ($m['forwarders'] as $f): ?>
      <tr><td class="font-medium"><?= e($f['local_part'] . '@' . $d['name']) ?></td><td class="text-sm text-slate-500">→ <?= e($f['destinations']) ?></td>
        <td class="text-right"><form method="post" action="/domains/<?= $id ?>/mail/forwarders/<?= (int)$f['id'] ?>/delete" data-confirm="<?= e(t('common.confirm')) ?>"><?= csrf_field() ?><button class="btn-ghost text-xs text-red-600"><?= e(t('common.delete')) ?></button></form></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
