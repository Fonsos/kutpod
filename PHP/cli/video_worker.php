<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/plugins/video_podcast/video_podcast.php';

$dbFile = $root . '/storage/kutpod.db';
if (!file_exists($dbFile)) {
    fwrite(STDERR, "Base de datos no encontrada: $dbFile\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $dbFile);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 5000; PRAGMA foreign_keys = ON;');
vp_ensure_schema($pdo);

function vp_probe(string $path): array {
    $cmd = sprintf('ffprobe -v quiet -print_format json -show_format -show_streams %s', escapeshellarg($path));
    $raw = shell_exec($cmd);
    $data = $raw ? json_decode($raw, true) : null;
    $out = ['width' => 0, 'height' => 0, 'fps' => 0.0, 'vcodec' => '', 'acodec' => '', 'duration' => 0, 'size' => (int)filesize($path), 'has_vfr' => 0];
    if (!is_array($data)) return $out;
    if (!empty($data['format']['duration'])) $out['duration'] = (int)round((float)$data['format']['duration']);
    foreach ($data['streams'] ?? [] as $s) {
        if (($s['codec_type'] ?? '') === 'video' && $out['vcodec'] === '') {
            $out['vcodec'] = (string)($s['codec_name'] ?? '');
            $out['width'] = (int)($s['width'] ?? 0);
            $out['height'] = (int)($s['height'] ?? 0);
            $rfr = vp_rate((string)($s['r_frame_rate'] ?? '0'));
            $afr = vp_rate((string)($s['avg_frame_rate'] ?? '0'));
            $out['fps'] = $afr > 0 ? $afr : $rfr;
            if ($rfr > 0 && $afr > 0 && abs($rfr - $afr) > 0.5) $out['has_vfr'] = 1;
        } elseif (($s['codec_type'] ?? '') === 'audio' && $out['acodec'] === '') {
            $out['acodec'] = (string)($s['codec_name'] ?? '');
        }
    }
    return $out;
}

function vp_rate(string $raw): float {
    if (str_contains($raw, '/')) {
        [$n, $d] = explode('/', $raw, 2);
        return ((float)$d > 0) ? ((float)$n / (float)$d) : 0.0;
    }
    return (float)$raw;
}

$job = $pdo->query("SELECT * FROM video_jobs WHERE status = 'pending' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$job) {
    echo "Sin trabajos de video pendientes.\n";
    exit(0);
}

$jobId = (int)$job['id'];
$epId = (int)$job['episode_id'];
$input = (string)$job['input_path'];
$now = gmdate('Y-m-d H:i:s');

$claim = $pdo->prepare("UPDATE video_jobs SET status = 'processing', attempts = attempts + 1, updated_at = ? WHERE id = ? AND status = 'pending'");
$claim->execute([$now, $jobId]);
if ($claim->rowCount() === 0) exit(0);

$fail = function (string $msg) use ($pdo, $jobId, $epId): void {
    $ts = gmdate('Y-m-d H:i:s');
    $pdo->prepare("UPDATE video_jobs SET status = 'failed', error_log = ?, updated_at = ? WHERE id = ?")->execute([$msg, $ts, $jobId]);
    $pdo->prepare("UPDATE episode_media SET status = 'failed', error_log = ?, updated_at = ? WHERE episode_id = ?")->execute([$msg, $ts, $epId]);
    fwrite(STDERR, "[video_worker] job=$jobId ep=$epId failed: $msg\n");
    exit(1);
};

if (!file_exists($input)) $fail("Archivo no encontrado: $input");

$probe = vp_probe($input);
$warnings = '';
if ($probe['width'] > 0 && $probe['height'] > 0 && min($probe['width'], $probe['height']) < 1080) {
    $warnings = "Advertencia: resolución menor a 1080p ({$probe['width']}x{$probe['height']})";
}

$outDir = $root . "/storage/media/video/ep_{$epId}";
$hlsDir = $outDir . '/hls';
if (!is_dir($hlsDir) && !mkdir($hlsDir, 0755, true)) $fail("No se pudo crear $hlsDir");

$masterMP4 = "$outDir/master.mp4";
$audioOut = "$outDir/audio.m4a";

$exec = function (string $cmd, string $label) use ($fail): void {
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    if ($code !== 0) $fail("$label: " . implode("\n", array_slice($output, -10)));
};

// 1. MP4 maestro (H.264 High, SDR, CFR, AAC estéreo 48kHz, +faststart)
$exec(sprintf('ffmpeg -y -i %s -c:v libx264 -profile:v high -pix_fmt yuv420p -preset veryfast -crf 21 -vsync cfr -r 30 -c:a aac -b:a 192k -ar 48000 -ac 2 -movflags +faststart %s', escapeshellarg($input), escapeshellarg($masterMP4)), 'MP4');

// 2. Variantes HLS 720p y 480p (.ts)
$exec(sprintf('ffmpeg -y -i %s -vf scale=-2:720 -c:v libx264 -preset veryfast -b:v 2800k -c:a aac -b:a 128k -ar 48000 -hls_time 6 -hls_playlist_type vod -hls_segment_filename %s %s', escapeshellarg($masterMP4), escapeshellarg("$hlsDir/720p_%03d.ts"), escapeshellarg("$hlsDir/720p.m3u8")), 'HLS 720p');
$exec(sprintf('ffmpeg -y -i %s -vf scale=-2:480 -c:v libx264 -preset veryfast -b:v 1200k -c:a aac -b:a 96k -ar 48000 -hls_time 6 -hls_playlist_type vod -hls_segment_filename %s %s', escapeshellarg($masterMP4), escapeshellarg("$hlsDir/480p_%03d.ts"), escapeshellarg("$hlsDir/480p.m3u8")), 'HLS 480p');
file_put_contents("$hlsDir/master.m3u8", "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-STREAM-INF:BANDWIDTH=2928000,RESOLUTION=1280x720\n720p.m3u8\n#EXT-X-STREAM-INF:BANDWIDTH=1296000,RESOLUTION=854x480\n480p.m3u8\n");

// 3. Audio derivativo normalizado a -16 LUFS
$exec(sprintf('ffmpeg -y -i %s -vn -af loudnorm=I=-16:TP=-1.5:LRA=11 -c:a aac -b:a 128k -ar 48000 -ac 2 -movflags +faststart %s', escapeshellarg($masterMP4), escapeshellarg($audioOut)), 'Audio LUFS');

$final = vp_probe($masterMP4);
$ts = gmdate('Y-m-d H:i:s');
$pdo->prepare("UPDATE episode_media SET audio_url=?, audio_size_bytes=?, audio_duration=?, video_source_url=?, hls_manifest_url=?, width=?, height=?, fps=?, vcodec=?, acodec=?, video_size_bytes=?, has_vfr=?, status='ready', error_log=?, updated_at=? WHERE episode_id=?")->execute([
    "/storage/media/video/ep_{$epId}/audio.m4a",
    (int)filesize($audioOut),
    $final['duration'],
    "/storage/media/video/ep_{$epId}/master.mp4",
    "/storage/media/video/ep_{$epId}/hls/master.m3u8",
    $final['width'],
    $final['height'],
    $final['fps'],
    $final['vcodec'],
    $final['acodec'],
    (int)filesize($masterMP4),
    $probe['has_vfr'],
    $warnings,
    $ts,
    $epId,
]);
// Si el episodio no tiene audio propio, usar el audio.m4a extraído para el reproductor y RSS clásico
$epRow = $pdo->prepare("SELECT audio_url FROM episodes WHERE id = ? LIMIT 1");
$epRow->execute([$epId]);
$curAudio = trim((string)($epRow->fetchColumn() ?: ''));
if ($curAudio === '') {
    $pdo->prepare("UPDATE episodes SET audio_url = ?, audio_bytes = ?, duration_secs = ? WHERE id = ?")
        ->execute(["/storage/media/video/ep_{$epId}/audio.m4a", (int)filesize($audioOut), $final['duration'], $epId]);
}
$pdo->prepare("UPDATE video_jobs SET status='ready', error_log=?, updated_at=? WHERE id=?")->execute([$warnings, $ts, $jobId]);
echo "Job #$jobId (ep $epId) completado correctamente.\n";
