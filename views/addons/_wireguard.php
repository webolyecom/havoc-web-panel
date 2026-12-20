<?php
$on = ($d['active'] ?? '') === 'active';
$peers = $wg['peers'] ?? [];
$live = $d['peers'] ?? [];
$qr = $wg['qr'] ?? null;
$ago = static function (int $ts): string {
    if ($ts <= 0) {
        return t('wg.never');
    }
    $s = max(0, time() - $ts);
    return match (true) {
        $s < 60    => t('wg.just_now'),
        $s < 3600  => t('wg.min_ago', ['n' => intdiv($s, 60)]),
        $s < 86400 => t('wg.hours_ago', ['n' => intdiv($s, 3600)]),
        default    => t('wg.days_ago', ['n' => intdiv($s, 86400)]),
    };
};
?>
<div class="card space-y-4">
  <div class="flex items-center justify-between"><h2 class="h2 mb-0">WireGuard VPN</h2>
    <?php if (!empty($d['installed']) && !$busy): ?><span class="badge <?= $on ? 'badge-ok' : 'badge-warn' ?>"><?= e(t($on ? 'addon.running' : 'addon.stopped')) ?></span><?php endif; ?></div>
<?php if (empty($d['installed'])): ?>
  <p class="text-sm text-slate-500"><?= e(t('wg.install_hint')) ?></p>
  <?php if (!$busy): ?><form method="post" action="/addons/wireguard/install" data-confirm="<?= e(t('wg.install_confirm')) ?>"><?= csrf_field() ?><button class="btn"><?= e(t('addon.install', ['name' => 'WireGuard'])) ?></button></form><?php endif; ?>
<?php elseif (!$busy): ?>
  <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
    <div><dt class="text-xs text-slate-500"><?= e(t('wg.server')) ?></dt><dd class="font-mono text-xs font-medium"><?= e($wg['endpoint'] ?: '–') ?>:<?= (int)$d['port'] ?> <span class="text-slate-400">UDP</span></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('wg.network')) ?></dt><dd class="font-mono text-xs font-medium"><?= e($d['net']) ?></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('wg.devices')) ?></dt><dd class="font-medium"><?= count($peers) ?></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('wg.dns')) ?></dt><dd class="font-mono text-xs font-medium">1.1.1.1, 1.0.0.1</dd></div>
  </dl>
  <div class="flex flex-wrap gap-2">
    <form method="post" action="/addons/wireguard/service/<?= $on ? 'deactivate' : 'activate' ?>"<?= $on ? ' data-confirm="' . e(t('wg.stop_confirm')) . '"' : '' ?>><?= csrf_field() ?><button class="<?= $on ? 'btn-danger' : 'btn' ?>"><?= e(t($on ? 'stack.deactivate' : 'stack.activate')) ?></button></form>
    <form method="post" action="/addons/wireguard/service/restart"><?= csrf_field() ?><button class="btn-ghost border border-slate-300 dark:border-slate-700"><?= e(t('svc.restart')) ?></button></form>
  </div>
  <details class="border-t border-slate-100 pt-3 text-sm dark:border-slate-800"><summary class="cursor-pointer text-slate-600 dark:text-slate-300"><?= e(t('wg.endpoint_title')) ?></summary>
    <form method="post" action="/addons/wireguard/endpoint" class="mt-3 flex flex-wrap items-end gap-2"><?= csrf_field() ?>
      <div class="min-w-[16rem] flex-1"><label class="label"><?= e(t('wg.endpoint')) ?></label><input class="input font-mono" name="endpoint" value="<?= e(!empty($wg['endpoint_set']) ? $wg['endpoint'] : '') ?>" placeholder="<?= e($wg['endpoint']) ?>"></div>
      <button class="btn"><?= e(t('common.save')) ?></button>
    </form>
    <p class="mt-2 text-xs text-slate-500"><?= e(t('wg.endpoint_hint')) ?></p>
  </details>
<?php endif; ?>
</div>

<?php if (!empty($d['installed']) && !$busy): ?>
<?php if ($qr): $p = current(array_filter($peers, static fn($x) => (int)$x['id'] === (int)$qr['id'])); ?>
<div class="card space-y-4" id="device">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="h2 mb-0"><?= e(t('wg.device_setup', ['name' => $p['name'] ?? ''])) ?></h2>
    <a class="text-sm text-slate-500 hover:text-brand" href="/addons/wireguard"><?= e(t('common.close')) ?> ✕</a>
  </div>
  <div class="grid gap-6 md:grid-cols-[auto,1fr]">
    <div class="text-center">
      <?php if ($qr['svg'] !== ''): ?><img src="<?= e($qr['svg']) ?>" alt="QR" class="mx-auto h-56 w-56 rounded-lg bg-white p-2"><?php endif; ?>
      <p class="mt-2 text-xs text-slate-500"><?= e(t('wg.qr_hint')) ?></p>
    </div>
    <div class="space-y-3 text-sm">
      <a class="btn inline-flex" href="/addons/wireguard/devices/<?= (int)$qr['id'] ?>/conf">⬇ <?= e(t('wg.download')) ?> (<?= e(Havoc\Services\WireGuardService::fileName((int)$qr['id'])) ?>)</a>
      <ol class="list-decimal space-y-1.5 pl-5 text-slate-600 dark:text-slate-300">
        <li><?= e(t('wg.step_app')) ?> <a class="link" href="https://www.wireguard.com/install/" target="_blank" rel="noopener">wireguard.com/install</a></li>
        <li><?= e(t('wg.step_phone')) ?></li>
        <li><?= e(t('wg.step_pc')) ?></li>
        <li><?= e(t('wg.step_on')) ?></li>
      </ol>
      <p class="rounded-lg bg-amber-50 p-2.5 text-xs text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"><?= e(t('wg.secret_note')) ?></p>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card space-y-4">
  <h2 class="h2 mb-0"><?= e(t('wg.devices')) ?></h2>
  <form method="post" action="/addons/wireguard/devices" class="flex flex-wrap items-end gap-2"><?= csrf_field() ?>
    <div class="min-w-[14rem] flex-1"><label class="label"><?= e(t('wg.device_name')) ?></label><input class="input" name="name" maxlength="40" required placeholder="<?= e(t('wg.device_ph')) ?>"></div>
    <button class="btn"><?= e(t('wg.add_device')) ?></button>
  </form>
  <?php if ($peers): ?>
  <div class="overflow-x-auto"><table class="table">
    <thead><tr><th><?= e(t('wg.device_name')) ?></th><th><?= e(t('wg.address')) ?></th><th><?= e(t('wg.last_seen')) ?></th><th><?= e(t('wg.traffic')) ?></th><th></th></tr></thead>
    <tbody>
    <?php foreach ($peers as $p): $l = $live[$p['public_key']] ?? null; $fresh = $l && $l['handshake'] > time() - 180; ?>
      <tr>
        <td class="font-medium"><?= e($p['name']) ?></td>
        <td class="font-mono text-xs"><?= e($p['ip']) ?></td>
        <td class="whitespace-nowrap text-sm"><?php if ($fresh): ?><span class="badge badge-ok"><?= e(t('wg.connected')) ?></span><?php else: ?><?= e($ago((int)($l['handshake'] ?? 0))) ?><?php endif; ?></td>
        <td class="whitespace-nowrap text-xs text-slate-500"><?= $l ? '↓ ' . e(bytes((int)$l['tx'])) . ' · ↑ ' . e(bytes((int)$l['rx'])) : '–' ?></td>
        <td class="whitespace-nowrap text-right">
          <a class="btn-ghost border border-slate-300 text-xs dark:border-slate-700" href="/addons/wireguard?device=<?= (int)$p['id'] ?>#device"><?= e(t('wg.setup')) ?></a>
          <form method="post" action="/addons/wireguard/devices/<?= (int)$p['id'] ?>/delete" class="inline" data-confirm="<?= e(t('wg.delete_confirm', ['name' => $p['name']])) ?>"><?= csrf_field() ?><button class="btn-ghost text-xs text-red-600"><?= e(t('common.delete')) ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php else: ?>
  <p class="text-sm text-slate-500"><?= e(t('wg.no_devices')) ?></p>
  <?php endif; ?>
  <p class="text-xs text-slate-500"><?= e(t('wg.how')) ?></p>
</div>
<?php endif; ?>
