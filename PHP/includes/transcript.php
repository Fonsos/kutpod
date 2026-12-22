<?php
declare(strict_types=1);

// ============================================================================
// KutPod · Whisper Transcription Helpers (Episodes + Voicemail)
// ============================================================================

function kp_transcript_ensure_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS transcript_jobs (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            target_type TEXT NOT NULL,
            target_id   INTEGER NOT NULL,
            source_path TEXT NOT NULL,
            language    TEXT NOT NULL DEFAULT 'auto',
            status      TEXT NOT NULL DEFAULT 'pending',
            error_log   TEXT,
            created_at  TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at  TEXT NOT NULL DEFAULT (datetime('now'))
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_transcript_jobs_status ON transcript_jobs(status, id)");

    // Ensure voicemail_messages.transcript_text exists when voicemail table is present
    $hasVm = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='voicemail_messages'")->fetchColumn();
    if ($hasVm) {
        $cols = $pdo->query("PRAGMA table_info(voicemail_messages)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('transcript_text', $cols, true)) {
            $pdo->exec("ALTER TABLE voicemail_messages ADD COLUMN transcript_text TEXT");
        }
    }

    // Ensure podcasts.auto_transcript exists (default 1 = enabled per podcast when episode transcription is active)
    $hasPod = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='podcasts'")->fetchColumn();
    if ($hasPod) {
        $pcols = $pdo->query("PRAGMA table_info(podcasts)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('auto_transcript', $pcols, true)) {
            $pdo->exec("ALTER TABLE podcasts ADD COLUMN auto_transcript INTEGER NOT NULL DEFAULT 1");
        }
    }
}

function kp_transcript_setting(PDO $pdo, string $key, string $default = '1'): string {
    try {
        $st = $pdo->prepare("SELECT v FROM settings WHERE k = ? LIMIT 1");
        $st->execute([$key]);
        $val = $st->fetchColumn();
        if ($val !== false && $val !== null && $val !== '') {
            return (string)$val;
        }
    } catch (Throwable $e) {
    }
    return $default;
}

function kp_transcript_voicemail_allowed(PDO $pdo): bool {
    return kp_transcript_setting($pdo, 'transcript_voicemail_enabled', '1') === '1';
}

function kp_transcript_episode_allowed(PDO $pdo, int $podcastId): bool {
    if (kp_transcript_setting($pdo, 'transcript_episodes_enabled', '1') !== '1') {
        return false;
    }
    if ($podcastId <= 0) return true;
    kp_transcript_ensure_schema($pdo);
    try {
        $st = $pdo->prepare("SELECT COALESCE(auto_transcript, 1) FROM podcasts WHERE id = ? LIMIT 1");
        $st->execute([$podcastId]);
        $v = $st->fetchColumn();
        return $v === false ? true : ((int)$v === 1);
    } catch (Throwable $e) {
        return true;
    }
}

function kp_transcript_find_whisper(): string {
    $env = trim((string)getenv('KUTPOD_WHISPER_BIN'));
    $candidates = array_filter([
        $env,
        '/usr/local/bin/whisper-cli',
        '/opt/whisper.cpp/build/bin/whisper-cli',
        '/usr/bin/whisper-cli',
        trim((string)@shell_exec('command -v whisper-cli 2>/dev/null')),
    ]);
    foreach ($candidates as $c) {
        if ($c !== '' && is_file($c) && is_executable($c)) {
            return $c;
        }
    }
    return '';
}

function kp_transcript_find_model(): string {
    $env = trim((string)getenv('KUTPOD_WHISPER_MODEL'));
    $candidates = array_filter([
        $env,
        '/opt/whisper.cpp/models/ggml-small.bin',
        '/opt/whisper.cpp/models/ggml-base.bin',
        '/opt/whisper.cpp/models/ggml-medium.bin',
        '/opt/whisper.cpp/models/ggml-tiny.bin',
    ]);
    foreach ($candidates as $c) {
        if ($c !== '' && is_file($c)) {
            return $c;
        }
    }
    return '';
}

function kp_transcript_enqueue(PDO $pdo, string $targetType, int $targetId, string $sourcePath, string $lang = 'auto'): int {
    kp_transcript_ensure_schema($pdo);
    $sourcePath = trim($sourcePath);
    if ($targetId <= 0 || $sourcePath === '') return 0;

    $st = $pdo->prepare("SELECT id FROM transcript_jobs WHERE target_type = ? AND target_id = ? AND status IN ('pending', 'processing') LIMIT 1");
    $st->execute([$targetType, $targetId]);
    $existing = (int)($st->fetchColumn() ?: 0);
    if ($existing > 0) return $existing;

    $ins = $pdo->prepare("INSERT INTO transcript_jobs (target_type, target_id, source_path, language, status) VALUES (?, ?, ?, ?, 'pending')");
    $ins->execute([$targetType, $targetId, $sourcePath, $lang ?: 'auto']);
    return (int)$pdo->lastInsertId();
}

function kp_transcript_resolve_source(string $sourcePath, string $rootDir): string {
    $p = trim($sourcePath);
    if ($p === '') return '';
    if (is_file($p)) return $p;
    if (str_starts_with($p, '/media/')) {
        $cand = $rootDir . '/storage' . $p;
        if (is_file($cand)) return $cand;
        $cand2 = $rootDir . $p;
        if (is_file($cand2)) return $cand2;
    }
    if (str_starts_with($p, '/storage/')) {
        $cand = $rootDir . $p;
        if (is_file($cand)) return $cand;
    }
    if (preg_match('#^/video/(\d+)/(.+)$#', $p, $m)) {
        $cand = $rootDir . '/storage/media/video/ep_' . (int)$m[1] . '/' . ltrim($m[2], '/');
        if (is_file($cand)) return $cand;
    }
    return '';
}

function kp_transcript_run_whisper(string $sourceFile, string $outPrefix, string $lang = 'auto'): array {
    $whisper = kp_transcript_find_whisper();
    $model = kp_transcript_find_model();
    if ($whisper === '' || $model === '') {
        return ['ok' => false, 'error' => 'whisper-cli o modelo ggml no encontrado en el servidor.'];
    }
    if (!function_exists('kp_get_ffmpeg_cmd')) {
        @require_once __DIR__ . '/ffmpeg.php';
    }
    $ffmpeg = function_exists('kp_get_ffmpeg_cmd') ? kp_get_ffmpeg_cmd('ffmpeg') : false;
    if ($ffmpeg === false || $ffmpeg === '') {
        return ['ok' => false, 'error' => 'ffmpeg no está instalado en el servidor.'];
    }
    if (!is_file($sourceFile)) {
        return ['ok' => false, 'error' => 'Archivo fuente no encontrado: ' . $sourceFile];
    }

    $tmpWav = $outPrefix . '_16k.wav';
    $cmdFf = sprintf(
        '%s -y -i %s -ar 16000 -ac 1 -c:a pcm_s16le %s 2>&1',
        $ffmpeg,
        escapeshellarg($sourceFile),
        escapeshellarg($tmpWav)
    );
    $ffOut = [];
    $ffCode = 0;
    @exec($cmdFf, $ffOut, $ffCode);
    if ($ffCode !== 0 || !is_file($tmpWav) || filesize($tmpWav) <= 0) {
        @unlink($tmpWav);
        return ['ok' => false, 'error' => 'Error convirtiendo audio a WAV 16kHz: ' . implode("\n", array_slice($ffOut, -5))];
    }

    $langArg = ($lang !== '' && $lang !== 'auto') ? $lang : 'auto';
    $cmdWh = sprintf(
        '%s -m %s -l %s -f %s -ovtt -oj -otxt -of %s 2>&1',
        escapeshellcmd($whisper),
        escapeshellarg($model),
        escapeshellarg($langArg),
        escapeshellarg($tmpWav),
        escapeshellarg($outPrefix)
    );
    $whOut = [];
    $whCode = 0;
    @exec($cmdWh, $whOut, $whCode);
    @unlink($tmpWav);

    if ($whCode !== 0) {
        return ['ok' => false, 'error' => 'whisper-cli falló: ' . implode("\n", array_slice($whOut, -8))];
    }

    $vttFile = $outPrefix . '.vtt';
    $jsonFile = $outPrefix . '.json';
    $txtFile = $outPrefix . '.txt';
    $text = is_file($txtFile) ? trim((string)file_get_contents($txtFile)) : '';

    return [
        'ok'   => true,
        'vtt'  => is_file($vttFile) ? $vttFile : '',
        'json' => is_file($jsonFile) ? $jsonFile : '',
        'txt'  => is_file($txtFile) ? $txtFile : '',
        'text' => preg_replace('/\s+/u', ' ', $text) ?? $text,
        'error' => '',
    ];
}

function kp_transcript_process_next(PDO $pdo, string $rootDir): bool {
    kp_transcript_ensure_schema($pdo);
    $job = $pdo->query("SELECT * FROM transcript_jobs WHERE status = 'pending' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$job) return false;

    $jobId = (int)$job['id'];
    $pdo->prepare("UPDATE transcript_jobs SET status = 'processing', updated_at = datetime('now') WHERE id = ?")->execute([$jobId]);

    $src = kp_transcript_resolve_source((string)$job['source_path'], $rootDir);
    if ($src === '') {
        $pdo->prepare("UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?")
            ->execute(['Archivo de origen no encontrado: ' . (string)$job['source_path'], $jobId]);
        return true;
    }

    $tmpDir = sys_get_temp_dir() . '/kp_transcript_' . $jobId . '_' . bin2hex(random_bytes(4));
    @mkdir($tmpDir, 0775, true);
    $prefix = $tmpDir . '/out';

    $res = kp_transcript_run_whisper($src, $prefix, (string)($job['language'] ?? 'auto'));
    if (!$res['ok']) {
        $pdo->prepare("UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?")
            ->execute([(string)$res['error'], $jobId]);
        @array_map('unlink', glob($tmpDir . '/*') ?: []);
        @rmdir($tmpDir);
        return true;
    }

    if ($job['target_type'] === 'episode') {
        $uploadsDir = $rootDir . '/media/uploads';
        if (!is_dir($uploadsDir)) @mkdir($uploadsDir, 0775, true);
        $epId = (int)$job['target_id'];
        $vttDest = $uploadsDir . '/ep_' . $epId . '_transcript.vtt';
        $jsonDest = $uploadsDir . '/ep_' . $epId . '_transcript.json';
        if ($res['vtt'] !== '') @rename($res['vtt'], $vttDest);
        if ($res['json'] !== '') @rename($res['json'], $jsonDest);
        if (is_file($vttDest)) {
            $relUrl = '/media/uploads/ep_' . $epId . '_transcript.vtt';
            $pdo->prepare("UPDATE episodes SET transcript_url = COALESCE(NULLIF(transcript_url, ''), ?), updated_at = datetime('now') WHERE id = ?")
                ->execute([$relUrl, $epId]);
        }
    } elseif ($job['target_type'] === 'voicemail') {
        $vmId = (int)$job['target_id'];
        $txt = trim((string)$res['text']);
        if ($txt !== '') {
            $pdo->prepare("UPDATE voicemail_messages SET transcript_text = ? WHERE id = ?")
                ->execute([$txt, $vmId]);
        }
    }

    @array_map('unlink', glob($tmpDir . '/*') ?: []);
    @rmdir($tmpDir);

    $pdo->prepare("UPDATE transcript_jobs SET status = 'ready', error_log = NULL, updated_at = datetime('now') WHERE id = ?")->execute([$jobId]);
    return true;
}

function kp_transcript_prune_voicemail(PDO $pdo, int $days): int {
    if ($days <= 0) return 0;
    kp_transcript_ensure_schema($pdo);
    $st = $pdo->prepare("SELECT id, audio_path FROM voicemail_messages WHERE audio_path != '' AND COALESCE(transcript_text, '') != '' AND created_at <= datetime('now', ?)");
    $st->execute(['-' . $days . ' days']);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $pruned = 0;
    $upd = $pdo->prepare("UPDATE voicemail_messages SET audio_path = '' WHERE id = ?");
    foreach ($rows as $r) {
        $p = (string)$r['audio_path'];
        if ($p !== '' && is_file($p)) @unlink($p);
        $upd->execute([(int)$r['id']]);
        $pruned++;
    }
    return $pruned;
}
