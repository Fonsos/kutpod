<?php
/**
 * KutPod · Migrador de Datos Multi-BD (SQLite <-> PostgreSQL <-> MariaDB/MySQL)
 *
 * Uso:
 *   php cli/migrate-db-data.php \
 *     --target-driver=sqlite|pgsql|mysql \
 *     [--target-host=127.0.0.1] [--target-port=5432|3306] \
 *     [--target-name=kutpod] [--target-user=kutpod] [--target-pass=secret] \
 *     [--target-path=/ruta/kutpod.db] [--yes]
 */

if (php_sapi_name() !== 'cli') {
  http_response_code(403);
  exit("Solo CLI.\n");
}

$ROOT = dirname(__DIR__);
require_once $ROOT . '/includes/db.php';

$opts = [];
foreach (array_slice($argv, 1) as $arg) {
  if ($arg === '--yes' || $arg === '-y') {
    $opts['yes'] = true;
  } elseif (str_starts_with($arg, '--') && str_contains($arg, '=')) {
    [$k, $v] = explode('=', substr($arg, 2), 2);
    $opts[$k] = $v;
  }
}

$targetDriver = kp_normalize_db_driver((string)($opts['target-driver'] ?? ''));
if (empty($opts['target-driver']) || !in_array($targetDriver, ['sqlite', 'pgsql', 'mysql'], true)) {
  fwrite(STDERR, "Uso: php cli/migrate-db-data.php --target-driver=sqlite|pgsql|mysql [opciones]\n");
  exit(1);
}

$srcCfg = kp_db_config();
$dstCfg = [
  'driver' => $targetDriver,
  'host'   => (string)($opts['target-host'] ?? '127.0.0.1'),
  'port'   => (string)($opts['target-port'] ?? ($targetDriver === 'mysql' ? '3306' : '5432')),
  'name'   => (string)($opts['target-name'] ?? 'kutpod'),
  'user'   => (string)($opts['target-user'] ?? 'kutpod'),
  'pass'   => (string)($opts['target-pass'] ?? ''),
  'path'   => (string)($opts['target-path'] ?? ($ROOT . '/storage/kutpod.db')),
];

echo "Origen:  {$srcCfg['driver']}\n";
echo "Destino: {$dstCfg['driver']}\n";

$srcPdo = kp_connect_pdo($srcCfg);
$dstPdo = kp_connect_pdo($dstCfg);

// 1. Inicializar esquema base en destino
$schemaSql = @file_get_contents($ROOT . '/storage/schema.sql');
if ($schemaSql) {
  $dstPdo->exec($schemaSql);
}

// Tablas adicionales creadas dinámicamente por módulos/plugins
$extraDdl = [
  "CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT, updated_at TEXT DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS alerts (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, title TEXT NOT NULL, body TEXT, link TEXT, actor_url TEXT, action_type TEXT, actor_avatar TEXT, actor_name TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')), read_at TEXT)",
  "CREATE TABLE IF NOT EXISTS updates (id INTEGER PRIMARY KEY AUTOINCREMENT, from_version TEXT NOT NULL, to_version TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'applied', backup_path TEXT, applied_at TEXT NOT NULL DEFAULT (datetime('now')), rolled_back_at TEXT)",
  "CREATE TABLE IF NOT EXISTS ap_keys (podcast_id INTEGER PRIMARY KEY REFERENCES podcasts(id) ON DELETE CASCADE, public_key TEXT NOT NULL, private_key TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS ap_outbox (id INTEGER PRIMARY KEY AUTOINCREMENT, podcast_id INTEGER NOT NULL REFERENCES podcasts(id) ON DELETE CASCADE, activity_id TEXT NOT NULL UNIQUE, type TEXT NOT NULL, object_json TEXT NOT NULL, published TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS ap_delivery (id INTEGER PRIMARY KEY AUTOINCREMENT, outbox_id INTEGER NOT NULL REFERENCES ap_outbox(id) ON DELETE CASCADE, inbox TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT, next_try TEXT NOT NULL DEFAULT (datetime('now')), delivered_at TEXT)",
  "CREATE TABLE IF NOT EXISTS ap_likes (id INTEGER PRIMARY KEY AUTOINCREMENT, podcast_id INTEGER NOT NULL REFERENCES podcasts(id) ON DELETE CASCADE, episode_id INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE, actor_url TEXT NOT NULL, actor_name TEXT, actor_handle TEXT, actor_avatar TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(episode_id, actor_url))",
  "CREATE TABLE IF NOT EXISTS ap_followers (id INTEGER PRIMARY KEY AUTOINCREMENT, podcast_id INTEGER NOT NULL REFERENCES podcasts(id) ON DELETE CASCADE, actor_url TEXT NOT NULL, handle TEXT NOT NULL, inbox TEXT, followed_at TEXT NOT NULL DEFAULT (datetime('now')), UNIQUE(podcast_id, actor_url))",
  "CREATE TABLE IF NOT EXISTS op3_hits (id INTEGER PRIMARY KEY AUTOINCREMENT, ts TEXT NOT NULL DEFAULT (datetime('now')), hour TEXT NOT NULL, episode_id INTEGER REFERENCES episodes(id) ON DELETE CASCADE, podcast_id INTEGER REFERENCES podcasts(id) ON DELETE CASCADE, server_url TEXT NOT NULL, hashed_ip TEXT NOT NULL, user_agent TEXT, referer TEXT, range_header TEXT, method TEXT NOT NULL DEFAULT 'GET', country TEXT, region TEXT, region_name TEXT, timezone TEXT, metro_code TEXT, asn TEXT, continent TEXT, processed INTEGER NOT NULL DEFAULT 0)",
  "CREATE TABLE IF NOT EXISTS op3_downloads (download_hash TEXT NOT NULL, date TEXT NOT NULL, ts TEXT NOT NULL, episode_id INTEGER REFERENCES episodes(id) ON DELETE CASCADE, podcast_id INTEGER REFERENCES podcasts(id) ON DELETE CASCADE, audience_id TEXT NOT NULL, hashed_ip TEXT, agent_type TEXT, agent_name TEXT, device_type TEXT, device_name TEXT, referrer_type TEXT, referrer_name TEXT, country TEXT, region TEXT, region_name TEXT, timezone TEXT, metro_code TEXT, asn TEXT, continent TEXT, bot_type TEXT, tags TEXT, PRIMARY KEY (download_hash, date))",
  "CREATE TABLE IF NOT EXISTS op3_stats_daily (date TEXT NOT NULL, episode_id INTEGER NOT NULL, podcast_id INTEGER NOT NULL, downloads INTEGER NOT NULL DEFAULT 0, unique_listeners INTEGER NOT NULL DEFAULT 0, bot_downloads INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (date, episode_id))",
  "CREATE TABLE IF NOT EXISTS op3_geo_daily (date TEXT NOT NULL, episode_id INTEGER NOT NULL, country TEXT, region TEXT, downloads INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (date, episode_id, country, region))",
  "CREATE TABLE IF NOT EXISTS op3_apps_daily (date TEXT NOT NULL, episode_id INTEGER NOT NULL, app_name TEXT, device_type TEXT, downloads INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (date, episode_id, app_name, device_type))",
  "CREATE TABLE IF NOT EXISTS op3_botip_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT NOT NULL, rule_json TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'manual', note TEXT, updated_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS op3_playback_daily (date TEXT NOT NULL, episode_id INTEGER NOT NULL, podcast_id INTEGER NOT NULL, play_count INTEGER NOT NULL DEFAULT 0, completed_count INTEGER NOT NULL DEFAULT 0, total_secs INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (date, episode_id))",
  "CREATE TABLE IF NOT EXISTS login_attempts (ip TEXT PRIMARY KEY, attempts INTEGER NOT NULL DEFAULT 0, locked_until TEXT)",
  "CREATE TABLE IF NOT EXISTS editor_api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, label TEXT NOT NULL, token_hash TEXT NOT NULL UNIQUE, prefix TEXT, last_used_at INTEGER, created_at INTEGER NOT NULL)",
  "CREATE TABLE IF NOT EXISTS import_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, podcast_id INTEGER NOT NULL, rss_url TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'pending', total_items INTEGER NOT NULL DEFAULT 0, processed_items INTEGER NOT NULL DEFAULT 0, last_error TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')), updated_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS import_job_events (id INTEGER PRIMARY KEY AUTOINCREMENT, job_id INTEGER NOT NULL, level TEXT NOT NULL DEFAULT 'info', message TEXT NOT NULL, created_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS cache (k TEXT PRIMARY KEY, v TEXT NOT NULL, expires_at INTEGER NOT NULL)",
  "CREATE TABLE IF NOT EXISTS premium_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, podcast_id INTEGER NOT NULL, email TEXT NOT NULL, token TEXT NOT NULL UNIQUE, status TEXT NOT NULL DEFAULT 'active', created_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS premium_access_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, token_id INTEGER, episode_id INTEGER, ip TEXT, user_agent TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS apple_reporter_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, podcast_id INTEGER, status TEXT, message TEXT, created_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS youtube_episode_stats (episode_id INTEGER PRIMARY KEY, views INTEGER NOT NULL DEFAULT 0, likes INTEGER NOT NULL DEFAULT 0, comments INTEGER NOT NULL DEFAULT 0, updated_at TEXT NOT NULL DEFAULT (datetime('now')))",
  "CREATE TABLE IF NOT EXISTS youtube_stats_daily (date TEXT NOT NULL, podcast_id INTEGER NOT NULL, views INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (date, podcast_id))"
];
foreach ($extraDdl as $ddl) {
  try { $dstPdo->exec($ddl); } catch (Throwable $e) {}
}

// 2. Listar tablas del origen en orden seguro para FKs (padres antes que hijos)
$listTables = static function (PDO $pdo, string $driver): array {
  if ($driver === 'pgsql') {
    return $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
  }
  if ($driver === 'mysql') {
    return $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
  }
  return $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
};

$srcTables = $listTables($srcPdo, $srcCfg['driver']);
$dstTables = array_flip($listTables($dstPdo, $dstCfg['driver']));

$priorityOrder = [
  'settings', 'users', 'sessions', 'podcasts', 'podcast_users', 'episodes', 'pages',
  'alerts', 'updates', 'backups', 'subscriptions', 'api_tokens', 'editor_api_tokens',
  'ap_keys', 'ap_followers', 'fediverse_followers', 'fediverse_blocks', 'ap_outbox', 'ap_delivery', 'ap_likes',
  'op3_botip_rules', 'op3_hits', 'op3_downloads', 'op3_stats', 'op3_stats_daily',
  'op3_geo_daily', 'op3_apps_daily', 'op3_playback_daily', 'external_platform_stats',
  'login_attempts', 'import_jobs', 'import_job_events', 'cache',
  'premium_tokens', 'premium_access_logs', 'apple_reporter_logs',
  'youtube_episode_stats', 'youtube_stats_daily'
];

$orderedTables = [];
foreach ($priorityOrder as $t) {
  if (in_array($t, $srcTables, true) && isset($dstTables[$t])) {
    $orderedTables[] = $t;
  }
}
foreach ($srcTables as $t) {
  if (!in_array($t, $orderedTables, true) && isset($dstTables[$t])) {
    $orderedTables[] = $t;
  }
}

if ($dstCfg['driver'] === 'mysql') {
  $dstPdo->exec("SET FOREIGN_KEY_CHECKS = 0");
} elseif ($dstCfg['driver'] === 'sqlite') {
  $dstPdo->exec("PRAGMA foreign_keys = OFF");
}

// Limpiar tablas en orden inverso antes de insertar
foreach (array_reverse($orderedTables) as $tbl) {
  try {
    if ($dstCfg['driver'] === 'pgsql') {
      $dstPdo->exec("TRUNCATE TABLE \"{$tbl}\" RESTART IDENTITY CASCADE");
    } else {
      $dstPdo->exec("DELETE FROM `{$tbl}`");
    }
  } catch (Throwable $e) {
    try { $dstPdo->exec("DELETE FROM {$tbl}"); } catch (Throwable $e2) {}
  }
}

$totalRows = 0;
foreach ($orderedTables as $tbl) {
  $rows = $srcPdo->query("SELECT * FROM {$tbl}")->fetchAll(PDO::FETCH_ASSOC);
  if (empty($rows)) {
    echo "  - {$tbl}: 0 filas\n";
    continue;
  }

  $cols = array_keys($rows[0]);
  $colList = implode(', ', $cols);
  $placeholders = implode(', ', array_fill(0, count($cols), '?'));
  $ins = $dstPdo->prepare("INSERT INTO {$tbl} ({$colList}) VALUES ({$placeholders})");

  $dstPdo->beginTransaction();
  try {
    foreach ($rows as $r) {
      $vals = [];
      foreach ($cols as $c) {
        $vals[] = $r[$c];
      }
      $ins->execute($vals);
    }
    $dstPdo->commit();
  } catch (Throwable $e) {
    if ($dstPdo->inTransaction()) $dstPdo->rollBack();
    fwrite(STDERR, "Error migrando tabla {$tbl}: " . $e->getMessage() . "\n");
    exit(1);
  }

  // Sincronizar secuencia SERIAL en PostgreSQL
  if ($dstCfg['driver'] === 'pgsql' && in_array('id', $cols, true)) {
    try {
      $dstPdo->exec("SELECT setval(pg_get_serial_sequence('{$tbl}', 'id'), COALESCE((SELECT MAX(id) FROM {$tbl}), 1), true)");
    } catch (Throwable $e) {}
  }

  $cnt = count($rows);
  $totalRows += $cnt;
  echo "  ✓ {$tbl}: {$cnt} filas\n";
}

if ($dstCfg['driver'] === 'mysql') {
  $dstPdo->exec("SET FOREIGN_KEY_CHECKS = 1");
} elseif ($dstCfg['driver'] === 'sqlite') {
  $dstPdo->exec("PRAGMA foreign_keys = ON");
}

// 3. Guardar nueva configuración en storage/db.php
$dbFile = $ROOT . '/storage/db.php';
if (is_file($dbFile)) {
  @copy($dbFile, $dbFile . '.bak.' . date('Ymd_His'));
}
$newPhp = "<?php\nreturn " . var_export($dstCfg, true) . ";\n";
file_put_contents($dbFile, $newPhp);
@chmod($dbFile, 0600);

echo "\nMigración completada: {$totalRows} filas copiadas a {$dstCfg['driver']}.\n";
echo "Configuración guardada en storage/db.php\n";
