<?php
declare(strict_types=1);

function vm_ensure_schema(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $pk = $driver === 'pgsql' ? 'BIGSERIAL PRIMARY KEY'
        : ($driver === 'mysql' ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');

    $pdo->exec("CREATE TABLE IF NOT EXISTS voicemail_messages (
        id $pk,
        episode_id INTEGER NOT NULL,
        parent_id INTEGER DEFAULT NULL REFERENCES voicemail_messages(id) ON DELETE CASCADE,
        author_name TEXT NOT NULL,
        audio_url TEXT NOT NULL,
        audio_path TEXT NOT NULL,
        duration_secs INTEGER NOT NULL DEFAULT 0,
        mime_type TEXT NOT NULL DEFAULT 'audio/webm',
        created_at TEXT NOT NULL DEFAULT ''
    )");
}

function vm_list_tree(PDO $pdo, int $episodeId): array {
    vm_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM voicemail_messages WHERE episode_id = ? ORDER BY id ASC');
    $st->execute([$episodeId]);
    $byId = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['replies'] = [];
        $byId[(int)$row['id']] = $row;
    }
    $roots = [];
    foreach ($byId as $id => &$node) {
        $pid = (int)($node['parent_id'] ?? 0);
        if ($pid > 0 && isset($byId[$pid])) {
            $byId[$pid]['replies'][] = &$node;
        } else {
            $roots[] = &$node;
        }
    }
    unset($node);
    return $roots;
}

function vm_delete_thread(PDO $pdo, int $rootId): int {
    vm_ensure_schema($pdo);
    $rows = $pdo->query('SELECT id, parent_id, audio_path FROM voicemail_messages')->fetchAll(PDO::FETCH_ASSOC);
    $children = [];
    $paths = [];
    $exists = false;
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if ($id === $rootId) $exists = true;
        $paths[$id] = (string)$r['audio_path'];
        $pid = (int)($r['parent_id'] ?? 0);
        if ($pid > 0) $children[$pid][] = $id;
    }
    if (!$exists) return 0;

    $toDelete = [];
    $queue = [$rootId];
    while ($queue) {
        $curr = array_shift($queue);
        $toDelete[] = $curr;
        foreach ($children[$curr] ?? [] as $cid) {
            $queue[] = $cid;
        }
    }
    $del = $pdo->prepare('DELETE FROM voicemail_messages WHERE id = ?');
    foreach ($toDelete as $id) {
        if (!empty($paths[$id]) && is_file($paths[$id])) {
            @unlink($paths[$id]);
        }
        $del->execute([$id]);
    }
    return count($toDelete);
}
