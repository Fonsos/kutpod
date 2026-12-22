<?php
declare(strict_types=1);

// ============================================================================
// KutPod · Video Podcast Plugin · Public Streaming API (Range / 206)
// ============================================================================
// Sirve master.mp4, audio.m4a, hls/*.m3u8 y hls/*.ts desde storage/media/video/
// sin depender de que Nginx/Apache exponga /storage/ directamente.

$rootDir = dirname(__DIR__, 2);
$action = (string)($_GET['action'] ?? '');
$epId = (int)($_GET['ep'] ?? 0);

// ── GET ?action=status&ep=X (estado de procesamiento) ───────────────────────
if ($action === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($epId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Invalid episode']);
        exit;
    }
    require_once $rootDir . '/includes/db.php';
    require_once __DIR__ . '/video_podcast.php';
    $m = vp_get_episode_media(kp_db(), $epId);
    echo json_encode([
        'ok'        => true,
        'status'    => (string)($m['status'] ?? 'none'),
        'error_log' => (string)($m['error_log'] ?? ''),
        'width'     => (int)($m['width'] ?? 0),
        'height'    => (int)($m['height'] ?? 0),
    ]);
    exit;
}

// ── GET ?action=export&ep=X (paquete Spotify/YouTube ZIP, solo admin) ───────
if ($action === 'export') {
    require_once $rootDir . '/includes/db.php';
    require_once $rootDir . '/includes/helpers.php';
    require_once $rootDir . '/includes/auth.php';
    require_once __DIR__ . '/video_podcast.php';
    if (!kp_current_user()) {
        http_response_code(401);
        exit('No autorizado');
    }
    if ($epId <= 0) {
        http_response_code(400);
        exit('Episodio inválido');
    }
    $pdo = kp_db();
    $st = $pdo->prepare('SELECT id, title, slug, notes_md, transcript_url, chapters_url FROM episodes WHERE id = ? LIMIT 1');
    $st->execute([$epId]);
    $epRow = $st->fetch(PDO::FETCH_ASSOC);
    $media = vp_get_episode_media($pdo, $epId);
    if (!$epRow || !$media || ($media['status'] ?? '') !== 'ready') {
        http_response_code(404);
        exit('Video maestro aún no disponible');
    }
    $mp4Path = $rootDir . '/storage/media/video/ep_' . $epId . '/master.mp4';
    if (!is_file($mp4Path)) {
        http_response_code(404);
        exit('Archivo master.mp4 no encontrado');
    }
    $tmpZip = tempnam(sys_get_temp_dir(), 'kpvp_') . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('No se pudo crear el paquete ZIP');
    }
    $zip->addFile($mp4Path, 'master.mp4');
    $meta = [
        'title'          => (string)$epRow['title'],
        'description'    => (string)$epRow['notes_md'],
        'width'          => (int)($media['width'] ?? 0),
        'height'         => (int)($media['height'] ?? 0),
        'fps'            => (float)($media['fps'] ?? 0),
        'transcript_url' => (string)($epRow['transcript_url'] ?? ''),
        'chapters_url'   => (string)($epRow['chapters_url'] ?? ''),
    ];
    $zip->addFromString('metadata.json', json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $zip->addFromString('notes.txt', (string)$epRow['title'] . "\n\n" . (string)$epRow['notes_md']);
    $zip->close();

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="episode_' . $epId . '_spotify_youtube.zip"');
    header('Content-Length: ' . filesize($tmpZip));
    readfile($tmpZip);
    @unlink($tmpZip);
    exit;
}

$relFile = ltrim(str_replace('\\', '/', (string)($_GET['file'] ?? '')), '/');

if ($epId <= 0 || $relFile === '' || strpos($relFile, '..') !== false) {
    http_response_code(400);
    exit('Bad request');
}

$epBase = $rootDir . '/storage/media/video/ep_' . $epId;
$baseReal = realpath($epBase);
$targetReal = realpath($epBase . '/' . $relFile);

if ($baseReal === false || $targetReal === false || strpos($targetReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_file($targetReal)) {
    http_response_code(404);
    exit('Not found');
}

$ext = strtolower(pathinfo($targetReal, PATHINFO_EXTENSION));
$mimeMap = [
    'mp4'  => 'video/mp4',
    'm4v'  => 'video/mp4',
    'webm' => 'video/webm',
    'm4a'  => 'audio/mp4',
    'mp3'  => 'audio/mpeg',
    'm3u8' => 'application/vnd.apple.mpegurl',
    'ts'   => 'video/mp2t',
];
if (!isset($mimeMap[$ext])) {
    http_response_code(403);
    exit('Forbidden');
}

$size = filesize($targetReal);
if ($size === false) {
    http_response_code(500);
    exit('Read error');
}

header('Content-Type: ' . $mimeMap[$ext]);
header('Content-Disposition: inline; filename="' . basename($targetReal) . '"');
header('Accept-Ranges: bytes');
header('Cache-Control: public, max-age=86400');

// Para playlists HLS, reescribir referencias relativas al mismo endpoint si hace falta
if ($ext === 'm3u8') {
    $content = (string)file_get_contents($targetReal);
    $subDir = dirname($relFile);
    $prefix = ($subDir !== '.' && $subDir !== '') ? $subDir . '/' : '';
    $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
    $out = [];
    foreach ($lines as $line) {
        $trim = trim($line);
        if ($trim === '' || $trim[0] === '#') {
            $out[] = $line;
        } else {
            $out[] = '/video/' . $epId . '/' . $prefix . ltrim($trim, '/');
        }
    }
    $body = implode("\n", $out) . "\n";
    header('Content-Length: ' . strlen($body));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $body;
    }
    exit;
}

$start = 0;
$end = $size - 1;
if (!empty($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/i', (string)$_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] !== '') {
        $start = (int)$m[1];
    }
    if ($m[2] !== '') {
        $end = (int)$m[2];
    }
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

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
    exit;
}

$fp = fopen($targetReal, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit;
}
if ($start > 0) {
    fseek($fp, $start);
}
$remaining = $length;
while ($remaining > 0 && !feof($fp)) {
    $chunk = fread($fp, min(65536, $remaining));
    if ($chunk === false) break;
    echo $chunk;
    $remaining -= strlen($chunk);
}
fclose($fp);
exit;
