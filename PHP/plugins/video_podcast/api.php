<?php
declare(strict_types=1);

// ============================================================================
// KutPod · Video Podcast Plugin · Public Streaming API (Range / 206)
// ============================================================================
// Sirve master.mp4, audio.m4a, hls/*.m3u8 y hls/*.ts desde storage/media/video/
// sin depender de que Nginx/Apache exponga /storage/ directamente.

$rootDir = dirname(__DIR__, 2);
$epId = (int)($_GET['ep'] ?? 0);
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
