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

function vp_render_video_player(array $media, string $poster = ''): string {
    if (($media['status'] ?? '') !== 'ready' || empty($media['video_source_url'])) {
        return '';
    }
    $hls = htmlspecialchars((string)($media['hls_manifest_url'] ?? ''), ENT_QUOTES, 'UTF-8');
    $mp4 = htmlspecialchars((string)$media['video_source_url'], ENT_QUOTES, 'UTF-8');
    $cov = htmlspecialchars($poster, ENT_QUOTES, 'UTF-8');
    return <<<HTML
<section class="kp-video-section" style="margin-top:24px;background:rgba(15,23,42,0.55);border:1px solid rgba(148,163,184,0.18);border-radius:16px;padding:18px">
  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px">
    <strong>Video del episodio</strong>
    <button type="button" id="kp-toggle-mode" style="padding:6px 12px;border-radius:8px;border:1px solid #334155;background:#1e293b;color:#f8fafc;cursor:pointer">Cambiar a solo audio</button>
  </div>
  <video id="kp-video-player" controls playsinline preload="metadata" style="width:100%;border-radius:12px;background:#000" poster="{$cov}" src="{$mp4}" data-hls="{$hls}" data-mp4="{$mp4}"></video>
  <script>
  (function(){
    var v=document.getElementById('kp-video-player'),b=document.getElementById('kp-toggle-mode');
    if(!v)return;
    var h=v.getAttribute('data-hls'),m=v.getAttribute('data-mp4');
    if(h&&v.canPlayType('application/vnd.apple.mpegurl')){v.src=h;}
    else if(h&&window.Hls&&window.Hls.isSupported()){var p=new window.Hls();p.loadSource(h);p.attachMedia(v);}
    else if(m){v.src=m;}
    if(b){b.onclick=function(){var hide=v.style.display!=='none';v.style.display=hide?'none':'block';b.textContent=hide?'Mostrar video':'Cambiar a solo audio';};}
  })();
  </script>
</section>
HTML;
}
