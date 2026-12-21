#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$rootDir = dirname(__DIR__);
require_once $rootDir . '/includes/db.php';
require_once $rootDir . '/includes/transcript.php';

$loop = in_array('--loop', $argv, true);
$pruneDays = 0;
foreach ($argv as $arg) {
    if (preg_match('/^--prune-voicemail-days=(\d+)$/', $arg, $m)) {
        $pruneDays = (int)$m[1];
    }
}

$pdo = kp_db();
kp_transcript_ensure_schema($pdo);

if ($pruneDays > 0) {
    $pruned = kp_transcript_prune_voicemail($pdo, $pruneDays);
    if ($pruned > 0) {
        echo "[transcript_worker] Pruned {$pruned} voicemail audio file(s) older than {$pruneDays} days.\n";
    }
}

do {
    $processed = 0;
    while (kp_transcript_process_next($pdo, $rootDir)) {
        $processed++;
    }
    if (!$loop) break;
    if ($processed === 0) sleep(5);
} while (true);
