<?php
$enc = $d['encoders'] ?? [];
$threads = max(1, intdiv((int)($d['cpus'] ?? 1), 2));
?>
<div class="card space-y-4">
  <div class="flex items-center justify-between"><h2 class="h2 mb-0">FFmpeg <?php if (!empty($d['version'])): ?><span class="text-sm font-normal text-slate-400"><?= e($d['version']) ?></span><?php endif; ?></h2>
    <?php if (!empty($d['installed']) && !$busy): ?><span class="badge badge-ok"><?= e(t('addon.installed')) ?></span><?php endif; ?></div>
<?php if (empty($d['installed'])): ?>
  <p class="text-sm text-slate-500"><?= e(t('addon.ff_install_hint')) ?></p>
  <?php if (!$busy): ?><form method="post" action="/addons/ffmpeg/install" data-confirm="<?= e(t('addon.ff_install_confirm')) ?>"><?= csrf_field() ?><button class="btn"><?= e(t('addon.install', ['name' => 'FFmpeg'])) ?></button></form><?php endif; ?>
<?php elseif (!$busy): ?>
  <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-3">
    <div><dt class="text-xs text-slate-500"><?= e(t('addon.ff_path')) ?></dt><dd class="font-mono text-xs font-medium"><?= e($d['path']) ?></dd></div>
    <div><dt class="text-xs text-slate-500">ffprobe</dt><dd class="font-mono text-xs font-medium"><?= !empty($d['ffprobe']) ? '/usr/bin/ffprobe' : '–' ?></dd></div>
    <div><dt class="text-xs text-slate-500"><?= e(t('addon.ff_cpus')) ?></dt><dd class="font-medium"><?= (int)$d['cpus'] ?></dd></div>
  </dl>
  <?php if ($enc): ?>
  <div><p class="mb-1.5 text-xs font-medium text-slate-500"><?= e(t('addon.ff_encoders')) ?></p>
    <div class="flex flex-wrap gap-1.5"><?php foreach ($enc as $x): ?>
      <span class="badge <?= $x['ok'] ? 'badge-ok' : '' ?>" title="<?= e($x['name']) ?>"><?= $x['ok'] ? '✓' : '✗' ?> <?= e($x['label']) ?></span>
    <?php endforeach; ?></div></div>
  <?php endif; ?>
<?php endif; ?>
</div>

<?php if (!empty($d['installed']) && !$busy): ?>
<div class="card space-y-3">
  <h2 class="h2 mb-0"><?= e(t('addon.ff_usage_title')) ?></h2>
  <p class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-500/10 dark:text-amber-300"><?= e(t('addon.ff_web_note')) ?></p>
  <p class="text-sm text-slate-600 dark:text-slate-300"><?= e(t('addon.ff_usage')) ?></p>
  <div class="space-y-2 text-xs">
    <p class="font-medium text-slate-500"><?= e(t('addon.ff_ex_thumb')) ?></p>
    <pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 leading-relaxed text-slate-200">nice -n 19 ffmpeg -hide_banner -loglevel error -y -ss 5 -i video.mp4 -frames:v 1 -vf scale=640:-2 thumb.jpg</pre>
    <p class="font-medium text-slate-500"><?= e(t('addon.ff_ex_mp4')) ?></p>
    <pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 leading-relaxed text-slate-200">nice -n 19 ffmpeg -hide_banner -loglevel error -y -i input.mov -c:v libx264 -preset veryfast -crf 23 -threads <?= $threads ?> -c:a aac -b:a 128k -movflags +faststart output.mp4</pre>
    <p class="font-medium text-slate-500"><?= e(t('addon.ff_ex_probe')) ?></p>
    <pre class="overflow-x-auto rounded-lg bg-ink-950 p-3 leading-relaxed text-slate-200">ffprobe -v error -show_entries format=duration:stream=codec_name,width,height -of json video.mp4</pre>
  </div>
  <p class="text-xs text-slate-500"><?= e(t('addon.ff_cpu_note', ['n' => $threads])) ?></p>
</div>
<?php endif; ?>
