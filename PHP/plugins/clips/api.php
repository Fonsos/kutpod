<?php
declare(strict_types=1);

// ============================================================================
// KutPod · Audio Clips Plugin · Public/Admin API
// ============================================================================

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/includes/db.php';
require_once $rootDir . '/includes/helpers.php';
require_once $rootDir . '/includes/auth.php';
require_once __DIR__ . '/clips.php';

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'list');
$pdo = kp_db();
clips_ensure_schema($pdo);
$clipsDir = $rootDir . '/storage/media/clips';

// ── GET ?action=audio&id=X (streaming MP3 Range/206) ────────────────────────
if ($action === 'audio') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) { http_response_code(404); exit; }
    $st = $pdo->prepare('SELECT audio_path FROM episode_clips WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $path = (string)($st->fetchColumn() ?: '');
    $baseReal = realpath($clipsDir);
    $fileReal = realpath($path);
    if ($baseReal === false || $fileReal === false || strpos($fileReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_file($fileReal)) {
        http_response_code(404);
        exit;
    }
    $size = filesize($fileReal);
    header('Content-Type: audio/mpeg');
    header('Content-Disposition: inline; filename="clip_' . $id . '.mp3"');
    header('Accept-Ranges: bytes');
    header('Cache-Control: public, max-age=86400');

    $start = 0;
    $end = $size - 1;
    if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', (string)$_SERVER['HTTP_RANGE'], $m)) {
        if ($m[1] !== '') $start = (int)$m[1];
        if ($m[2] !== '') $end = (int)$m[2];
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        $end = min($end, $size - 1);
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $length = $end - $start + 1;
    header('Content-Length: ' . $length);
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;

    $fp = fopen($fileReal, 'rb');
    if ($fp === false) { http_response_code(500); exit; }
    if ($start > 0) fseek($fp, $start);
    $rem = $length;
    while ($rem > 0 && !feof($fp)) {
        $chunk = fread($fp, min(65536, $rem));
        if ($chunk === false) break;
        echo $chunk;
        $rem -= strlen($chunk);
    }
    fclose($fp);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
if (!function_exists('kp_plugin_is_active') || !kp_plugin_is_active('clips')) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Clips plugin is not active.']);
    exit;
}

// ── GET ?action=list&episode_id=X ───────────────────────────────────────────
if ($action === 'list') {
    $episodeId = (int)($_GET['episode_id'] ?? 0);
    if ($episodeId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Missing episode_id.']);
        exit;
    }
    echo json_encode(['ok' => true, 'clips' => clips_list($pdo, $episodeId)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// ── POST ?action=create ─────────────────────────────────────────────────────
if ($action === 'create') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
        exit;
    }
    if (!function_exists('kp_current_user') || !kp_current_user()) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Permiso denegado. Debes iniciar sesión para crear clips.']);
        exit;
    }
    $episodeId = (int)($_POST['episode_id'] ?? 0);
    $startSec = max(0, (int)($_POST['start_sec'] ?? 0));
    $endSec = max(0, (int)($_POST['end_sec'] ?? 0));
    $title = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 100);
    $dur = $endSec - $startSec;

    if ($episodeId <= 0 || $dur <= 0 || $dur > 90) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'La duración del clip debe estar entre 1 y 90 segundos.']);
        exit;
    }

    $epStmt = $pdo->prepare('SELECT id, title, audio_url FROM episodes WHERE id = ? LIMIT 1');
    $epStmt->execute([$episodeId]);
    $ep = $epStmt->fetch(PDO::FETCH_ASSOC);
    if (!$ep) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Episodio no encontrado.']);
        exit;
    }

    // Buscar archivo de origen local (audio principal, audio extraído de video o MP4)
    $candidates = [];
    if (!empty($ep['audio_url'])) $candidates[] = (string)$ep['audio_url'];
    $candidates[] = $rootDir . '/storage/media/video/ep_' . $episodeId . '/audio.m4a';
    $candidates[] = $rootDir . '/storage/media/video/ep_' . $episodeId . '/master.mp4';

    $srcFile = '';
    foreach ($candidates as $c) {
        $p = $c;
        if (str_starts_with($p, '/media/') || str_starts_with($p, '/storage/')) {
            $p = $rootDir . $p;
        } elseif (preg_match('#^/video/(\d+)/(.+)$#', $p, $vm)) {
            $p = $rootDir . '/storage/media/video/ep_' . (int)$vm[1] . '/' . ltrim($vm[2], '/');
        }
        if (is_file($p)) {
            $srcFile = $p;
            break;
        }
    }
    if ($srcFile === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'No se encontró un archivo de audio local para recortar.']);
        exit;
    }

    if (!function_exists('kp_get_ffmpeg_cmd')) {
        @require_once __DIR__ . '/../../includes/ffmpeg.php';
    }
    $ffmpeg = function_exists('kp_get_ffmpeg_cmd') ? kp_get_ffmpeg_cmd('ffmpeg') : false;
    if ($ffmpeg === false || $ffmpeg === '') {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'FFmpeg no está instalado en el servidor.']);
        exit;
    }

    if (!is_dir($clipsDir) && !@mkdir($clipsDir, 0775, true) && !is_dir($clipsDir)) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'No se pudo crear el directorio de clips.']);
        exit;
    }

    $fname = sprintf('clip_%d_%s.mp3', $episodeId, bin2hex(random_bytes(6)));
    $destPath = $clipsDir . '/' . $fname;
    $flame = function_exists('kp_find_flame') ? kp_find_flame() : '';
    $code = 0;
    if ($flame !== '') {
        $tmpWav = sys_get_temp_dir() . '/kp_clip_' . bin2hex(random_bytes(5)) . '.wav';
        $cmdWav = sprintf(
            '%s -y -ss %d -t %d -i %s -vn -ar 48000 -ac 2 -c:a pcm_s16le %s 2>&1',
            escapeshellcmd($ffmpeg),
            $startSec,
            $dur,
            escapeshellarg($srcFile),
            escapeshellarg($tmpWav)
        );
        $out = [];
        @exec($cmdWav, $out, $code);
        if ($code === 0 && is_file($tmpWav) && filesize($tmpWav) > 0) {
            $cmdFl = sprintf('%s -b 96 -q 2 %s %s 2>&1', escapeshellcmd($flame), escapeshellarg($tmpWav), escapeshellarg($destPath));
            @exec($cmdFl, $out, $code);
        }
        @unlink($tmpWav);
    } else {
        $cmd = sprintf(
            '%s -y -ss %d -t %d -i %s -vn -c:a libmp3lame -b:a 128k %s 2>&1',
            escapeshellcmd($ffmpeg),
            $startSec,
            $dur,
            escapeshellarg($srcFile),
            escapeshellarg($destPath)
        );
        $out = [];
        @exec($cmd, $out, $code);
    }
    if ($code !== 0 || !is_file($destPath) || filesize($destPath) <= 0) {
        @unlink($destPath);
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Error al recortar el clip con FFmpeg.']);
        exit;
    }

    if ($title === '') {
        $title = sprintf('%s (%02d:%02d–%02d:%02d)', (string)$ep['title'], intdiv($startSec, 60), $startSec % 60, intdiv($endSec, 60), $endSec % 60);
    }
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'pgsql') {
        $ins = $pdo->prepare('INSERT INTO episode_clips (episode_id, title, start_sec, end_sec, duration_secs, audio_url, audio_path, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
        $ins->execute([$episodeId, $title, $startSec, $endSec, $dur, '', $destPath, $now]);
        $newId = (int)$ins->fetchColumn();
    } else {
        $ins = $pdo->prepare('INSERT INTO episode_clips (episode_id, title, start_sec, end_sec, duration_secs, audio_url, audio_path, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$episodeId, $title, $startSec, $endSec, $dur, '', $destPath, $now]);
        $newId = (int)$pdo->lastInsertId();
    }
    $audioUrl = '/clip/' . $newId . '/audio.mp3';
    $pdo->prepare('UPDATE episode_clips SET audio_url = ? WHERE id = ?')->execute([$audioUrl, $newId]);

    echo json_encode([
        'ok'           => true,
        'id'           => $newId,
        'title'        => $title,
        'audio_url'    => $audioUrl,
        'share_url'    => '/clip/' . $newId,
        'duration_secs' => $dur,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// ── POST ?action=delete (solo admin) ────────────────────────────────────────
if ($action === 'delete') {
    require_once $rootDir . '/includes/auth.php';
    if (!kp_current_user()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
        exit;
    }
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid clip id']);
        exit;
    }
    $st = $pdo->prepare('SELECT audio_path FROM episode_clips WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $path = (string)($st->fetchColumn() ?: '');
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
    $pdo->prepare('DELETE FROM episode_clips WHERE id = ?')->execute([$id]);
    echo json_encode(['ok' => true]);
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'error' => 'Unknown action']);
