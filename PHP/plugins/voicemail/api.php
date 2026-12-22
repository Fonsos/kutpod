<?php
declare(strict_types=1);

// ============================================================================
// KutPod · Voicemail Plugin · Public API (list / submit / audio)
// ============================================================================

$rootDir = dirname(__DIR__, 2);
require_once $rootDir . '/includes/db.php';
require_once $rootDir . '/includes/helpers.php';
require_once $rootDir . '/includes/transcript.php';
require_once __DIR__ . '/voicemail.php';

$action = (string)($_GET['action'] ?? $_POST['action'] ?? 'list');

// Only enforce active plugin for mutating/listing endpoints
if (!function_exists('kp_plugin_is_active') || !kp_plugin_is_active('voicemail')) {
    http_response_code(404);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'error' => 'Voicemail plugin is not active.']);
    exit;
}

$pdo = kp_db();
vm_ensure_schema($pdo);

$storageDir = $rootDir . '/storage/voicemail';

// ── GET ?action=list&episode_id=X ───────────────────────────────────────────
if ($action === 'list') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $episodeId = (int)($_GET['episode_id'] ?? 0);
    if ($episodeId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Missing episode_id.']);
        exit;
    }
    $tree = vm_list_tree($pdo, $episodeId);
    echo json_encode(['ok' => true, 'messages' => $tree], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

// ── GET ?action=audio&id=X ──────────────────────────────────────────────────
if ($action === 'audio') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        http_response_code(404);
        exit;
    }
    $st = $pdo->prepare('SELECT audio_path, mime_type FROM voicemail_messages WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row || empty($row['audio_path'])) {
        http_response_code(404);
        exit;
    }

    $baseReal = realpath($storageDir);
    $fileReal = realpath((string)$row['audio_path']);
    if ($baseReal === false || $fileReal === false || strpos($fileReal, $baseReal . DIRECTORY_SEPARATOR) !== 0 || !is_file($fileReal)) {
        http_response_code(404);
        exit;
    }

    $size = filesize($fileReal);
    $mime = (string)($row['mime_type'] ?: 'audio/webm');
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: public, max-age=86400');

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

    $fp = fopen($fileReal, 'rb');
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
}

// ── POST ?action=submit ─────────────────────────────────────────────────────
if ($action === 'submit') {
    header('Content-Type: application/json; charset=utf-8');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
        exit;
    }

    $episodeId = (int)($_POST['episode_id'] ?? 0);
    $parentId = isset($_POST['parent_id']) && $_POST['parent_id'] !== '' ? (int)$_POST['parent_id'] : null;
    if ($parentId !== null && $parentId <= 0) {
        $parentId = null;
    }
    $authorName = trim((string)($_POST['author_name'] ?? ''));
    if ($authorName === '') {
        $authorName = 'Oyente';
    }
    $authorName = mb_substr($authorName, 0, 80);
    $durationSecs = max(0, (int)($_POST['duration_secs'] ?? 0));
    $transcriptText = mb_substr(trim((string)($_POST['transcript_text'] ?? '')), 0, 2000);

    if ($episodeId <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Episodio inválido.']);
        exit;
    }
    if ($durationSecs > 185) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'El audio supera el máximo permitido de 3 minutos.']);
        exit;
    }

    // Validate episode exists
    $epCheck = $pdo->prepare('SELECT id FROM episodes WHERE id = ? LIMIT 1');
    $epCheck->execute([$episodeId]);
    if (!$epCheck->fetchColumn()) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Episodio no encontrado.']);
        exit;
    }

    // Validate parent belongs to same episode if provided
    if ($parentId !== null) {
        $pCheck = $pdo->prepare('SELECT id FROM voicemail_messages WHERE id = ? AND episode_id = ? LIMIT 1');
        $pCheck->execute([$parentId, $episodeId]);
        if (!$pCheck->fetchColumn()) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Mensaje padre inválido.']);
            exit;
        }
    }

    $hasAudio = !empty($_FILES['audio']) && is_array($_FILES['audio']) && ($_FILES['audio']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
    if (!$hasAudio && $transcriptText === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Envía un archivo de audio o un comentario de texto.']);
        exit;
    }

    $destPath = '';
    $mimeType = 'text/plain';
    if ($hasAudio) {
        $file = $_FILES['audio'];
        $maxBytes = 15 * 1024 * 1024; // 15 MB
        if ((int)$file['size'] <= 0 || (int)$file['size'] > $maxBytes) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'El archivo de audio debe pesar entre 1 byte y 15 MB.']);
            exit;
        }

        $origName = (string)($file['name'] ?? 'voicemail.webm');
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        $allowedExt = [
            'webm' => 'audio/webm',
            'ogg'  => 'audio/ogg',
            'opus' => 'audio/ogg',
            'mp3'  => 'audio/mpeg',
            'm4a'  => 'audio/mp4',
            'mp4'  => 'audio/mp4',
            'wav'  => 'audio/wav',
        ];
        if (!isset($allowedExt[$ext])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Formato de audio no soportado. Usa webm, ogg, opus, mp3, m4a o wav.']);
            exit;
        }
        $mimeType = $allowedExt[$ext];

        if (!is_dir($storageDir) && !@mkdir($storageDir, 0775, true) && !is_dir($storageDir)) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'No se pudo crear el directorio de almacenamiento de voicemail.']);
            exit;
        }

        $rand = bin2hex(random_bytes(8));
        $filename = sprintf('vm_%d_%s.%s', $episodeId, $rand, $ext);
        $destPath = $storageDir . '/' . $filename;

        if (!move_uploaded_file((string)$file['tmp_name'], $destPath)) {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'Error al guardar el archivo de audio.']);
            exit;
        }

        // Optional server-side duration verification with ffprobe
        if (!function_exists('kp_get_ffmpeg_cmd')) {
            @require_once __DIR__ . '/../../includes/ffmpeg.php';
        }
        $ffprobe = function_exists('kp_get_ffmpeg_cmd') ? kp_get_ffmpeg_cmd('ffprobe') : false;
        if ($ffprobe !== false && $ffprobe !== '') {
            $cmd = $ffprobe . ' -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 ' . escapeshellarg($destPath) . ' 2>/dev/null';
            $probeOut = trim((string)@shell_exec($cmd));
            if (is_numeric($probeOut)) {
                $realDur = (int)ceil((float)$probeOut);
                if ($realDur > 185) {
                    @unlink($destPath);
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => 'El audio supera el máximo permitido de 3 minutos.']);
                    exit;
                }
                if ($realDur > 0) {
                    $durationSecs = $realDur;
                }
            }
        }
    }

    $now = gmdate('Y-m-d\TH:i:s\Z');
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if ($driver === 'pgsql') {
        $ins = $pdo->prepare('INSERT INTO voicemail_messages (episode_id, parent_id, author_name, audio_url, audio_path, duration_secs, mime_type, transcript_text, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id');
        $ins->execute([$episodeId, $parentId, $authorName, '', $destPath, $durationSecs, $mimeType, $transcriptText, $now]);
        $newId = (int)$ins->fetchColumn();
    } else {
        $ins = $pdo->prepare('INSERT INTO voicemail_messages (episode_id, parent_id, author_name, audio_url, audio_path, duration_secs, mime_type, transcript_text, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $ins->execute([$episodeId, $parentId, $authorName, '', $destPath, $durationSecs, $mimeType, $transcriptText, $now]);
        $newId = (int)$pdo->lastInsertId();
    }

    $audioUrl = $hasAudio ? ('/plugins/voicemail/api.php?action=audio&id=' . $newId) : '';
    if ($audioUrl !== '') {
        $upd = $pdo->prepare('UPDATE voicemail_messages SET audio_url = ? WHERE id = ?');
        $upd->execute([$audioUrl, $newId]);
        if ($transcriptText === '' && kp_transcript_voicemail_allowed($pdo)) {
            kp_transcript_enqueue($pdo, 'voicemail', $newId, $destPath);
        }
    }

    // Registrar alerta en el panel de administración
    if (function_exists('kp_alert')) {
        $epTitle = '';
        $tStmt = $pdo->prepare('SELECT title FROM episodes WHERE id = ? LIMIT 1');
        $tStmt->execute([$episodeId]);
        $epTitle = trim((string)($tStmt->fetchColumn() ?: ''));
        $label = $epTitle !== '' ? $epTitle : ('Episodio #' . $episodeId);
        $isReply = ($parentId !== null && $parentId > 0);
        $alertTitle = $isReply
            ? "Nueva respuesta de voz de {$authorName}"
            : "Nuevo mensaje de voz de {$authorName}";
        $alertBody = $isReply
            ? "{$authorName} respondió al mensaje #{$parentId} en \"{$label}\" ({$durationSecs}s)."
            : "{$authorName} dejó una nota de voz en \"{$label}\" ({$durationSecs}s).";
        kp_alert('voicemail', $alertTitle, $alertBody, '/admin/voicemail', [
            'actor_name' => $authorName,
            'action_type' => $isReply ? 'voicemail_reply' : 'voicemail_new',
        ]);
    }

    echo json_encode([
        'ok' => true,
        'id' => $newId,
        'audio_url' => $audioUrl,
        'duration_secs' => $durationSecs,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

http_response_code(400);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
