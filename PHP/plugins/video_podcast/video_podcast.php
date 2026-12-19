<?php
declare(strict_types=1);

function vp_ensure_schema(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $pk = $driver === 'pgsql' ? 'BIGSERIAL PRIMARY KEY'
        : ($driver === 'mysql' ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');

    $pdo->exec("CREATE TABLE IF NOT EXISTS episode_media (
        id $pk,
        episode_id INTEGER NOT NULL UNIQUE,
        audio_url TEXT DEFAULT '',
        audio_size_bytes INTEGER DEFAULT 0,
        audio_duration INTEGER DEFAULT 0,
        video_source_url TEXT DEFAULT '',
        hls_manifest_url TEXT DEFAULT '',
        width INTEGER DEFAULT 0,
        height INTEGER DEFAULT 0,
        fps REAL DEFAULT 0,
        vcodec TEXT DEFAULT '',
        acodec TEXT DEFAULT '',
        video_size_bytes INTEGER DEFAULT 0,
        has_vfr INTEGER DEFAULT 0,
        include_video_in_rss INTEGER DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'pending',
        error_log TEXT DEFAULT '',
        updated_at TEXT NOT NULL DEFAULT ''
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS video_jobs (
        id $pk,
        episode_id INTEGER NOT NULL,
        input_path TEXT NOT NULL,
        status TEXT NOT NULL DEFAULT 'pending',
        attempts INTEGER NOT NULL DEFAULT 0,
        error_log TEXT DEFAULT '',
        created_at TEXT NOT NULL DEFAULT '',
        updated_at TEXT NOT NULL DEFAULT ''
    )");
}

function vp_get_episode_media(PDO $pdo, int $episodeId): ?array {
    vp_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM episode_media WHERE episode_id = ? LIMIT 1');
    $st->execute([$episodeId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function vp_enqueue_video_job(PDO $pdo, int $episodeId, string $inputPath): int {
    vp_ensure_schema($pdo);
    $now = gmdate('Y-m-d H:i:s');
    $existing = vp_get_episode_media($pdo, $episodeId);
    if ($existing) {
        $pdo->prepare("UPDATE episode_media SET status = 'pending', updated_at = ? WHERE episode_id = ?")->execute([$now, $episodeId]);
    } else {
        $pdo->prepare("INSERT INTO episode_media (episode_id, status, updated_at) VALUES (?, 'pending', ?)")->execute([$episodeId, $now]);
    }
    $st = $pdo->prepare("INSERT INTO video_jobs (episode_id, input_path, status, created_at, updated_at) VALUES (?, ?, 'pending', ?, ?)");
    $st->execute([$episodeId, $inputPath, $now, $now]);
    return (int)$pdo->lastInsertId();
}

function vp_podcast_has_video(PDO $pdo, int $podcastId): bool {
    vp_ensure_schema($pdo);
    $st = $pdo->prepare("SELECT 1 FROM episode_media em INNER JOIN episodes e ON e.id = em.episode_id WHERE e.podcast_id = ? AND em.status = 'ready' AND COALESCE(em.video_source_url, '') != '' LIMIT 1");
    $st->execute([$podcastId]);
    return (bool)$st->fetchColumn();
}

function vp_public_url(string $rawUrl): string {
    if (preg_match('#^/storage/media/video/ep_(\d+)/(.+)$#', $rawUrl, $m)) {
        return '/plugins/video_podcast/api.php?ep=' . (int)$m[1] . '&file=' . $m[2];
    }
    return $rawUrl;
}

function vp_render_video_player(array $media, string $poster = '', string $podcastSlug = ''): string {
    if (($media['status'] ?? '') !== 'ready' || empty($media['video_source_url'])) {
        return '';
    }
    $hls = htmlspecialchars(vp_public_url((string)($media['hls_manifest_url'] ?? '')), ENT_QUOTES, 'UTF-8');
    $mp4 = htmlspecialchars(vp_public_url((string)$media['video_source_url']), ENT_QUOTES, 'UTF-8');
    $cov = htmlspecialchars($poster, ENT_QUOTES, 'UTF-8');
    $rssLink = '';
    if ($podcastSlug !== '') {
        $feedUrl = htmlspecialchars('/feed/' . rawurlencode($podcastSlug) . '/video.xml', ENT_QUOTES, 'UTF-8');
        $rssLink = '<a href="' . $feedUrl . '" target="_blank" rel="noopener" style="padding:6px 10px;border-radius:8px;border:1px solid var(--pub-border,#cbd5e1);color:var(--pub-text,#14131a);text-decoration:none;font-size:12.5px;font-weight:500">RSS Video</a>';
    }
    return <<<HTML
<section class="kp-video-section" style="margin-bottom:28px;background:var(--pub-surface,#ffffff);border:1px solid var(--pub-border,rgba(20,20,30,0.1));border-radius:16px;padding:16px">
  <div style="display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px">
    <strong style="color:var(--pub-text,#14131a);font-size:14px">Video del episodio</strong>
    <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px">
      {$rssLink}
      <a href="{$mp4}" download style="padding:6px 10px;border-radius:8px;border:1px solid var(--pub-border,#cbd5e1);color:var(--pub-text,#14131a);text-decoration:none;font-size:12.5px;font-weight:500">MP4</a>
      <button type="button" id="kp-toggle-mode" style="padding:6px 12px;border-radius:8px;border:1px solid var(--pub-border,#cbd5e1);background:var(--pub-bg-2,#1e293b);color:var(--pub-text,#14131a);font-size:13px;font-weight:500;cursor:pointer">Cambiar a solo audio</button>
    </div>
  </div>
  <video id="kp-video-player" controls playsinline preload="metadata" style="display:block;width:100%;aspect-ratio:16/9;max-height:480px;border-radius:12px;background:#000;object-fit:contain" poster="{$cov}" src="{$mp4}" data-hls="{$hls}" data-mp4="{$mp4}"></video>
</section>
HTML;
}
