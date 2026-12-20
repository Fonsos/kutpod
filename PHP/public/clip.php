<?php
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../plugins/clips/clips.php';

$clipId = (int)($_GET['id'] ?? 0);
$pdo = kp_db();
clips_ensure_schema($pdo);

$st = $pdo->prepare('
    SELECT c.*, e.slug AS ep_slug, e.title AS ep_title, e.cover AS ep_cover, p.slug AS pod_slug, p.title AS pod_title, p.cover AS pod_cover
    FROM episode_clips c
    JOIN episodes e ON e.id = c.episode_id
    JOIN podcasts p ON p.id = e.podcast_id
    WHERE c.id = ? LIMIT 1
');
$st->execute([$clipId]);
$clip = $st->fetch(PDO::FETCH_ASSOC);

if (!$clip) {
    http_response_code(404);
    echo '<div class="pub-container" style="padding:80px 24px;text-align:center"><h1>Clip no encontrado</h1><p><a href="/" class="pub-btn">Volver al inicio</a></p></div>';
    return;
}

$title = $clip['title'] . ' · ' . $clip['pod_title'];
$og_title = $clip['title'];
$og_description = sprintf('%s · %s (%ds)', $clip['pod_title'], $clip['ep_title'], (int)$clip['duration_secs']);
$cover = $clip['ep_cover'] ?: ($clip['pod_cover'] ?: '');
$og_image = $cover;
$epHref = '/@' . rawurlencode($clip['pod_slug']) . '/' . rawurlencode($clip['ep_slug']);
$shareUrl = kp_base_url() . '/clip/' . (int)$clip['id'];
?>
<section class="pub-section">
  <div class="pub-container" style="max-width:640px">
    <div style="background:var(--pub-surface,#fff);border:1px solid var(--pub-border,#e5e7eb);border-radius:18px;padding:24px;display:flex;flex-direction:column;gap:16px">
      <div style="display:flex;gap:16px;align-items:center">
        <?php if ($cover): ?>
          <img src="<?= e($cover) ?>" alt="" style="width:84px;height:84px;border-radius:12px;object-fit:cover;flex-shrink:0">
        <?php endif; ?>
        <div style="min-width:0">
          <div style="font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--pub-muted,#7b7984)"><?= e($clip['pod_title']) ?> · Clip (<?= (int)$clip['duration_secs'] ?>s)</div>
          <h1 style="margin:4px 0 6px;font-size:20px;color:var(--pub-text,#14131a)"><?= e($clip['title']) ?></h1>
          <div style="font-size:13px;color:var(--pub-text-2,#3d3c47)"><?= e($clip['ep_title']) ?></div>
        </div>
      </div>

      <audio controls autoplay preload="metadata" src="<?= e($clip['audio_url']) ?>" style="width:100%"></audio>

      <div style="display:flex;flex-wrap:wrap;gap:10px">
        <a class="pub-btn pub-btn-primary" href="<?= e($epHref) ?>">Escuchar episodio completo</a>
        <a class="pub-btn" href="<?= e($clip['audio_url']) ?>" download>Descargar MP3</a>
        <button type="button" class="pub-btn" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?= e($shareUrl) ?>');this.textContent='¡Enlace copiado!';">Copiar enlace</button>
      </div>
    </div>
  </div>
</section>
