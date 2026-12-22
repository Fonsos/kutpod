<?php
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../plugins/clips/clips.php';

$clipId = (int)($_GET['id'] ?? 0);
$isEmbed = !empty($_GET['embed']);
if ($isEmbed) {
    header_remove('X-Frame-Options');
    header('Content-Security-Policy: frame-ancestors *');
    header('Access-Control-Allow-Origin: *');
}

$pdo = kp_db();
clips_ensure_schema($pdo);

$st = $pdo->prepare('
    SELECT c.*, e.slug AS ep_slug, e.title AS ep_title, e.cover AS ep_cover,
           p.slug AS pod_slug, p.title AS pod_title, p.cover AS pod_cover, p.color AS pod_color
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
$accent = !empty($clip['pod_color']) ? (string)$clip['pod_color'] : '#ff5f7e';
$epHref = '/@' . rawurlencode($clip['pod_slug']) . '/' . rawurlencode($clip['ep_slug']);
$shareUrl = kp_base_url() . '/clip/' . (int)$clip['id'];
$embedUrl = $shareUrl . '?embed=1';
$iframeCode = '<iframe src="' . $embedUrl . '" width="100%" height="168" frameborder="0" scrolling="no" allow="encrypted-media"></iframe>';
$durFmt = sprintf('%d:%02d', intdiv((int)$clip['duration_secs'], 60), (int)$clip['duration_secs'] % 60);

if ($isEmbed):
?>
<!DOCTYPE html>
<html lang="<?= e(kp_detect_lang()) ?>">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?></title>
  <style>
    :root {
      color-scheme: light dark;
      --accent: <?= e($accent) ?>;
      --bg: #ffffff;
      --text: #0f172a;
      --muted: #64748b;
      --border: #e2e8f0;
      --scrub: #cbd5e1;
    }
    @media (prefers-color-scheme: dark) {
      :root {
        --bg: #0f172a;
        --text: #f8fafc;
        --muted: #94a3b8;
        --border: rgba(148,163,184,0.2);
        --scrub: rgba(148,163,184,0.28);
      }
    }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: transparent; color: var(--text); }
    .kp-clip-embed { display: flex; align-items: center; gap: 16px; background: var(--bg); border: 1px solid var(--border); border-radius: 16px; padding: 14px 18px; min-height: 148px; }
    .kp-clip-cov { width: 96px; height: 96px; border-radius: 12px; object-fit: cover; flex-shrink: 0; background: #1e293b; }
    .kp-clip-main { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 8px; }
    .kp-clip-eyebrow { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; color: var(--accent); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kp-clip-title { font-size: 16px; font-weight: 700; margin: 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kp-clip-sub { font-size: 12.5px; color: var(--muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .kp-clip-bar { display: flex; align-items: center; gap: 12px; margin-top: 2px; }
    .kp-clip-play { width: 40px; height: 40px; border-radius: 50%; border: 0; background: var(--accent); color: #fff; cursor: pointer; display: grid; place-items: center; flex-shrink: 0; }
    .kp-clip-scrub { flex: 1; height: 6px; border-radius: 999px; background: var(--scrub); cursor: pointer; position: relative; overflow: hidden; }
    .kp-clip-fill { height: 100%; width: 0%; background: var(--accent); border-radius: 999px; }
    .kp-clip-time { font-family: ui-monospace, monospace; font-size: 12px; color: var(--muted); white-space: nowrap; }
    .kp-clip-spd { border: 1px solid var(--border); background: transparent; color: var(--text); border-radius: 6px; padding: 3px 7px; font-size: 11.5px; font-weight: 600; cursor: pointer; }
  </style>
</head>
<body>
  <div class="kp-clip-embed">
    <?php if ($cover): ?><img class="kp-clip-cov" src="<?= e($cover) ?>" alt=""><?php endif; ?>
    <div class="kp-clip-main">
      <div class="kp-clip-eyebrow"><?= e($clip['pod_title']) ?> · CLIP</div>
      <h1 class="kp-clip-title"><?= e($clip['title']) ?></h1>
      <div class="kp-clip-sub"><?= e($clip['ep_title']) ?></div>
      <div class="kp-clip-bar">
        <button type="button" class="kp-clip-play" id="kpClipPlay" aria-label="Play/Pause">▶</button>
        <div class="kp-clip-scrub" id="kpClipScrub"><div class="kp-clip-fill" id="kpClipFill"></div></div>
        <span class="kp-clip-time" id="kpClipTime">0:00 / <?= e($durFmt) ?></span>
        <button type="button" class="kp-clip-spd" id="kpClipSpd">1×</span>
      </div>
    </div>
  </div>
  <audio id="kpClipAudio" preload="metadata" src="<?= e($clip['audio_url']) ?>"></audio>
  <script>
  (function(){
    var a=document.getElementById('kpClipAudio'), b=document.getElementById('kpClipPlay'),
        sc=document.getElementById('kpClipScrub'), fl=document.getElementById('kpClipFill'),
        tm=document.getElementById('kpClipTime'), sp=document.getElementById('kpClipSpd');
    var speeds=[1,1.25,1.5,2], si=0;
    function fmt(s){ s=Math.max(0,Math.floor(s||0)); return Math.floor(s/60)+':'+String(s%60).padStart(2,'0'); }
    b.onclick=function(){ if(a.paused) a.play(); else a.pause(); };
    a.onplay=function(){ b.textContent='❚❚'; };
    a.onpause=function(){ b.textContent='▶'; };
    a.onended=function(){ b.textContent='▶'; fl.style.width='0%'; };
    a.ontimeupdate=function(){
      var d=a.duration||<?= (int)$clip['duration_secs'] ?>||1, c=a.currentTime||0;
      fl.style.width=Math.min(100,(c/d)*100)+'%';
      tm.textContent=fmt(c)+' / '+fmt(d);
    };
    sc.onclick=function(e){
      var r=sc.getBoundingClientRect(), d=a.duration||<?= (int)$clip['duration_secs'] ?>||0;
      if(d>0) a.currentTime=Math.max(0,Math.min(1,(e.clientX-r.left)/r.width))*d;
    };
    sp.onclick=function(){ si=(si+1)%speeds.length; a.playbackRate=speeds[si]; sp.textContent=speeds[si]+'×'; };
  })();
  </script>
</body>
</html>
<?php
exit;
endif;
?>
<section class="pub-section">
  <div class="pub-container" style="max-width:700px">
    <div style="background:var(--pub-surface,#fff);border:1px solid var(--pub-border,#e5e7eb);border-radius:18px;padding:22px;display:flex;flex-direction:column;gap:16px">
      <div style="display:flex;align-items:center;gap:16px">
        <?php if ($cover): ?><img src="<?= e($cover) ?>" alt="" style="width:96px;height:96px;border-radius:12px;object-fit:cover;flex-shrink:0;background:#1e293b"><?php endif; ?>
        <div style="flex:1;min-width:0;display:flex;flex-direction:column;gap:6px">
          <div style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:<?= e($accent) ?>"><?= e($clip['pod_title']) ?> · CLIP</div>
          <h1 style="font-size:18px;font-weight:700;margin:0;color:var(--pub-text,#14131a)"><?= e($clip['title']) ?></h1>
          <div style="font-size:13px;color:var(--pub-muted,#7b7984)"><?= e($clip['ep_title']) ?></div>
          <div style="display:flex;align-items:center;gap:12px;margin-top:4px">
            <button type="button" id="kpClipPagePlay" style="width:40px;height:40px;border-radius:50%;border:0;background:<?= e($accent) ?>;color:#fff;cursor:pointer;display:grid;place-items:center;flex-shrink:0">▶</button>
            <div id="kpClipPageScrub" style="flex:1;height:6px;border-radius:999px;background:var(--pub-border,#cbd5e1);cursor:pointer;overflow:hidden"><div id="kpClipPageFill" style="height:100%;width:0%;background:<?= e($accent) ?>;border-radius:999px"></div></div>
            <span id="kpClipPageTime" style="font-family:ui-monospace,monospace;font-size:12px;color:var(--pub-muted,#7b7984);white-space:nowrap">0:00 / <?= e($durFmt) ?></span>
          </div>
        </div>
      </div>
      <audio id="kpClipPageAudio" preload="metadata" src="<?= e($clip['audio_url']) ?>"></audio>
      <script>
      (function(){
        var a=document.getElementById('kpClipPageAudio'), b=document.getElementById('kpClipPagePlay'),
            sc=document.getElementById('kpClipPageScrub'), fl=document.getElementById('kpClipPageFill'),
            tm=document.getElementById('kpClipPageTime'), D=<?= (int)$clip['duration_secs'] ?>;
        function fmt(s){ s=Math.max(0,Math.floor(s||0)); return Math.floor(s/60)+':'+String(s%60).padStart(2,'0'); }
        b.onclick=function(){ if(a.paused) a.play(); else a.pause(); };
        a.onplay=function(){ b.textContent='❚❚'; };
        a.onpause=a.onended=function(){ b.textContent='▶'; };
        a.ontimeupdate=function(){ var d=a.duration||D||1, c=a.currentTime||0; fl.style.width=Math.min(100,(c/d)*100)+'%'; tm.textContent=fmt(c)+' / '+fmt(d); };
        sc.onclick=function(e){ var r=sc.getBoundingClientRect(), d=a.duration||D||0; if(d>0) a.currentTime=Math.max(0,Math.min(1,(e.clientX-r.left)/r.width))*d; };
      })();
      </script>

      <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center">
        <a class="pub-btn pub-btn-primary" style="background:<?= e($accent) ?>;border-color:<?= e($accent) ?>;color:#fff" href="<?= e($epHref) ?>">Escuchar episodio completo</a>
        <a class="pub-btn" href="<?= e($clip['audio_url']) ?>" download>Descargar MP3</a>
        <button type="button" class="pub-btn" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?= e($shareUrl) ?>');this.textContent='¡Enlace copiado!';">Copiar enlace</button>
      </div>

      <div style="padding-top:10px;border-top:1px solid var(--pub-border,#e5e7eb)">
        <div style="font-size:12px;color:var(--pub-muted,#7b7984);margin-bottom:6px">Incrustar este clip en tu blog o web:</div>
        <div style="display:flex;gap:8px">
          <input type="text" readonly class="kp-vm-input" value="<?= e($iframeCode) ?>" id="kpClipEmbedInp" style="font-family:ui-monospace,monospace;font-size:12px">
          <button type="button" class="pub-btn" onclick="var i=document.getElementById('kpClipEmbedInp');i.select();navigator.clipboard&&navigator.clipboard.writeText(i.value);this.textContent='¡Copiado!';">Copiar HTML</button>
        </div>
      </div>
    </div>
  </div>
</section>
