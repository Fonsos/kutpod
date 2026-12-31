<?php
// pages/new-episode.php — formulario completo de episodio
require_once __DIR__ . '/../includes/helpers.php';

require_once __DIR__ . '/../includes/ffmpeg.php';
$has_ffmpeg = kp_has_ffmpeg();
$ffmpeg_cmd = kp_get_ffmpeg_cmd('ffmpeg') ?: 'ffmpeg';
$ffprobe_cmd = kp_get_ffmpeg_cmd('ffprobe') ?: 'ffprobe';

$pid = $_GET['podcast'] ?? '';
$ep_id = $_GET['id'] ?? null; // NOTE: This is actually the SLUG from the URL

$p = kp_find_podcast($pid) ?? kp_podcasts()[0];

// Fetch numeric podcast ID
$real_podcast_id = kp_one("SELECT id FROM podcasts WHERE slug = ?", [$p['id']])['id'] ?? null;

if (!$real_podcast_id || !kp_can_edit_podcast((int)$real_podcast_id)) {
    http_response_code(403);
    exit('403 · Acceso denegado');
}

$ep = null;
if ($ep_id && $real_podcast_id) {
    $ep = kp_one("SELECT * FROM episodes WHERE (slug = ? OR id = ?) AND podcast_id = ?", [$ep_id, $ep_id, $real_podcast_id]);
    if ($ep && in_array($current_user['role'] ?? '', ['author', 'host', 'collaborator'], true) && (int)($ep['created_by'] ?? 0) !== (int)($current_user['id'] ?? 0)) {
        http_response_code(403);
        exit('403 · Acceso denegado');
    }
}

// Calculate default season and episode number
$default_season = 1;
$default_number = 1;
if (!$ep && $real_podcast_id) {
    $last_ep = kp_one("SELECT season, number FROM episodes WHERE podcast_id = ? ORDER BY season DESC, number DESC LIMIT 1", [$real_podcast_id]);
    if ($last_ep) {
        $default_season = (int)$last_ep['season'];
        $default_number = (int)$last_ep['number'] + 1;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (isset($_POST['action']) && $_POST['action'] === 'delete' && $ep) {

    // 1b. Lanzar gancho de borrado de episodio (ej: borrar discusiones en foros)
    try {
      kp_do_action('episode_deleted', $ep);
    } catch(Throwable $e) {}

    // 2. Borrar de la base de datos
    $pdo = kp_db();
    $deletedTitle = $ep['title'];
    $pdo->prepare("DELETE FROM episodes WHERE id = ?")->execute([$ep['id']]);
    kp_safe_delete_media_file($ep['cover'] ?? null, (int)$ep['id']);
    kp_safe_delete_media_file($ep['transcript_url'] ?? null, (int)$ep['id']);
    kp_safe_delete_media_file($ep['chapters_url'] ?? null, (int)$ep['id']);
    
    // Auto-renumber subsequent episodes in the same season
    $pdo->prepare("UPDATE episodes SET number = number - 1 WHERE podcast_id = ? AND season = ? AND number > ?")->execute([$ep['podcast_id'], $ep['season'], $ep['number']]);
    
    kp_alert('system', 'Episodio eliminado', "El episodio '$deletedTitle' fue eliminado de {$p['title']}.", '/admin/podcast/' . urlencode($p['id']));
    setcookie('kp_flash', 'Episodio eliminado', time() + 30, '/');
    header('Location: /admin/podcast/' . urlencode($p['id'])); exit;
  }

  $pdo = kp_db();
  $title = $_POST['title'] ?? 'Sin título';
  $custom_slug = $_POST['custom_slug'] ?? '';
  $slug = $custom_slug ? kp_slugify($custom_slug) : kp_slugify(preg_replace('/#\w+/u', '', $title));
  $notes_md = $_POST['notes_md'] ?? '';
  $season = (int)($_POST['season'] ?? $default_season);
  $number = (int)($_POST['number'] ?? $default_number);
  $ep_type = $_POST['ep_type'] ?? 'full';
  $status = $_POST['status'] ?? 'draft';
  $is_podcast_premium = (int)kp_get_podcast_meta($p, 'premium_enabled', 0);
  $premium = (!$is_podcast_premium && isset($_POST['premium'])) ? 1 : 0;

  $publish_at = null;
  if (!empty($_POST['publish_at'])) {
      $ts = strtotime($_POST['publish_at']);
      if ($ts) {
          $publish_at = gmdate('Y-m-d H:i:s', $ts);
      }
  }

  $detectMime = static function (string $tmpPath): string {
      if (function_exists('finfo_open')) {
          $finfo = @finfo_open(FILEINFO_MIME_TYPE);
          if ($finfo) {
              $mime = (string)@finfo_file($finfo, $tmpPath);
              @finfo_close($finfo);
              return strtolower(trim($mime));
          }
      }
      return '';
  };

  // Handle transcript upload
  $transcript_url = $ep['transcript_url'] ?? '';
  if (!empty($_FILES['transcript']) && $_FILES['transcript']['error'] === UPLOAD_ERR_OK) {
      $ext = strtolower(pathinfo($_FILES['transcript']['name'], PATHINFO_EXTENSION));
      $mime = $detectMime($_FILES['transcript']['tmp_name']);
      $allowedTranscriptExts = ['srt', 'vtt', 'txt'];
      $allowedTranscriptMimes = ['text/plain', 'text/vtt', 'text/srt', 'application/x-subrip', ''];
      if (in_array($ext, $allowedTranscriptExts, true) && in_array($mime, $allowedTranscriptMimes, true)) {
          $dest = __DIR__ . '/../media/uploads/' . $slug . '.' . $ext;
          @mkdir(dirname($dest), 0775, true);
          if (move_uploaded_file($_FILES['transcript']['tmp_name'], $dest)) {
              $transcript_url = '/media/uploads/' . $slug . '.' . $ext;
          }
      }
  }

  // Handle manual chapters upload
  $chapters_url = $ep['chapters_url'] ?? '';
  if (!empty($_FILES['chapters']) && $_FILES['chapters']['error'] === UPLOAD_ERR_OK) {
      $ext = strtolower(pathinfo($_FILES['chapters']['name'], PATHINFO_EXTENSION));
      $mime = $detectMime($_FILES['chapters']['tmp_name']);
      $allowedChaptersMimes = ['application/json', 'text/plain', ''];
      if ($ext === 'json' && in_array($mime, $allowedChaptersMimes, true)) {
          $dest = __DIR__ . '/../media/chapters/' . $p['id'] . '/ep_' . $slug . '.json';
          @mkdir(dirname($dest), 0775, true);
          if (move_uploaded_file($_FILES['chapters']['tmp_name'], $dest)) {
              $chapters_url = '/media/chapters/' . $p['id'] . '/ep_' . $slug . '.json';
          }
      }
  } elseif (!empty($_POST['chapters_builder_present'])) {
      $rawChaps = json_decode((string)($_POST['chapters_builder_json'] ?? '[]'), true);
      if (is_array($rawChaps)) {
          $validChaps = [];
          foreach ($rawChaps as $rc) {
              $cTitle = trim((string)($rc['title'] ?? ''));
              if ($cTitle === '') continue;
              $timeStr = trim((string)($rc['time'] ?? '0:00'));
              $parts = array_map('intval', explode(':', $timeStr));
              $secs = 0;
              if (count($parts) === 3) $secs = $parts[0] * 3600 + $parts[1] * 60 + $parts[2];
              elseif (count($parts) === 2) $secs = $parts[0] * 60 + $parts[1];
              elseif (count($parts) === 1) $secs = max(0, $parts[0]);
              $item = ['startTime' => max(0, $secs), 'title' => $cTitle];
              $cUrl = trim((string)($rc['url'] ?? ''));
              $cImg = trim((string)($rc['img'] ?? ''));
              if ($cUrl !== '' && filter_var($cUrl, FILTER_VALIDATE_URL)) $item['url'] = $cUrl;
              if ($cImg !== '' && (str_starts_with($cImg, '/') || filter_var($cImg, FILTER_VALIDATE_URL))) $item['img'] = $cImg;
              $validChaps[] = $item;
          }
          if (!empty($validChaps)) {
              usort($validChaps, fn($a, $b) => $a['startTime'] <=> $b['startTime']);
              $chapDest = __DIR__ . '/../media/chapters/' . $p['id'] . '/ep_' . $slug . '.json';
              @mkdir(dirname($chapDest), 0775, true);
              file_put_contents($chapDest, json_encode(['version' => '1.2.0', 'chapters' => $validChaps], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
              $chapters_url = '/media/chapters/' . $p['id'] . '/ep_' . $slug . '.json';
          }
      }
  }

  // Same for audio
  $audio_url = $ep['audio_url'] ?? '';
  $audio_bytes = $ep['audio_bytes'] ?? 0;
  $duration_secs = $ep['duration_secs'] ?? 0;
  $client_duration = (int)($_POST['client_duration'] ?? 0);

  if (!empty($_FILES['audio']) && $_FILES['audio']['error'] === UPLOAD_ERR_OK) {
      $ext = strtolower(pathinfo($_FILES['audio']['name'], PATHINFO_EXTENSION));
      $mime = $detectMime($_FILES['audio']['tmp_name']);
      $allowedAudioExts = ['mp3', 'm4a', 'ogg', 'opus', 'wav', 'flac', 'aac'];
      $allowedAudioMimes = [
          'audio/mpeg', 'audio/mp3', 'audio/mp4', 'audio/x-m4a', 'audio/m4a',
          'audio/ogg', 'application/ogg', 'audio/opus', 'audio/wav', 'audio/x-wav',
          'audio/flac', 'audio/x-flac', 'audio/aac', 'audio/x-aac', 'video/mp4', ''
      ];
      if (in_array($ext, $allowedAudioExts, true) && in_array($mime, $allowedAudioMimes, true)) {
          $dest = __DIR__ . '/../media/audio/' . $p['id'] . '/' . $slug . '.' . $ext;
          @mkdir(dirname($dest), 0775, true);
          if (move_uploaded_file($_FILES['audio']['tmp_name'], $dest)) {
          // Codificar con FLAME (96k podcast) si está disponible y no es ya un MP3 <= 115 kbps
          if (function_exists('kp_should_encode_with_flame') && kp_should_encode_with_flame($dest, $ext)) {
              $mp3Dest = __DIR__ . '/../media/audio/' . $p['id'] . '/' . $slug . '_flame.mp3';
              if (kp_encode_mp3_with_flame($dest, $mp3Dest)) {
                  @unlink($dest);
                  $finalMp3 = __DIR__ . '/../media/audio/' . $p['id'] . '/' . $slug . '.mp3';
                  @rename($mp3Dest, $finalMp3);
                  $dest = $finalMp3;
                  $ext = 'mp3';
              }
          } elseif (in_array($ext, ['webm', 'mp4', 'ogg', 'm4a']) && $has_ffmpeg) {
              $mp3Dest = __DIR__ . '/../media/audio/' . $p['id'] . '/' . $slug . '.mp3';
              // Convertir a MP3 a 128kbps (estándar para voz)
              exec($ffmpeg_cmd . ' -y -i ' . escapeshellarg($dest) . ' -b:a 128k ' . escapeshellarg($mp3Dest) . ' 2>&1', $out, $ret);
              if ($ret === 0) {
                  unlink($dest); // borrar el archivo original
                  $dest = $mp3Dest;
                  $ext = 'mp3';
              }
          }
          
          $audio_url = '/media/audio/' . $p['id'] . '/' . $slug . '.' . $ext;
          $audio_bytes = filesize($dest);
          
          // Client duration fallback
          if ($client_duration > 0 && empty($duration_secs)) {
              $duration_secs = $client_duration;
          }

          // FFprobe metadata & chapters extraction
          if ($has_ffmpeg) {
              $probeJson = @shell_exec($ffprobe_cmd . ' -v quiet -print_format json -show_format -show_chapters ' . escapeshellarg($dest));
              if ($probeJson) {
              $probe = json_decode($probeJson, true);
              if (!empty($probe['format']['duration'])) {
                  $duration_secs = (int)round((float)$probe['format']['duration']);
              }
              // Extract chapters if present
              if (!empty($probe['chapters'])) {
                  $chaps = [];
                  foreach ($probe['chapters'] as $c) {
                      $chaps[] = [
                          'startTime' => (int)round((float)($c['start_time'] ?? 0)),
                          'title' => $c['tags']['title'] ?? 'Chapter'
                      ];
                  }
                  if (count($chaps) > 0) {
                      $chapData = [
                          'version' => '1.2.0',
                          'chapters' => $chaps
                      ];
                      $chapDest = __DIR__ . '/../media/chapters/' . $p['id'] . '/ep_' . $slug . '.json';
                      @mkdir(dirname($chapDest), 0775, true);
                      file_put_contents($chapDest, json_encode($chapData, JSON_UNESCAPED_UNICODE));
                      $chapters_url = '/media/chapters/' . $p['id'] . '/ep_' . $slug . '.json';
                  }
              }
              }
          }

          if ($duration_secs <= 0) {
              $duration_secs = kp_extract_audio_duration($dest);
          }
          }
      }
  }

  // Handle cover upload
  $cover_url = $ep['cover'] ?? '';
  if (!empty($_FILES['cover']) && $_FILES['cover']['error'] === UPLOAD_ERR_OK) {
      $ext = strtolower(pathinfo($_FILES['cover']['name'], PATHINFO_EXTENSION) ?: 'jpg');
      $dest = __DIR__ . '/../media/covers/' . $p['id'] . '/ep_' . $slug . '.' . $ext;
      @mkdir(dirname($dest), 0775, true);
      if (move_uploaded_file($_FILES['cover']['tmp_name'], $dest)) {
          $cover_url = '/media/covers/' . $p['id'] . '/ep_' . $slug . '.' . $ext;
      }
  }

  // Opcional: escribir etiquetas ID3v2 en MP3 local (sin recodificar)
  $shouldWriteId3 = !empty($_POST['write_id3_tags']) && $has_ffmpeg;
  if ($shouldWriteId3 && $audio_url !== '') {
      $audioLocal = '';
      if (preg_match('#^/r/[^/]+/[^/]+/audio\.mp3$#i', $audio_url)) {
          $candAudio = __DIR__ . '/../media/audio/' . $p['id'] . '/' . $slug . '.mp3';
          if (is_file($candAudio)) $audioLocal = $candAudio;
      } elseif (str_starts_with($audio_url, '/media/audio/')) {
          $candAudio = __DIR__ . '/..' . parse_url($audio_url, PHP_URL_PATH);
          if (is_file($candAudio)) $audioLocal = $candAudio;
      }
      if ($audioLocal !== '' && kp_write_mp3_id3_tags($audioLocal, [
          'title'  => $title,
          'album'  => $p['title'] ?? '',
          'artist' => $p['author'] ?: ($p['publisher'] ?? ''),
          'track'  => $number,
          'disc'   => $season,
          'cover'  => $cover_url ?: ($p['cover'] ?? ''),
          'year'   => $published_at ? date('Y', strtotime($published_at)) : date('Y'),
      ])) {
          $audio_bytes = filesize($audioLocal) ?: $audio_bytes;
      }
  }

  $persons_input = $_POST['_persons_sel'] ?? [];
  $persons_json = null;
  if (!empty($persons_input)) {
      $persons_list = [];
      foreach ($persons_input as $u_id) {
          $u_id = (int)$u_id;
          $role = $_POST['person_role_' . $u_id] ?? 'guest';
          $u_data = kp_one("SELECT name, avatar, url, bio FROM users WHERE id = ?", [$u_id]);
          if ($u_data) {
              $persons_list[] = [
                  'id' => $u_id,
                  'name' => $u_data['name'],
                  'avatar' => $u_data['avatar'] ?? '',
                  'url' => $u_data['url'] ?? '',
                  'bio' => $u_data['bio'] ?? '',
                  'role' => $role
              ];
          }
      }
      $persons_json = json_encode($persons_list, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  }

  $location_name = trim($_POST['location_name'] ?? $_POST['ep_location'] ?? '');
  $lat = null;
  $lon = null;
  if (!empty($_POST['ep_latlon'])) {
      $parts = explode(',', $_POST['ep_latlon']);
      if (count($parts) === 2 && is_numeric(trim($parts[0])) && is_numeric(trim($parts[1]))) {
          $lat = (float)trim($parts[0]);
          $lon = (float)trim($parts[1]);
      }
  }

  $was_published = false;
  if ($ep) {
      $published_at = $ep['published_at'] ?? null;
      if ($status === 'published' && empty($published_at)) {
          $published_at = $publish_at ?: gmdate('Y-m-d H:i:s');
      }
      $pdo->prepare("UPDATE episodes SET title=?, slug=?, notes_md=?, season=?, number=?, ep_type=?, status=?, transcript_url=?, chapters_url=?, audio_url=?, audio_bytes=?, duration_secs=?, cover=?, publish_at=?, published_at=?, persons_json=?, premium=?, location_name=?, lat=?, lon=?, updated_at=datetime('now') WHERE id=?")
          ->execute([$title, $slug, $notes_md, $season, $number, $ep_type, $status, $transcript_url, $chapters_url, $audio_url, $audio_bytes, $duration_secs, $cover_url, $publish_at, $published_at, $persons_json, $premium, $location_name, $lat, $lon, $ep['id']]);
      $episode_id = $ep['id'];
      $was_published = $ep['status'] === 'published';
  } else {
      $published_at = ($status === 'published') ? ($publish_at ?: gmdate('Y-m-d H:i:s')) : null;
      $pdo->prepare("INSERT INTO episodes (podcast_id, guid, title, slug, notes_md, season, number, ep_type, status, transcript_url, chapters_url, audio_url, audio_bytes, duration_secs, cover, publish_at, published_at, persons_json, premium, location_name, lat, lon) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
          ->execute([$real_podcast_id, bin2hex(random_bytes(8)), $title, $slug, $notes_md, $season, $number, $ep_type, $status, $transcript_url, $chapters_url, $audio_url, $audio_bytes, $duration_secs, $cover_url, $publish_at, $published_at, $persons_json, $premium, $location_name, $lat, $lon]);
      $episode_id = (int)$pdo->lastInsertId();
  }

  // Lanzar gancho para que los plugins procesen el guardado del episodio
  kp_do_action('episode_saved', (int)$episode_id, $_POST);

  // Encolar transcripción automática con Whisper si el episodio tiene audio, no tiene transcript_url y está activado
  if ($transcript_url === '' && $audio_url !== '') {
      require_once __DIR__ . '/../includes/transcript.php';
      if (kp_transcript_episode_allowed($pdo, (int)$real_podcast_id) && kp_transcript_find_whisper() !== '' && kp_transcript_find_model() !== '') {
          kp_transcript_enqueue($pdo, 'episode', (int)$episode_id, $audio_url, $p['lang'] ?? 'auto');
      }
  }

  // Plugin Video Podcasts: eliminar video si se solicitó, o guardar video maestro y encolar
  if (function_exists('kp_plugin_is_active') && kp_plugin_is_active('video_podcast')) {
      require_once __DIR__ . '/../plugins/video_podcast/video_podcast.php';
      vp_ensure_schema($pdo);
      if (!empty($_POST['delete_video'])) {
          $pdo->prepare("DELETE FROM episode_media WHERE episode_id = ?")->execute([(int)$episode_id]);
          $pdo->prepare("DELETE FROM video_jobs WHERE episode_id = ?")->execute([(int)$episode_id]);
          $epVideoDir = __DIR__ . '/../storage/media/video/ep_' . (int)$episode_id;
          if (is_dir($epVideoDir)) {
              $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($epVideoDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
              foreach ($it as $fi) {
                  $fi->isDir() ? @rmdir($fi->getPathname()) : @unlink($fi->getPathname());
              }
              @rmdir($epVideoDir);
          }
      } else {
          $incVideoRss = !empty($_POST['include_video_in_rss']) ? 1 : 0;
          if (!empty($_FILES['video']['name']) && ($_FILES['video']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
              $vExt = strtolower(pathinfo((string)$_FILES['video']['name'], PATHINFO_EXTENSION));
              if (in_array($vExt, ['mp4', 'mov', 'mkv', 'webm', 'm4v'], true)) {
                  $vDir = __DIR__ . '/../storage/media/video_uploads';
                  if (!is_dir($vDir)) {
                      @mkdir($vDir, 0775, true);
                  }
                  $vDest = $vDir . '/ep_' . (int)$episode_id . '_' . time() . '.' . $vExt;
                  if (move_uploaded_file((string)$_FILES['video']['tmp_name'], $vDest)) {
                      vp_enqueue_video_job($pdo, (int)$episode_id, $vDest);
                  }
              }
          }
          $existingVm = vp_get_episode_media($pdo, (int)$episode_id);
          if ($existingVm) {
              $pdo->prepare("UPDATE episode_media SET include_video_in_rss = ?, updated_at = ? WHERE episode_id = ?")
                  ->execute([$incVideoRss, gmdate('Y-m-d H:i:s'), (int)$episode_id]);
          } elseif ($incVideoRss) {
              $pdo->prepare("INSERT INTO episode_media (episode_id, include_video_in_rss, status, updated_at) VALUES (?, ?, 'pending', ?)")
                  ->execute([(int)$episode_id, $incVideoRss, gmdate('Y-m-d H:i:s')]);
          }
      }
  }

  if ($status === 'published' && !$was_published) {
      $domain = kp_setting('instance_domain', $_SERVER['HTTP_HOST'] ?? 'localhost');
      $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
      $feed_url = kp_canonical_feed_url($p['id'] ?? '');
      $ep_url = $protocol . $domain . '/@' . ($p['id'] ?? '') . '/' . $slug;
      kp_notify_websub($feed_url);

      kp_alert('system', 'Episodio publicado', "El episodio '$title' se ha publicado en la red.", $ep_url);

      // Lanzar gancho de publicación de episodio (ej: auto-postear en foros)
      try {
          kp_do_action('episode_published', (int)$episode_id, (int)$real_podcast_id, $title, $notes_md, $ep_url);
      } catch (Throwable $e) {}
  }

  require_once __DIR__ . '/../includes/cache.php';
  kp_cache_clear();

  setcookie('kp_flash', 'Episodio guardado exitosamente', time() + 30, '/');
  header('Location: /admin/podcast/' . urlencode($p['id'])); exit;
}

$sections = [
  's2-1' => __('ep_audio_meta', 'Archivo & metadatos'),
  's2-2' => __('ep_notes', 'Notas (Markdown)'),
  's2-3' => __('ep_premium_loc', 'Premium & ubicación'),
  's2-4' => __('ep_transcripts_chapters', 'Transcripción & capítulos'),
  's2-5' => __('ep_advanced', 'Avanzados'),
];
$epHeading = $ep ? __('ep_edit_episode', 'Editar episodio') : __('ep_new_episode', 'Nuevo episodio');
$crumbs = [
  [__('nav_podcasts', 'Podcasts'), admin_url('podcasts')],
  [$p['title'], admin_url('podcast/' . urlencode($p['id']))],
  [$p['title'] . ' · ' . $epHeading, null],
];
$title = $p['title'] . ' · ' . $epHeading;
?>
<form method="POST" enctype="multipart/form-data" class="form-episode">
  <?= kp_csrf_field() ?>
  <input type="hidden" name="client_duration" id="client_duration" value="0">
  <div class="page-head">
    <div>
      <h1 class="page-title"><?= $ep ? __('ep_edit_episode', 'Editar episodio') : __('ep_new_episode', 'Nuevo episodio') ?></h1>
      <p class="page-sub"><?= __('ep_for_prefix', 'Para') ?> <strong><?= e($p['title']) ?></strong> · @<?= e($p['id']) ?>@<?= e(kp_handle_domain()) ?></p>
    </div>
    <div class="row" style="gap:8px;flex-wrap:wrap">
      <button class="btn btn-primary" type="submit" name="status" value="published"><?= icon('upload',13) ?> <?= ($ep && ($ep['status'] ?? '') === 'published') ? __('save_changes', 'Guardar Cambios') : __('ep_publish_btn', 'Publicar') ?></button>
      <button class="btn" type="submit" name="status" value="scheduled"><?= icon('check',13) ?> <?= __('ep_schedule_btn', 'Programar') ?></button>
      <button class="btn" type="submit" name="status" value="draft"><?= icon('file',13) ?> <?= ($ep['status'] ?? '') === 'published' ? __('ep_unpublish_btn', 'Despublicar (A borrador)') : __('ep_draft_btn', 'Guardar Borrador') ?></button>
      <?php if ($ep && ($ep['status'] ?? '') === 'published'): ?>
        <a class="btn" href="/@<?= e($p['slug'] ?? $p['id']) ?>/<?= e($ep['slug'] ?? $ep['id']) ?>" target="_blank" rel="noopener"><?= icon('externalLink',13) ?> <?= __('ep_go_to_episode', 'Ir al Episodio') ?></a>
      <?php endif; ?>
      <a class="btn" href="/admin/podcast?id=<?= e($p['id']) ?>"><?= __('cancel', 'Cancelar') ?></a>
      <?php if ($ep): ?>
        <button class="btn btn-danger" style="color:var(--red,#ef4444);border:1px solid var(--red,#ef4444)" type="submit" name="action" value="delete" onclick="return confirm('<?= e(__('ep_confirm_delete', '¿Estás seguro de que quieres eliminar este episodio permanentemente?')) ?>')"><?= icon('x',13) ?> <?= __('delete', 'Eliminar') ?></button>
      <?php endif; ?>
    </div>
  </div>

  <?php
    $epIcons = ['s2-1'=>'headphones','s2-2'=>'edit','s2-3'=>'mapPin','s2-4'=>'file','s2-5'=>'settings'];
    $firstEpSec = array_key_first($sections);
  ?>
  <div class="kp-pref-shell" data-auto-tabs="1">
    <div class="kp-pref-tabs-wrap">
      <nav class="kp-pref-tabs" role="tablist">
        <?php foreach ($sections as $a => $l):
          $cleanLbl = html_entity_decode((string)$l, ENT_QUOTES, 'UTF-8');
          $ico = $epIcons[$a] ?? 'settings';
        ?>
          <a href="#<?= e($a) ?>" class="kp-pref-tab <?= $a === $firstEpSec ? 'active' : '' ?>" data-tab="<?= e($a) ?>" role="tab"><?= icon($ico, 14) ?> <span><?= e($cleanLbl) ?></span></a>
        <?php endforeach; ?>
      </nav>
      <div class="kp-pref-select-wrap">
        <select class="select kp-pref-select" aria-label="<?= __('ep_sections', 'Secciones') ?>">
          <?php foreach ($sections as $a => $l): ?>
            <option value="<?= e($a) ?>"><?= e(html_entity_decode((string)$l, ENT_QUOTES, 'UTF-8')) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

      <!-- 2.1 Archivo & metadatos -->
      <section id="s2-1" class="card card-lg kp-pref-panel active" data-panel="s2-1">
        <header class="section-head"><h2><?= __('ep_audio_meta_title', 'Archivo de audio & metadatos') ?></h2></header>
        <div class="tab-strip" role="tablist">
          <button type="button" class="tab active" data-source="upload"><?= icon('upload',13) ?> <?= __('ep_upload_file', 'Subir archivo') ?></button>
          <button type="button" class="tab" data-source="record"><?= icon('mic',13) ?> <?= __('ep_record', 'Grabar') ?></button>
          <button type="button" class="tab" data-source="url"><?= icon('globe',13) ?> <?= __('ep_from_url', 'Desde URL') ?></button>
        </div>
        <div class="source-panel" data-panel="upload">
          <label for="audio" style="display:block;border:2px dashed var(--border);border-radius:14px;padding:36px;text-align:center;cursor:pointer">
            <?= icon('upload',32) ?>
            <div id="audio-filename" style="margin-top:12px;font-weight:500"><?= __('ep_drag_audio', 'Arrastra tu MP3/WAV aquí') ?></div>
            <div class="help" style="margin-top:4px"><?= __('ep_audio_help', 'o haz click · máx. 500MB · también vía Kut Editor / Hindenburg Pro / API') ?></div>
            <input id="audio" type="file" name="audio" accept="audio/mpeg,audio/mp3,audio/wav,audio/x-m4a" hidden>
          </label>
          <div id="audio-preview-container" hidden style="margin-top:14px;background:var(--surface-2);border-radius:10px;padding:12px;border:1px solid var(--border)">
            <audio id="audio-preview" controls style="width:100%;height:40px;border-radius:8px"></audio>
            <button type="button" class="btn btn-ghost" onclick="document.getElementById('audio').value=''; document.getElementById('audio').dispatchEvent(new Event('change'));" style="margin-top:8px;color:var(--red);padding:4px 8px"><?= icon('x',13) ?> <?= __('ep_discard_audio', 'Descartar audio') ?></button>
          </div>
        </div>
        <div class="source-panel" data-panel="record" hidden>
          <div class="recorder" style="display:flex;flex-direction:column;align-items:center;justify-content:center;padding:26px 20px;gap:12px;background:var(--surface-2);border-radius:14px;border:1px solid var(--border);text-align:center">
            <div class="recorder-time tabular" style="font-size:26px;font-family:ui-monospace,monospace;font-weight:600;color:var(--text);letter-spacing:.05em">00:00</div>
            <div id="rec-status-label" style="font-size:13px;color:var(--text-3)"><?= __('ep_press_to_record', 'Pulsa para iniciar la grabación') ?></div>
            
            <div style="display:flex;align-items:center;justify-content:center;gap:16px;margin:4px 0">
              <button type="button" class="rec-btn-circle record-btn" id="record-btn-trigger" title="<?= __('ep_start_recording', 'Iniciar grabación') ?>">
                <svg id="recIconMic" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" y1="19" x2="12" y2="22"/></svg>
                <svg id="recIconStop" width="24" height="24" viewBox="0 0 24 24" fill="currentColor" style="display:none"><rect x="5" y="5" width="14" height="14" rx="2"/></svg>
              </button>
            </div>
            
            <div class="recorder-meter" style="width:100%;max-width:340px;height:6px;background:var(--surface-3);border-radius:999px;overflow:hidden">
              <span style="display:block;width:0%;height:100%;background:var(--accent);transition:width 120ms"></span>
            </div>
          </div>
        </div>
        <div class="source-panel" data-panel="url" hidden>
          <div class="field"><label class="label"><?= __('ep_audio_url_label', 'URL del audio') ?></label><input class="input" type="url" name="audio_url" placeholder="https://cdn.ejemplo.com/ep.mp3"></div>
        </div>

        <?php if (function_exists('kp_plugin_is_active') && kp_plugin_is_active('video_podcast')):
          require_once __DIR__ . '/../plugins/video_podcast/video_podcast.php';
          $vpPdo = (isset($pdo) && $pdo instanceof PDO) ? $pdo : kp_db();
          $vpMediaRow = (!empty($ep['id'])) ? vp_get_episode_media($vpPdo, (int)$ep['id']) : null;
        ?>
        <div style="margin-top:18px;padding:16px;border-radius:12px;background:var(--surface-2);border:1px solid var(--border)">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:10px">
            <strong>Video Podcast (opcional)</strong>
            <?php if ($vpMediaRow): ?>
              <span class="badge" style="font-size:11px;text-transform:uppercase"><?= e((string)($vpMediaRow['status'] ?? 'pending')) ?></span>
            <?php endif; ?>
          </div>
          <label for="video" style="display:block;border:1.5px dashed var(--border);border-radius:10px;padding:18px;text-align:center;cursor:pointer;transition:border-color .15s ease,background .15s ease">
            <div id="video-filename" style="font-weight:500;font-size:14px">Arrastra o selecciona tu video maestro (MP4 / MOV / MKV / WEBM)</div>
            <div class="help" style="margin-top:4px">Se procesará en segundo plano con <code>cli/video_worker.php</code> para generar MP4 + HLS y audio derivativo.</div>
            <input id="video" type="file" name="video" accept="video/mp4,video/quicktime,video/x-matroska,video/webm,.mp4,.mov,.mkv,.webm,.m4v" hidden>
          </label>
          <div id="kp-upload-progress" hidden style="margin-top:12px;padding:10px 12px;border-radius:8px;background:var(--surface,rgba(255,255,255,0.04));border:1px solid var(--border)">
            <div style="display:flex;justify-content:space-between;align-items:center;font-size:12.5px;margin-bottom:6px;gap:8px">
              <span id="kp-upload-status" style="font-weight:600">Subiendo archivo...</span>
              <span id="kp-upload-eta" class="tabular" style="color:var(--text-3)">Calculando...</span>
            </div>
            <div style="width:100%;height:8px;border-radius:999px;background:var(--surface-3,rgba(148,163,184,0.2));overflow:hidden">
              <div id="kp-upload-bar" style="width:0%;height:100%;background:var(--accent,#ea580c);transition:width 120ms linear"></div>
            </div>
            <div id="kp-upload-detail" class="help tabular" style="margin-top:5px;font-size:12px">0%</div>
          </div>
          <label style="display:flex;align-items:center;gap:8px;margin-top:12px;font-size:13px;cursor:pointer">
            <input type="checkbox" name="include_video_in_rss" value="1" <?= !empty($vpMediaRow['include_video_in_rss']) ? 'checked' : '' ?>>
            <span>Incluir video en el feed RSS principal (por defecto desactivado para no romper clientes de solo audio)</span>
          </label>
          <?php if (!empty($p['id'])):
            $vpFeedUrl = kp_base_url() . '/feed/' . rawurlencode($p['id']) . '/video.xml';
          ?>
          <div style="display:flex;align-items:center;gap:8px;margin-top:8px;font-size:12.5px;color:var(--text-3);flex-wrap:wrap">
            <span>Feed RSS dedicado de video: <code id="vp-rss-url"><?= e($vpFeedUrl) ?></code></span>
            <button type="button" class="btn btn-ghost" style="padding:3px 8px;font-size:12px" onclick="navigator.clipboard&&navigator.clipboard.writeText('<?= e($vpFeedUrl) ?>');this.textContent='¡Copiado!';var b=this;setTimeout(function(){b.textContent='Copiar';},1800);">Copiar</button>
          </div>
          <?php endif; ?>
          <?php if (!empty($vpMediaRow['error_log'])): ?>
            <div class="help" style="margin-top:8px;color:var(--red)"><?= e((string)$vpMediaRow['error_log']) ?></div>
          <?php endif; ?>
          <?php if ($vpMediaRow && !empty($ep['id'])): ?>
            <div style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:10px">
              <?php if (($vpMediaRow['status'] ?? '') === 'ready'): ?>
                <a class="btn" style="font-size:12.5px;padding:6px 12px;text-decoration:none" href="/plugins/video_podcast/api.php?action=export&ep=<?= (int)$ep['id'] ?>">📦 Exportar Spotify / YouTube (ZIP)</a>
              <?php elseif (in_array($vpMediaRow['status'] ?? '', ['pending', 'processing'], true)): ?>
                <span id="vp-live-status" class="help" style="color:var(--accent)">⏳ Procesando video en segundo plano...</span>
                <script>
                (function(){
                  var epId = <?= (int)$ep['id'] ?>;
                  var t = setInterval(function(){
                    fetch('/plugins/video_podcast/api.php?action=status&ep=' + epId)
                      .then(function(r){ return r.json(); })
                      .then(function(d){
                        if (d && (d.status === 'ready' || d.status === 'failed')) {
                          clearInterval(t);
                          location.reload();
                        }
                      }).catch(function(){});
                  }, 5000);
                })();
                </script>
              <?php endif; ?>
              <button type="submit" name="delete_video" value="1" class="btn btn-ghost" style="font-size:12.5px;padding:6px 10px;color:var(--red)" onclick="return confirm('¿Eliminar el video de este episodio? (El audio principal se conservará)');">Eliminar video</button>
            </div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="grid-12" style="margin-top:18px">
          <div class="field span-4 col">
            <label class="label"><?= __('ep_cover_label', 'Portada del episodio') ?></label>
            <label for="ep_cover" id="ep_cover_label" style="display:block;aspect-ratio:1;border-radius:12px;background:var(--surface-2);border:1px dashed var(--border);display:grid;place-items:center;color:var(--text-3);cursor:pointer;background-size:cover;background-position:center;<?= !empty($ep['cover']) ? 'background-image:url('.e($ep['cover']).');' : '' ?>">
              <?= empty($ep['cover']) ? icon('image',28) : '' ?>
            </label>
            <input id="ep_cover" type="file" name="cover" accept="image/png,image/jpeg,image/gif,image/webp" hidden>
            <div class="help" style="margin-top:6px"><?= __('ep_cover_help', 'Hereda la del show si la dejas vacía.') ?></div>
            <button id="ep_cover-cancel" type="button" class="btn btn-ghost" style="margin-top:8px;font-size:12px;display:none;color:var(--red);align-self:flex-start;"><?= icon('x',12) ?> <?= __('ep_cancel_selection', 'Cancelar selección') ?></button>
          </div>
          <div class="col span-8" style="display:flex;flex-direction:column;gap:22px">
            <div class="field">
              <label class="label">Permalink</label>
              <div style="display:flex;align-items:center;background:var(--surface-2);border:1px solid var(--border);border-radius:8px;padding:0 12px;overflow:hidden;width:100%">
                <span class="muted" style="font-size:14px;white-space:nowrap;user-select:none"><?= (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . e(kp_setting('instance_domain', $_SERVER['HTTP_HOST'] ?? '')) ?>/@<?= e($p['slug'] ?? $p['id']) ?>/</span>
                <input type="text" id="permalink_input" name="custom_slug" class="input" value="<?= e($ep['slug'] ?? '') ?>" style="border:none;background:transparent;padding-left:4px;width:100%;font-weight:600;box-shadow:none;outline:none" placeholder="titulo-del-episodio">
                <button type="button" class="btn btn-ghost" id="btn-copy-url" style="border:none;padding:8px;margin-left:4px;cursor:pointer;display:flex;align-items:center;background:transparent" title="<?= __('ep_copy_full_url', 'Copiar URL completa') ?>">
                  <?= icon('copy', 14) ?>
                </button>
              </div>
            </div>
            <div class="field">
              <label class="label"><?= __('ep_title_label', 'Título') ?> <span class="req">*</span></label>
              <input class="input" name="title" required placeholder="<?= __('ep_title_placeholder', 'Ej: Entrevista a John Doe') ?>" value="<?= e($ep['title'] ?? '') ?>" style="font-size:16px;font-weight:500" oninput="if(!manualSlug) { const s = slugify(this.value); document.getElementById('permalink_input').value = s; const emb = document.getElementById('embed_slug_input'); if(emb) emb.value = s; }">
            </div>
            <div class="field">
              <div class="grid-12">
                <div class="field span-2"><div class="label"><?= __('ep_season', 'Temporada') ?></div><input type="number" name="season" class="input" value="<?= e($ep['season'] ?? $default_season) ?>"></div>
                <div class="field span-2"><div class="label"><?= __('ep_episode', 'Episodio') ?></div><input type="number" name="number" class="input" value="<?= e($ep['number'] ?? $default_number) ?>"></div>
                <div class="field span-3"><div class="label"><?= __('ep_type', 'Tipo') ?></div>
                  <select class="select" name="ep_type">
                    <option value="full" <?= ($ep['ep_type']??'')==='full'?'selected':'' ?>><?= __('ep_type_full', 'Full (Completo)') ?></option>
                    <option value="trailer" <?= ($ep['ep_type']??'')==='trailer'?'selected':'' ?>><?= __('ep_type_trailer', 'Trailer') ?></option>
                    <option value="bonus" <?= ($ep['ep_type']??'')==='bonus'?'selected':'' ?>><?= __('ep_type_bonus', 'Bonus (Extra)') ?></option>
                  </select>
                </div>
                <div class="field span-5"><label class="label"><?= __('ep_publish_date', 'Publicación') ?></label><input class="input" type="datetime-local" id="publish_at_input" name="publish_at" value="<?= e(isset($ep['publish_at']) && $ep['publish_at'] ? date('Y-m-d\TH:i', kp_db_strtotime($ep['publish_at'])) : '') ?>"></div>
              </div>
            </div>
            <div class="field">
              <label class="label"><?= __('ep_persons_title', 'Personas (Host, Invitados)') ?></label>
              <div style="font-size:12px;color:var(--text-3);margin-bottom:6px"><?= __('ep_persons_help', 'Selecciona quién participa en este episodio. Se añadirán etiquetas <code>&lt;podcast:person&gt;</code> al RSS.') ?></div>
              <?php
              $all_users = kp_q("SELECT id, name, avatar FROM users ORDER BY name");
              $ep_persons = !empty($ep['persons_json']) ? json_decode($ep['persons_json'], true) : [];
              $ep_person_ids = [];
              foreach ($ep_persons as $p_j) {
                  $ep_person_ids[$p_j['id']] = $p_j['role'] ?? 'guest';
              }
              if (!$ep && isset($current_user['id'])) {
                  $ep_person_ids[$current_user['id']] = 'host';
              }
              ?>
              <div style="display:flex;flex-wrap:wrap;gap:12px;background:var(--surface-2);padding:12px;border-radius:10px;border:1px solid var(--border);max-height:200px;overflow-y:auto">
                <?php foreach ($all_users as $u_row): 
                  $is_sel = isset($ep_person_ids[$u_row['id']]);
                  $role = $is_sel ? $ep_person_ids[$u_row['id']] : 'guest';
                ?>
                  <label style="display:flex;align-items:center;gap:8px;background:var(--surface);padding:6px 12px;border-radius:20px;border:1px solid <?= $is_sel ? 'var(--accent)' : 'var(--border)' ?>;cursor:pointer;user-select:none">
                    <input type="checkbox" name="_persons_sel[]" value="<?= $u_row['id'] ?>" onchange="this.parentNode.style.borderColor = this.checked ? 'var(--accent)' : 'var(--border)'; this.nextElementSibling.nextElementSibling.nextElementSibling.disabled = !this.checked;" <?= $is_sel ? 'checked' : '' ?> hidden>
                    <div style="width:24px;height:24px;border-radius:50%;overflow:hidden;background:var(--border);display:flex;align-items:center;justify-content:center;color:var(--text-3);font-size:10px;font-weight:bold">
                      <?php if($u_row['avatar']): ?><img src="<?= e($u_row['avatar']) ?>" style="width:100%;height:100%;object-fit:cover"><?php else: ?><?= substr($u_row['name'], 0, 1) ?><?php endif; ?>
                    </div>
                    <span style="font-size:13px;font-weight:500"><?= e($u_row['name']) ?></span>
                    <select name="person_role_<?= $u_row['id'] ?>" style="font-size:11px;padding:2px;border-radius:4px;border:none;background:var(--surface-2);cursor:pointer" <?= $is_sel ? '' : 'disabled' ?>>
                      <option value="host" <?= $role === 'host' ? 'selected' : '' ?>>Host</option>
                      <option value="guest" <?= $role === 'guest' ? 'selected' : '' ?>>Guest</option>
                    </select>
                  </label>
                <?php endforeach; ?>
              </div>
            </div>
            <div class="field">
              <label class="label"><?= __('ep_embed_player', 'Reproductor embebido') ?></label>
              <div style="display:flex;align-items:center;background:var(--surface-2);border:1px solid var(--border);border-radius:8px;padding:0 12px;overflow:hidden;width:100%">
                <span class="muted" style="font-size:14px;white-space:nowrap;user-select:none"><?= (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . e(kp_setting('instance_domain', $_SERVER['HTTP_HOST'] ?? '')) ?>/embed/@<?= e($p['slug'] ?? $p['id']) ?>/</span>
                <input type="text" id="embed_slug_input" readonly class="input" value="<?= e($ep['slug'] ?? '') ?>" style="border:none;background:transparent;padding-left:4px;width:100%;font-weight:600;box-shadow:none;outline:none;cursor:default" placeholder="titulo-del-episodio">
                <button type="button" class="btn btn-ghost" id="btn-copy-embed" style="border:none;padding:8px;margin-left:4px;cursor:pointer;display:flex;align-items:center;background:transparent" title="<?= __('ep_copy_iframe_code', 'Copiar código iframe del reproductor embebido') ?>">
                  <?= icon('copy', 14) ?>
                </button>
              </div>
              <div class="help" style="margin-top:6px"><?= __('ep_embed_help', 'Copia el código iframe para incrustar el reproductor en páginas web externas o blogs.') ?></div>
            </div>
          </div>
        </div>
      </section>

      <!-- 2.2 Notas Markdown -->
      <section id="s2-2" class="card card-lg kp-pref-panel" data-panel="s2-2">
        <header class="section-head">
          <h2><?= __('ep_notes_title', 'Notas del episodio') ?></h2>
          <div class="tab-strip md-tabs">
            <button type="button" class="tab active" data-md="edit"><?= __('ep_edit', 'Editar') ?></button>
            <button type="button" class="tab" data-md="preview"><?= __('ep_preview', 'Vista previa') ?></button>
            <button type="button" class="tab" data-md="split"><?= __('ep_split', 'Dividida') ?></button>
          </div>
        </header>
        <div class="md-toolbar">
          <button type="button" data-md-cmd="bold"><strong>B</strong></button>
          <button type="button" data-md-cmd="italic"><em>I</em></button>
          <button type="button" data-md-cmd="h2">H2</button>
          <button type="button" data-md-cmd="link">🔗</button>
          <button type="button" data-md-cmd="list">• lista</button>
          <button type="button" data-md-cmd="quote">❝</button>
          <button type="button" data-md-cmd="code">{ }</button>
        </div>
        <div class="md-editor">
          <textarea class="textarea md-source" name="notes_md" style="min-height:280px" placeholder="<?= __('ep_notes_placeholder', 'Escribe aquí las notas del episodio. Puedes usar Markdown.') ?>" oninput="updatePreview(this.value)"><?= e($ep['notes_md'] ?? '') ?></textarea>
          <div class="md-preview prose" hidden></div>
        </div>
        <div class="md-foot">
          <span class="help"><span class="md-count">0</span> <?= __('ep_chars_supported_md', 'caracteres · Soporta Markdown estándar + tablas + footnotes.') ?></span>
        </div>
      </section>

      <!-- 2.3 Premium & ubicación -->
      <section id="s2-3" class="card card-lg kp-pref-panel" data-panel="s2-3">
        <header class="section-head"><h2><?= __('ep_premium_loc_title', 'Premium & ubicación') ?></h2></header>
        <?php $is_podcast_premium = (int)kp_get_podcast_meta($p, 'premium_enabled', 0); ?>
        <label class="toggle-row">
          <span><strong><?= __('ep_premium_episode', 'Episodio Premium') ?></strong><br>
            <span class="help">
              <?php if ($is_podcast_premium): ?>
                <?= __('ep_podcast_is_premium', 'El podcast completo está marcado como Premium. Todos los episodios son premium.') ?>
              <?php else: ?>
                <?= __('ep_only_subscribers', 'Solo accesible para suscriptores.') ?>
              <?php endif; ?>
            </span>
          </span>
          <label class="toggle">
            <input type="checkbox" name="premium" value="1" <?= ($is_podcast_premium || ($ep && (int)$ep['premium'])) ? 'checked' : '' ?> <?= $is_podcast_premium ? 'disabled' : '' ?>>
            <span class="toggle-track"></span>
          </label>
        </label>
        <div class="field-row" style="margin-top:14px; border-top:1px solid var(--border); padding-top:14px">
          <div class="field">
            <label class="label"><?= __('ep_price_monthly_label', 'Precio de suscripción mensual del podcast (USD)') ?></label>
            <input class="input tabular" type="number" min="0" step="0.01" name="premium_price" value="<?= e(kp_get_podcast_meta($p, 'premium_price', 5.00)) ?>">
            <span class="help" style="margin-top:4px; display:inline-block"><?= __('ep_price_monthly_help', 'Precio mensual estándar.') ?></span>
          </div>
          <?php $premium_price_year = (float)kp_get_podcast_meta($p, 'premium_price_year', 0.00); ?>
          <div class="field">
            <label class="label"><?= __('ep_price_annual_label', 'Precio de suscripción anual del podcast (USD)') ?></label>
            <input class="input tabular" type="number" min="0" step="0.01" name="premium_price_year" value="<?= $premium_price_year > 0 ? e($premium_price_year) : '' ?>" placeholder="Ej: 50.00">
            <span class="help" style="margin-top:4px; display:inline-block"><?= __('ep_price_annual_help', 'Precio anual opcional (con descuento).') ?></span>
          </div>
        </div>
        <div style="margin-top:10px; margin-bottom:6px">
          <span class="help" style="color:var(--text-muted);display:block;line-height:1.45"><?= __('ep_premium_fee_help', 'Los oyentes pagan esta cuota para acceder a todos los episodios premium de este podcast. Puedes modificarla aquí o en los ajustes del show.') ?></span>
        </div>
        <div class="field-row" style="margin-top:14px">
          <div class="field"><label class="label"><?= __('ep_location_label', 'Ubicación del episodio') ?></label><input class="input" name="ep_location" value="<?= e($ep['location_name'] ?? '') ?>" placeholder="Caracas, Venezuela"></div>
          <div class="field"><label class="label"><?= __('ep_latlon_label', 'Lat, Lon') ?></label><input class="input tabular" name="ep_latlon" value="<?= (!empty($ep['lat']) && !empty($ep['lon'])) ? e($ep['lat'] . ', ' . $ep['lon']) : '' ?>" placeholder="10.4806, -66.9036"></div>
        </div>
      </section>

      <!-- 2.4 Transcripción & capítulos -->
      <section id="s2-4" class="card card-lg kp-pref-panel" data-panel="s2-4">
        <header class="section-head"><h2><?= __('ep_transcript_chapters_title', 'Transcripción & capítulos') ?></h2></header>
        <div class="field-row">
          <div class="field"><label class="label"><?= __('ep_transcript_label', 'Transcripción (.srt / .vtt)') ?></label>
            <label for="transcript" id="transcript-label" class="btn" style="width:100%;cursor:pointer"><?= icon('file',13) ?> <?= __('ep_upload_file_btn', 'Subir archivo') ?></label>
            <input id="transcript" type="file" name="transcript" accept=".srt,.vtt,text/vtt" hidden>
            <div class="help" style="margin-top:6px"><?= __('ep_transcript_feed_help', 'Se publica vía <code>&lt;podcast:transcript&gt;</code> en el feed.') ?></div>
          </div>
          <div class="field"><label class="label"><?= __('ep_chapters_label', 'Capítulos (.json · podcasting 2.0)') ?></label>
            <label for="chapters" id="chapters-label" class="btn" style="width:100%;cursor:pointer"><?= icon('file',13) ?> <?= __('ep_upload_chapters_btn', 'Subir capítulos') ?></label>
            <input id="chapters" type="file" name="chapters" accept="application/json,.json" hidden>
            <div class="help" style="margin-top:6px">Spec: <a href="https://podcasting2.org/podcast-namespace/tags/chapters" target="_blank" style="color:var(--accent);text-decoration:none">podcasting2.org</a></div>
          </div>
        </div>

        <?php
          $existingChaps = [];
          if (!empty($ep['chapters_url'])) {
              $chapPath = __DIR__ . '/..' . parse_url((string)$ep['chapters_url'], PHP_URL_PATH);
              if (is_file($chapPath)) {
                  $cJson = json_decode((string)@file_get_contents($chapPath), true);
                  if (!empty($cJson['chapters']) && is_array($cJson['chapters'])) {
                      $existingChaps = $cJson['chapters'];
                  }
              }
          }
        ?>
        <div style="margin-top:18px;padding-top:16px;border-top:1px solid var(--border)">
          <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap">
            <div>
              <strong style="font-size:13.5px"><?= __('ep_chapters_visual', 'Editor visual de capítulos') ?></strong>
              <div class="help"><?= __('ep_chapters_visual_help', 'Crea o edita capítulos sin subir JSON manualmente (tiempo, título, enlace e imagen opcionales).') ?></div>
            </div>
            <button type="button" class="btn btn-sm" onclick="kpAddChapterRow()">+ <?= __('ep_add_chapter', 'Añadir capítulo') ?></button>
          </div>
          <input type="hidden" name="chapters_builder_present" value="1">
          <input type="hidden" name="chapters_builder_json" id="chapters_builder_json" value="[]">
          <div id="kp-chapters-rows" style="display:flex;flex-direction:column;gap:8px"></div>
        </div>
      </section>

      <!-- 2.5 Avanzados -->
      <section id="s2-5" class="card card-lg kp-pref-panel" data-panel="s2-5">
        <header class="section-head"><h2><?= __('ep_advanced_title', 'Avanzados') ?></h2></header>
        <div class="field"><label class="label"><?= __('ep_custom_tags_label', 'Custom tags (XML)') ?></label><textarea class="textarea" name="custom_tags" rows="3" placeholder="&lt;podcast:funding url=...&gt;" style="font-family:ui-monospace,monospace;font-size:12.5px"></textarea></div>
        <?php kp_do_action('episode_form_advanced', $ep); ?>
        <label class="toggle-row" style="margin-top:14px">
          <span><strong><?= __('ep_write_id3_tags', 'Escribir etiquetas ID3v2 en el MP3') ?></strong><br><span class="help"><?= __('ep_write_id3_tags_help', 'Incrusta título, podcast, autor, temporada/episodio y portada en el MP3 local (sin recodificar).') ?></span></span>
          <label class="toggle"><input type="checkbox" name="write_id3_tags" value="1" <?= kp_setting('auto_id3_tags', '0') === '1' ? 'checked' : '' ?> <?= $has_ffmpeg ? '' : 'disabled' ?>><span class="toggle-track"></span></label>
        </label>
        <label class="toggle-row" style="margin-top:14px"><span><strong><?= __('ep_hide_episode', 'Ocultar episodio') ?></strong><br><span class="help"><?= __('ep_hide_episode_help', 'No mostrar este episodio en el feed público ni en el sitio web') ?></span></span><label class="toggle"><input type="checkbox" name="hidden" <?= ($e['hidden']??0)?'checked':'' ?>><span class="toggle-track"></span></label></label>
      </section>

    <div class="kp-unsaved-bar" role="status" aria-live="polite">
      <span class="kp-unsaved-text"><?= __('pref_unsaved_changes', 'Tienes cambios sin guardar') ?></span>
      <div class="kp-unsaved-actions">
        <button type="button" class="btn btn-ghost btn-sm" data-kp-discard><?= __('pref_discard', 'Descartar') ?></button>
        <button type="submit" name="status" value="published" class="btn btn-primary btn-sm"><?= ($ep && ($ep['status'] ?? '') === 'published') ? __('save_changes', 'Guardar Cambios') : __('ep_publish_btn', 'Publicar') ?></button>
      </div>
    </div>
  </div>
</form>

<script>
const hasFFmpegServer = <?= $has_ffmpeg ? 'true' : 'false' ?>;

(function initChapterBuilder() {
  const container = document.getElementById('kp-chapters-rows');
  const hiddenInput = document.getElementById('chapters_builder_json');
  if (!container || !hiddenInput) return;

  function fmtSec(sec) {
    sec = Math.max(0, parseInt(sec || 0, 10));
    const h = Math.floor(sec / 3600);
    const m = Math.floor((sec % 3600) / 60);
    const s = sec % 60;
    return h > 0
      ? (h + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0'))
      : (String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0'));
  }

  function syncJson() {
    const rows = Array.from(container.querySelectorAll('.kp-chap-row')).map(row => ({
      time: row.querySelector('[data-f="time"]').value.trim(),
      title: row.querySelector('[data-f="title"]').value.trim(),
      url: row.querySelector('[data-f="url"]').value.trim(),
      img: row.querySelector('[data-f="img"]').value.trim()
    })).filter(r => r.title !== '');
    hiddenInput.value = JSON.stringify(rows);
  }

  window.kpAddChapterRow = function(data = {}) {
    const row = document.createElement('div');
    row.className = 'kp-chap-row';
    row.style.cssText = 'display:grid;grid-template-columns:95px 1.4fr 1fr 1fr auto;gap:8px;align-items:center';
    row.innerHTML = `
      <input type="text" class="input" data-f="time" placeholder="00:00" value="${(data.time || '00:00').replace(/"/g, '&quot;')}" style="font-family:ui-monospace,monospace">
      <input type="text" class="input" data-f="title" placeholder="Título del capítulo" value="${(data.title || '').replace(/"/g, '&quot;')}">
      <input type="url" class="input" data-f="url" placeholder="URL (opcional)" value="${(data.url || '').replace(/"/g, '&quot;')}">
      <input type="text" class="input" data-f="img" placeholder="Imagen URL (opcional)" value="${(data.img || '').replace(/"/g, '&quot;')}">
      <button type="button" class="btn btn-sm btn-ghost" title="Eliminar" onclick="this.closest('.kp-chap-row').remove();window.kpSyncChapters();">✕</button>
    `;
    row.querySelectorAll('input').forEach(inp => inp.addEventListener('input', syncJson));
    container.appendChild(row);
    syncJson();
  };
  window.kpSyncChapters = syncJson;

  const initialChaps = <?= json_encode($existingChaps ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
  if (Array.isArray(initialChaps) && initialChaps.length) {
    initialChaps.forEach(c => window.kpAddChapterRow({
      time: fmtSec(c.startTime || 0),
      title: c.title || '',
      url: c.url || '',
      img: c.img || ''
    }));
  }

  const form = container.closest('form');
  if (form) form.addEventListener('submit', syncJson);
})();

// Slug en vivo para el permalink
let manualSlug = <?= $ep ? 'true' : 'false' ?>;

function slugify(s) {
  return (s||'').toString().replace(/#\w+/g, '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g,'')
    .replace(/[^a-z0-9\s-]/g,'').trim().replace(/\s+/g,'-').replace(/-+/g,'-') || 'titulo-del-episodio';
}

document.getElementById('permalink_input')?.addEventListener('input', function() {
  manualSlug = true;
  this.value = slugify(this.value);
  const emb = document.getElementById('embed_slug_input');
  if (emb) emb.value = this.value;
});

// Comportamiento para imitar Chromium en Firefox: inicializar selector de fecha/hora al hacer clic
document.getElementById('publish_at_input')?.addEventListener('focus', function() {
  if (!this.value) {
    const d = new Date();
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
    this.value = d.toISOString().slice(0, 16);
  }
});

// Tabs de fuente de audio
document.querySelectorAll('.tab-strip:not(.md-tabs) .tab').forEach(t => t.addEventListener('click', () => {
  const strip = t.parentElement;
  strip.querySelectorAll('.tab').forEach(x => x.classList.remove('active'));
  t.classList.add('active');
  document.querySelectorAll('.source-panel').forEach(p => p.hidden = p.dataset.panel !== t.dataset.source);
}));

// UI Feedback para subida de archivos
document.getElementById('audio')?.addEventListener('change', function() {
  const file = this.files[0];
  const preview = document.getElementById('audio-preview');
  const previewContainer = document.getElementById('audio-preview-container');
  if (file) {
    document.getElementById('audio-filename').innerHTML = '<span style="color:var(--accent)">' + file.name + '</span>';
    
    const url = URL.createObjectURL(file);
    if (preview) {
      preview.src = url;
      previewContainer.hidden = false;
    }

    // Detect duration on client side
    const tempAudio = new Audio(url);
    tempAudio.addEventListener('loadedmetadata', () => {
      const d = tempAudio.duration;
      if (d && d !== Infinity && !isNaN(d)) {
        document.getElementById('client_duration').value = Math.round(d);
      }
    });
  } else {
    document.getElementById('audio-filename').innerHTML = 'Arrastra tu MP3/WAV aquí';
    if (preview) {
      previewContainer.hidden = true;
      preview.src = '';
    }
  }
});

// Drag and drop for audio
const audioLabel = document.querySelector('label[for="audio"]');
if (audioLabel) {
  ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(ev => {
    audioLabel.addEventListener(ev, e => {
      e.preventDefault();
      e.stopPropagation();
    });
  });
  ['dragenter', 'dragover'].forEach(ev => audioLabel.addEventListener(ev, () => audioLabel.style.borderColor = 'var(--accent)'));
  ['dragleave', 'drop'].forEach(ev => audioLabel.addEventListener(ev, () => audioLabel.style.borderColor = 'var(--border)'));
  audioLabel.addEventListener('drop', e => {
    const dt = e.dataTransfer;
    const files = dt.files;
    if (files.length) {
      document.getElementById('audio').files = files;
      document.getElementById('audio').dispatchEvent(new Event('change'));
    }
  });
}

// Drag and drop + upload progress bar (with ETA) for Video Podcast
(function() {
  const videoInput = document.getElementById('video');
  const videoLabel = document.querySelector('label[for="video"]');
  const videoName = document.getElementById('video-filename');
  const progBox = document.getElementById('kp-upload-progress');
  const progBar = document.getElementById('kp-upload-bar');
  const progStatus = document.getElementById('kp-upload-status');
  const progEta = document.getElementById('kp-upload-eta');
  const progDetail = document.getElementById('kp-upload-detail');

  function fmtMB(bytes) {
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  }
  function fmtEta(secs) {
    if (!isFinite(secs) || secs < 0) return 'Calculando...';
    const s = Math.ceil(secs);
    if (s < 60) return s + 's restantes';
    const m = Math.floor(s / 60);
    const r = s % 60;
    return m + 'm ' + String(r).padStart(2, '0') + 's restantes';
  }
  function showSelectedVideo() {
    if (!videoInput || !videoName) return;
    if (videoInput.files && videoInput.files[0]) {
      const f = videoInput.files[0];
      videoName.textContent = f.name + ' (' + fmtMB(f.size) + ')';
    }
  }

  if (videoInput) {
    videoInput.addEventListener('change', showSelectedVideo);
  }
  if (videoLabel && videoInput) {
    ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(ev => {
      videoLabel.addEventListener(ev, e => {
        e.preventDefault();
        e.stopPropagation();
      });
    });
    ['dragenter', 'dragover'].forEach(ev => {
      videoLabel.addEventListener(ev, () => {
        videoLabel.style.borderColor = 'var(--accent)';
        videoLabel.style.background = 'color-mix(in srgb, var(--accent) 8%, transparent)';
      });
    });
    ['dragleave', 'drop'].forEach(ev => {
      videoLabel.addEventListener(ev, () => {
        videoLabel.style.borderColor = 'var(--border)';
        videoLabel.style.background = '';
      });
    });
    videoLabel.addEventListener('drop', e => {
      const files = e.dataTransfer && e.dataTransfer.files;
      if (files && files.length) {
        try {
          videoInput.files = files;
        } catch (err) {
          const dt = new DataTransfer();
          dt.items.add(files[0]);
          videoInput.files = dt.files;
        }
        videoInput.dispatchEvent(new Event('change'));
      }
    });
  }

  const form = videoInput ? videoInput.closest('form') : null;
  if (form && progBox) {
    form.addEventListener('submit', e => {
      const hasVideo = videoInput && videoInput.files && videoInput.files.length > 0;
      if (!hasVideo) return; // normal submit when no video file attached
      e.preventDefault();

      const fd = new FormData(form);
      if (e.submitter && e.submitter.name) {
        fd.set(e.submitter.name, e.submitter.value || '');
      }

      const submitBtns = form.querySelectorAll('button[type="submit"], input[type="submit"]');
      submitBtns.forEach(b => { b.disabled = true; });
      progBox.hidden = false;
      progBar.style.width = '0%';
      progStatus.textContent = 'Subiendo video...';
      progEta.textContent = 'Calculando...';
      progDetail.textContent = '0%';

      const startTs = Date.now();
      const xhr = new XMLHttpRequest();
      xhr.open('POST', form.getAttribute('action') || window.location.href, true);

      xhr.upload.addEventListener('progress', ev => {
        if (!ev.lengthComputable) return;
        const pct = Math.min(100, (ev.loaded / ev.total) * 100);
        const elapsed = Math.max(0.25, (Date.now() - startTs) / 1000);
        const speed = ev.loaded / elapsed; // bytes/s
        const remaining = speed > 0 ? (ev.total - ev.loaded) / speed : 0;

        progBar.style.width = pct.toFixed(1) + '%';
        progDetail.textContent = fmtMB(ev.loaded) + ' / ' + fmtMB(ev.total) + ' (' + pct.toFixed(1) + '%) · ' + fmtMB(speed) + '/s';
        if (pct >= 99.5) {
          progStatus.textContent = 'Guardando episodio en el servidor...';
          progEta.textContent = 'Casi listo';
        } else {
          progEta.textContent = fmtEta(remaining);
        }
      });

      xhr.addEventListener('load', () => {
        if (xhr.status >= 200 && xhr.status < 400) {
          progBar.style.width = '100%';
          progStatus.textContent = '¡Subida completada!';
          progEta.textContent = 'Redirigiendo...';
          window.location.href = xhr.responseURL || window.location.href;
        } else {
          submitBtns.forEach(b => { b.disabled = false; });
          progStatus.textContent = 'Error al subir el video (HTTP ' + xhr.status + ')';
          progEta.textContent = xhr.status === 413 ? 'Archivo demasiado grande' : 'Inténtalo de nuevo';
        }
      });

      xhr.addEventListener('error', () => {
        submitBtns.forEach(b => { b.disabled = false; });
        progStatus.textContent = 'Error de red durante la subida.';
        progEta.textContent = '';
      });

      xhr.send(fd);
    });
  }
})();
const epCoverInput = document.getElementById('ep_cover');
const epCoverLabel = document.getElementById('ep_cover_label');
const epCoverCancel = document.getElementById('ep_cover-cancel');
let initialEpCoverBgImage = '';
let initialEpCoverBg = '';
let initialEpCoverBorder = '';
let initialEpCoverHTML = '';
if (epCoverLabel) {
  initialEpCoverBgImage = epCoverLabel.style.backgroundImage;
  initialEpCoverBg = epCoverLabel.style.background;
  initialEpCoverBorder = epCoverLabel.style.border;
  initialEpCoverHTML = epCoverLabel.innerHTML;
}

epCoverInput?.addEventListener('change', function() {
  if(this.files[0]){
    const r=new FileReader();
    r.onload=e=>{
      epCoverLabel.style.backgroundImage='url('+e.target.result+')';
      epCoverLabel.innerHTML='';
      if(epCoverCancel) epCoverCancel.style.display = 'inline-flex';
    };
    r.readAsDataURL(this.files[0]);
  } else {
    resetEpCover();
  }
});

function resetEpCover() {
  if (epCoverInput) epCoverInput.value = '';
  if (epCoverLabel) {
    epCoverLabel.style.background = initialEpCoverBg;
    epCoverLabel.style.backgroundImage = initialEpCoverBgImage;
    epCoverLabel.style.border = initialEpCoverBorder;
    epCoverLabel.innerHTML = initialEpCoverHTML;
  }
  if (epCoverCancel) epCoverCancel.style.display = 'none';
}
epCoverCancel?.addEventListener('click', resetEpCover);
document.getElementById('transcript')?.addEventListener('change', function() {
  document.getElementById('transcript-label').innerHTML = this.files[0] ? this.files[0].name : '<?= icon('file',13) ?> Subir archivo';
});
document.getElementById('chapters')?.addEventListener('change', function() {
  document.getElementById('chapters-label').innerHTML = this.files[0] ? this.files[0].name : '<?= icon('file',13) ?> Subir capítulos';
});

// Editor Markdown — toolbar + preview
const recordBtn = document.querySelector('.record-btn');
const meterSpan = document.querySelector('.recorder-meter span');
const timeSpan = document.querySelector('.recorder-time');
let mediaRecorder = null;
let audioChunks = [];
let audioContext = null;
let analyser = null;
let stream = null;
let rafId = null;
let recordStart = 0;
let timerInt = null;

if (recordBtn) {
  recordBtn.addEventListener('click', async () => {
    if (mediaRecorder && mediaRecorder.state === 'recording') {
      mediaRecorder.stop();
      stream.getTracks().forEach(t => t.stop());
      if (audioContext) { audioContext.close(); audioContext = null; }
      cancelAnimationFrame(rafId);
      clearInterval(timerInt);
      meterSpan.style.width = '0%';
      recordBtn.classList.remove('recording');
      const micIcon = document.getElementById('recIconMic');
      const stopIcon = document.getElementById('recIconStop');
      const statusLbl = document.getElementById('rec-status-label');
      if (micIcon) micIcon.style.display = 'block';
      if (stopIcon) stopIcon.style.display = 'none';
      if (statusLbl) statusLbl.textContent = 'Pulsa para iniciar la grabación';
      recordBtn.setAttribute('title', 'Iniciar grabación');
      return;
    }

    if (!window.isSecureContext || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      alert(document.documentElement.lang === 'en'
        ? 'The browser only allows microphone access over HTTPS (or localhost). Open KutPod with https:// to record.'
        : 'El navegador solo permite usar el micrófono con HTTPS (o en localhost). Abre KutPod con https:// para poder grabar.');
      return;
    }

    try {
      stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      audioContext = new (window.AudioContext || window.webkitAudioContext)();
      const source = audioContext.createMediaStreamSource(stream);
      analyser = audioContext.createAnalyser();
      analyser.fftSize = 256;
      source.connect(analyser);
      
      const dataArray = new Uint8Array(analyser.frequencyBinCount);
      const drawMeter = () => {
        if (!audioContext) return;
        analyser.getByteFrequencyData(dataArray);
        let sum = 0;
        for (let i = 0; i < dataArray.length; i++) sum += dataArray[i];
        const avg = sum / dataArray.length;
        const percent = Math.min(100, (avg / 128) * 100);
        meterSpan.style.width = percent + '%';
        rafId = requestAnimationFrame(drawMeter);
      };
      drawMeter();

      mediaRecorder = new MediaRecorder(stream);
      audioChunks = [];
      mediaRecorder.ondataavailable = e => { if (e.data.size > 0) audioChunks.push(e.data); };
      mediaRecorder.onstop = async () => {
        const recordedDuration = Math.round((Date.now() - recordStart) / 1000);
        document.getElementById('client_duration').value = recordedDuration;
        
        const mimeType = mediaRecorder.mimeType || 'audio/webm';
        let ext = 'webm';
        if (mimeType.includes('mp4')) ext = 'mp4';
        else if (mimeType.includes('ogg')) ext = 'ogg';

        const blob = new Blob(audioChunks, { type: mimeType });
        let finalFile;

        if (!hasFFmpegServer) {
            // Client-side FFmpeg processing using WebAssembly
            if (typeof SharedArrayBuffer === 'undefined') {
                // SharedArrayBuffer is required for @ffmpeg/core 0.12+ 
                // We skip conversion silently to avoid the error alert on Shared Hosting
                finalFile = new File([blob], 'grabacion-' + Date.now() + '.' + ext, { type: mimeType });
            } else {
                document.getElementById('audio-filename').innerHTML = '<span style="color:var(--accent)">Procesando audio (WebAssembly)... no cierres la página.</span>';
                document.querySelector('.tab-strip .tab[data-source="upload"]').click();
                recordBtn.disabled = true;

                try {
                    // Importar dinámicamente como módulos ES (ESM) para evitar errores con UMD en el navegador
                    const ffmpegModule = await import('https://unpkg.com/@ffmpeg/ffmpeg@0.12.6/dist/esm/index.js');
                    const utilModule = await import('https://unpkg.com/@ffmpeg/util@0.12.1/dist/esm/index.js');
                    
                    const { FFmpeg } = ffmpegModule;
                    const { fetchFile } = utilModule;
                    const ffmpeg = new FFmpeg();
                    
                    await ffmpeg.load({
                        coreURL: 'https://unpkg.com/@ffmpeg/core@0.12.6/dist/umd/ffmpeg-core.js',
                        wasmURL: 'https://unpkg.com/@ffmpeg/core@0.12.6/dist/umd/ffmpeg-core.wasm',
                    });
                    
                    await ffmpeg.writeFile('input.' + ext, await fetchFile(blob));
                    await ffmpeg.exec(['-i', 'input.' + ext, '-b:a', '128k', 'output.mp3']);
                    const data = await ffmpeg.readFile('output.mp3');
                    
                    finalFile = new File([data.buffer], 'grabacion-' + Date.now() + '.mp3', { type: 'audio/mp3' });
                } catch (err) {
                    console.error("Error en FFmpeg wasm", err);
                    finalFile = new File([blob], 'grabacion-' + Date.now() + '.' + ext, { type: mimeType });
                }
                recordBtn.disabled = false;
            }
        } else {
            finalFile = new File([blob], 'grabacion-' + Date.now() + '.' + ext, { type: mimeType });
        }

        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(finalFile);
        const fileInput = document.getElementById('audio');
        fileInput.files = dataTransfer.files;
        fileInput.dispatchEvent(new Event('change'));
        document.querySelector('.tab-strip .tab[data-source="upload"]').click();
      };
      
      mediaRecorder.start(200);
      
      recordBtn.classList.add('recording');
      const micIcon = document.getElementById('recIconMic');
      const stopIcon = document.getElementById('recIconStop');
      const statusLbl = document.getElementById('rec-status-label');
      if (micIcon) micIcon.style.display = 'none';
      if (stopIcon) stopIcon.style.display = 'block';
      if (statusLbl) statusLbl.textContent = 'Grabando... pulsa para detener';
      recordBtn.setAttribute('title', 'Detener grabación');
      
      recordStart = Date.now();
      timerInt = setInterval(() => {
        const s = Math.floor((Date.now() - recordStart) / 1000);
        const mins = String(Math.floor(s / 60)).padStart(2, '0');
        const secs = String(s % 60).padStart(2, '0');
        timeSpan.textContent = `${mins}:${secs}`;
      }, 1000);
      
    } catch(err) {
      alert('Error al acceder al micrófono: ' + err.message);
    }
  });
}

// Editor Markdown — toolbar + preview
const src = document.querySelector('.md-source');
const prev = document.querySelector('.md-preview');
const count = document.querySelector('.md-count');
function mdRender(md) {
  if (!md) return '<p class="muted">Aún no has escrito nada.</p>';
  let h = md;
  h = h.replace(/^### (.+)$/gm,'<h3>$1</h3>')
       .replace(/^## (.+)$/gm,'<h2>$1</h2>')
       .replace(/^# (.+)$/gm,'<h1>$1</h1>')
       .replace(/\*\*(.+?)\*\*/g,'<strong>$1</strong>')
       .replace(/\*(.+?)\*/g,'<em>$1</em>')
       .replace(/`([^`]+)`/g,'<code>$1</code>')
       .replace(/\[(.+?)\]\((.+?)\)/g,'<a href="$2" target="_blank">$1</a>')
       .replace(/^&gt; (.+)$/gm,'<blockquote>$1</blockquote>')
       .replace(/^- (.+)$/gm,'<li>$1</li>')
       .replace(/(<li>.*<\/li>)/s,'<ul>$1</ul>')
       .replace(/\n\n+/g,'</p><p>');
  return '<p>'+h+'</p>';
}
function refreshPreview() {
  prev.innerHTML = mdRender(src.value);
  count.textContent = src.value.length;
}
src && src.addEventListener('input', refreshPreview);

document.querySelectorAll('.md-tabs .tab').forEach(t => t.addEventListener('click', () => {
  document.querySelectorAll('.md-tabs .tab').forEach(x => x.classList.remove('active'));
  t.classList.add('active');
  const mode = t.dataset.md;
  src.hidden = mode === 'preview';
  prev.hidden = mode === 'edit';
  document.querySelector('.md-editor').classList.toggle('split', mode === 'split');
  if (mode !== 'edit') refreshPreview();
}));

document.querySelectorAll('[data-md-cmd]').forEach(b => b.addEventListener('click', () => {
  const wraps = { bold:['**','**'], italic:['*','*'], code:['`','`'] };
  const lines = { h2:'## ', list:'- ', quote:'> ' };
  const sel = src.value.substring(src.selectionStart, src.selectionEnd);
  const c = b.dataset.mdCmd;
  let insert;
  if (wraps[c]) insert = wraps[c][0] + (sel||'texto') + wraps[c][1];
  else if (lines[c]) insert = lines[c] + (sel||'');
  else if (c === 'link') insert = `[${sel||'texto'}](https://)`;
  const start = src.selectionStart;
  src.value = src.value.slice(0,start) + insert + src.value.slice(src.selectionEnd);
  src.focus();
  src.setSelectionRange(start + insert.length, start + insert.length);
  refreshPreview();
}));

const copyBtn = document.getElementById('btn-copy-url');
if (copyBtn) {
  copyBtn.addEventListener('click', function(e) {
    e.preventDefault();
    const domain = "<?= (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . e(kp_setting('instance_domain', $_SERVER['HTTP_HOST'] ?? '')) ?>";
    const podcast = "/@<?= e($p['slug'] ?? $p['id']) ?>/";
    const slug = document.getElementById('permalink_input').value || 'titulo-del-episodio';
    const fullUrl = domain + podcast + slug;
    navigator.clipboard.writeText(fullUrl).then(() => {
      const originalHTML = copyBtn.innerHTML;
      copyBtn.innerHTML = '<?= icon('check', 14) ?>';
      setTimeout(() => { copyBtn.innerHTML = originalHTML; }, 2000);
    }).catch(err => {
      alert('Error al copiar la URL: ' + err);
    });
  });
}

const copyEmbedBtn = document.getElementById('btn-copy-embed');
const embedSlugInput = document.getElementById('embed_slug_input');
if (embedSlugInput) {
  embedSlugInput.style.cursor = 'pointer';
  embedSlugInput.title = 'Haz clic para copiar el código iframe';
  embedSlugInput.addEventListener('click', () => {
    copyEmbedBtn?.click();
  });
}
if (copyEmbedBtn) {
  copyEmbedBtn.addEventListener('click', function(e) {
    e.preventDefault();
    const domain = "<?= (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . e(kp_setting('instance_domain', $_SERVER['HTTP_HOST'] ?? '')) ?>";
    const podcast = "/embed/@<?= e($p['slug'] ?? $p['id']) ?>/";
    const slug = document.getElementById('embed_slug_input')?.value || document.getElementById('permalink_input')?.value || 'titulo-del-episodio';
    const fullEmbedUrl = domain + podcast + slug;
    const iframeCode = '<iframe src="' + fullEmbedUrl + '" width="100%" height="160" frameborder="0" scrolling="no" allow="encrypted-media; fullscreen"></iframe>';
    navigator.clipboard.writeText(iframeCode).then(() => {
      const originalHTML = copyEmbedBtn.innerHTML;
      copyEmbedBtn.innerHTML = '<?= icon('check', 14) ?>';
      setTimeout(() => { copyEmbedBtn.innerHTML = originalHTML; }, 2000);
    }).catch(err => {
      alert('Error al copiar el código iframe: ' + err);
    });
  });
}
</script>
