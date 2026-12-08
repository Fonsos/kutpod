<?php
// ============================================================================
// KutPod · Capa de conexión Multi-BD (SQLite / PostgreSQL / MariaDB-MySQL)
// ============================================================================

if (!function_exists('kp_normalize_db_driver')) {
function kp_normalize_db_driver(string $driver): string {
  $d = strtolower(trim($driver));
  if ($d === 'postgres' || $d === 'postgresql') return 'pgsql';
  if ($d === 'mariadb') return 'mysql';
  return in_array($d, ['sqlite', 'pgsql', 'mysql'], true) ? $d : 'sqlite';
}
}

if (!function_exists('kp_parse_dotenv_file')) {
function kp_parse_dotenv_file(string $envPath): array {
  $vars = [];
  if (!is_file($envPath) || !is_readable($envPath)) return $vars;
  $lines = @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
  if (!is_array($lines)) return $vars;
  foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || str_starts_with($line, '#')) continue;
    $pos = strpos($line, '=');
    if ($pos === false) continue;
    $k = trim(substr($line, 0, $pos));
    $v = trim(substr($line, $pos + 1));
    if (strlen($v) >= 2 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) {
      $v = substr($v, 1, -1);
    }
    $vars[$k] = $v;
  }
  return $vars;
}
}

if (!function_exists('kp_db_config')) {
function kp_db_config(): array {
  static $cached = null;
  if ($cached !== null) return $cached;

  $root = dirname(__DIR__);
  $dbFile = $root . '/storage/db.php';
  if (is_file($dbFile)) {
    $cfg = @include $dbFile;
    if (is_array($cfg) && !empty($cfg['driver'])) {
      $driver = kp_normalize_db_driver((string)$cfg['driver']);
      $defaultPort = $driver === 'pgsql' ? '5432' : ($driver === 'mysql' ? '3306' : '');
      $cached = [
        'driver' => $driver,
        'host'   => (string)($cfg['host'] ?? '127.0.0.1'),
        'port'   => (string)($cfg['port'] ?? $defaultPort),
        'name'   => (string)($cfg['name'] ?? 'kutpod'),
        'user'   => (string)($cfg['user'] ?? 'kutpod'),
        'pass'   => (string)($cfg['pass'] ?? ''),
        'path'   => (string)($cfg['path'] ?? ($root . '/storage/kutpod.db')),
      ];
      return $cached;
    }
  }

  $env = kp_parse_dotenv_file($root . '/.env');
  $get = static function (string $key, string $default = '') use ($env): string {
    $v = getenv($key);
    if ($v !== false && $v !== '') return (string)$v;
    return isset($env[$key]) ? (string)$env[$key] : $default;
  };

  $driver = kp_normalize_db_driver($get('DB_DRIVER', 'sqlite'));
  $defaultPort = $driver === 'pgsql' ? '5432' : ($driver === 'mysql' ? '3306' : '');
  $appDb = $get('APP_DB', 'storage/kutpod.db');
  if (!str_starts_with($appDb, '/')) {
    $appDb = $root . '/' . ltrim($appDb, '/');
  }

  $cached = [
    'driver' => $driver,
    'host'   => $get('DB_HOST', '127.0.0.1'),
    'port'   => $get('DB_PORT', $defaultPort),
    'name'   => $get('DB_NAME', 'kutpod'),
    'user'   => $get('DB_USER', 'kutpod'),
    'pass'   => $get('DB_PASS', ''),
    'path'   => $appDb,
  ];
  return $cached;
}
}

if (!function_exists('kp_db_driver')) {
function kp_db_driver(): string {
  return kp_db_config()['driver'];
}
}

if (!function_exists('kp_sql_split_statements')) {
function kp_sql_split_statements(string $sql): array {
  $stmts = [];
  $buf = '';
  $inSingle = false;
  $inDouble = false;
  $len = strlen($sql);
  for ($i = 0; $i < $len; $i++) {
    $ch = $sql[$i];
    $next = ($i + 1 < $len) ? $sql[$i + 1] : '';
    if (!$inSingle && !$inDouble && $ch === '-' && $next === '-') {
      while ($i < $len && $sql[$i] !== "\n") $i++;
      continue;
    }
    if ($ch === "'" && !$inDouble) {
      if ($inSingle && $next === "'") {
        $buf .= "''";
        $i++;
        continue;
      }
      $inSingle = !$inSingle;
    } elseif ($ch === '"' && !$inSingle) {
      $inDouble = !$inDouble;
    } elseif ($ch === ';' && !$inSingle && !$inDouble) {
      $t = trim($buf);
      if ($t !== '') $stmts[] = $t;
      $buf = '';
      continue;
    }
    $buf .= $ch;
  }
  $t = trim($buf);
  if ($t !== '') $stmts[] = $t;
  return $stmts;
}
}

if (!function_exists('kp_sql_translate')) {
function kp_sql_translate(string $sql, string $driver): string {
  if ($driver === 'sqlite') return $sql;

  $trimmed = trim($sql);
  if ($trimmed === '' || preg_match('/^PRAGMA\b/i', $trimmed)) {
    return '';
  }

  // sqlite_master -> information_schema.tables
  $sql = preg_replace_callback(
    "/SELECT\s+(?:1|name)\s+FROM\s+sqlite_master\s+WHERE\s+type\s*=\s*'table'\s+AND\s+name\s*=\s*('[^']+')/i",
    static function (array $m) use ($driver): string {
      $tbl = $m[1];
      if ($driver === 'pgsql') {
        return "SELECT table_name AS name FROM information_schema.tables WHERE table_schema = 'public' AND table_name = {$tbl}";
      }
      return "SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = {$tbl}";
    },
    $sql
  );

  // CREATE INDEX adjustments
  if (preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $sql)) {
    $sql = preg_replace('/\s+COLLATE\s+NOCASE\b/i', '', $sql);
    if ($driver === 'mysql') {
      // MySQL does not support partial index WHERE predicates
      $sql = preg_replace('/\)\s+WHERE\s+.+$/is', ')', $sql);
    }
    return $sql;
  }

  // CREATE TABLE DDL adjustments
  if (preg_match('/^\s*CREATE\s+TABLE\b/i', $sql)) {
    if ($driver === 'pgsql') {
      $sql = preg_replace('/\bINTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i', 'SERIAL PRIMARY KEY', $sql);
      $sql = preg_replace("/\bDEFAULT\s*\(\s*datetime\(\s*'now'\s*\)\s*\)/i", 'DEFAULT CURRENT_TIMESTAMP', $sql);
      $sql = preg_replace("/\bdatetime\(\s*'now'\s*\)/i", 'CURRENT_TIMESTAMP', $sql);
    } elseif ($driver === 'mysql') {
      $sql = preg_replace('/\bINTEGER\s+PRIMARY\s+KEY\s+AUTOINCREMENT\b/i', 'INT AUTO_INCREMENT PRIMARY KEY', $sql);
      $sql = preg_replace("/\bTEXT\s+(NOT\s+NULL\s+)?DEFAULT\s*\(\s*datetime\(\s*'now'\s*\)\s*\)/i", 'DATETIME $1DEFAULT CURRENT_TIMESTAMP', $sql);
      $sql = preg_replace("/\bTEXT\s+DEFAULT\s*\(\s*datetime\(\s*'now'\s*\)\s*\)/i", 'DATETIME DEFAULT CURRENT_TIMESTAMP', $sql);
      $sql = preg_replace("/\bDEFAULT\s*\(\s*datetime\(\s*'now'\s*\)\s*\)/i", 'DEFAULT CURRENT_TIMESTAMP', $sql);
      $sql = preg_replace('/\bREAL\b/i', 'DOUBLE', $sql);

      // Columns that must be VARCHAR(191) in MySQL/MariaDB (PK, UNIQUE, DEFAULT literal, or indexed)
      $indexedCols = [];
      if (preg_match_all('/(?:PRIMARY\s+KEY|UNIQUE)\s*\(([^)]+)\)/i', $sql, $km)) {
        foreach ($km[1] as $colList) {
          foreach (explode(',', $colList) as $c) {
            $c = trim($c, " \t\n\r`\"");
            if ($c !== '') $indexedCols[strtolower($c)] = true;
          }
        }
      }
      $alwaysVarchar = [
        'k', 'token', 'slug', 'guid', 'email', 'role', 'status', 'kind', 'domain',
        'token_hash', 'actor_url', 'activity_id', 'inbox', 'platform', 'date',
        'country', 'region', 'app', 'app_name', 'device_type', 'download_hash',
        'hour', 'bot_type', 'action_type', 'ip', 'provider', 'ep_type', 'parental',
        'type', 'language', 'method', 'source', 'from_version', 'to_version'
      ];
      foreach ($alwaysVarchar as $vc) {
        $indexedCols[$vc] = true;
      }

      // Column-by-column TEXT -> VARCHAR(191) when column has PK, UNIQUE, DEFAULT '...', or is indexed (works for single-line and multi-line DDL)
      $sql = preg_replace_callback(
        '/([\(,]\s*)([a-zA-Z_][a-zA-Z0-9_]*)\s+TEXT\b([^,\)]*)/i',
        static function (array $cm) use ($indexedCols): string {
          $prefix = $cm[1];
          $col    = strtolower($cm[2]);
          $rest   = $cm[3];
          if (isset($indexedCols[$col]) || preg_match('/\b(?:PRIMARY\s+KEY|UNIQUE|DEFAULT)\b/i', $rest)) {
            return $prefix . $cm[2] . ' VARCHAR(191)' . $rest;
          }
          return $cm[0];
        },
        $sql
      );
      // Append InnoDB utf8mb4 if not already present
      if (!preg_match('/ENGINE\s*=/i', $sql)) {
        $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
      }
    }
    return $sql;
  }

  // INSERT OR IGNORE
  if (preg_match('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', $sql)) {
    if ($driver === 'pgsql') {
      $sql = preg_replace('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', 'INSERT INTO', $sql);
      if (!preg_match('/\bON\s+CONFLICT\b/i', $sql)) {
        $sql = rtrim($sql, " \t\n\r;") . ' ON CONFLICT DO NOTHING';
      }
    } elseif ($driver === 'mysql') {
      $sql = preg_replace('/^\s*INSERT\s+OR\s+IGNORE\s+INTO\b/i', 'INSERT IGNORE INTO', $sql);
    }
  }

  // ON CONFLICT (...) DO NOTHING -> MySQL INSERT IGNORE
  if ($driver === 'mysql' && preg_match('/\bON\s+CONFLICT\s*\([^)]*\)\s+DO\s+NOTHING\b/i', $sql)) {
    $sql = preg_replace('/^\s*INSERT\s+INTO\b/i', 'INSERT IGNORE INTO', $sql);
    $sql = preg_replace('/\s*\bON\s+CONFLICT\s*\([^)]*\)\s+DO\s+NOTHING\b/i', '', $sql);
  }

  // ON CONFLICT (...) DO UPDATE SET ... -> MySQL ON DUPLICATE KEY UPDATE ...
  if ($driver === 'mysql' && preg_match('/\bON\s+CONFLICT\s*\([^)]*\)\s+DO\s+UPDATE\s+SET\s+/i', $sql)) {
    $sql = preg_replace('/\bON\s+CONFLICT\s*\([^)]*\)\s+DO\s+UPDATE\s+SET\s+/i', 'ON DUPLICATE KEY UPDATE ', $sql);
    $sql = preg_replace('/\bexcluded\.([a-zA-Z_][a-zA-Z0-9_]*)\b/i', 'VALUES($1)', $sql);
  }

  // datetime('now', '+/-N unit')
  $sql = preg_replace_callback(
    "/datetime\(\s*'now'\s*,\s*'([+-]?\d+)\s*(seconds?|minutes?|hours?|days?|months?|years?)'\s*\)/i",
    static function (array $m) use ($driver): string {
      $n = (int)$m[1];
      $unit = strtolower(rtrim($m[2], 's'));
      if ($driver === 'pgsql') {
        return "(NOW() + INTERVAL '{$n} {$unit}')";
      }
      return "DATE_ADD(UTC_TIMESTAMP(), INTERVAL {$n} " . strtoupper($unit) . ")";
    },
    $sql
  );

  // datetime('now')
  if ($driver === 'pgsql') {
    $sql = preg_replace("/\bdatetime\(\s*'now'\s*\)/i", 'CURRENT_TIMESTAMP', $sql);
  } elseif ($driver === 'mysql') {
    $sql = preg_replace("/\bdatetime\(\s*'now'\s*\)/i", 'UTC_TIMESTAMP()', $sql);
  }

  // date('now', '-7 day')
  $sql = preg_replace_callback(
    "/\bdate\(\s*'now'\s*,\s*'([+-]?\d+)\s*(days?|months?|years?)'\s*\)/i",
    static function (array $m) use ($driver): string {
      $n = (int)$m[1];
      $unit = strtolower(rtrim($m[2], 's'));
      if ($driver === 'pgsql') {
        return "TO_CHAR(CURRENT_DATE + INTERVAL '{$n} {$unit}', 'YYYY-MM-DD')";
      }
      return "DATE_FORMAT(DATE_ADD(UTC_DATE(), INTERVAL {$n} " . strtoupper($unit) . "), '%Y-%m-%d')";
    },
    $sql
  );

  // strftime('%s', expr)
  $sql = preg_replace_callback(
    "/\bstrftime\(\s*'%s'\s*,\s*([^)]+)\)/i",
    static function (array $m) use ($driver): string {
      $expr = trim($m[1]);
      if ($driver === 'pgsql') {
        return "EXTRACT(EPOCH FROM ({$expr})::timestamp)::bigint";
      }
      return "UNIX_TIMESTAMP({$expr})";
    },
    $sql
  );

  return $sql;
}
}

if (!class_exists('KpPdo')) {
class KpPdo extends PDO {
  public string $kpDriver;

  public function __construct(string $dsn, ?string $user = null, ?string $pass = null, array $options = [], string $driver = 'sqlite') {
    parent::__construct($dsn, $user, $pass, $options);
    $this->kpDriver = $driver;
  }

  public function prepare(string $query, array $options = []): PDOStatement|false {
    $translated = kp_sql_translate($query, $this->kpDriver);
    return parent::prepare($translated, $options);
  }

  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
    $translated = kp_sql_translate($query, $this->kpDriver);
    if ($fetchMode === null) {
      return parent::query($translated);
    }
    return parent::query($translated, $fetchMode, ...$fetchModeArgs);
  }

  public function exec(string $statement): int|false {
    if ($this->kpDriver === 'sqlite') {
      return parent::exec($statement);
    }
    $stmts = kp_sql_split_statements($statement);
    $affected = 0;
    foreach ($stmts as $single) {
      $translated = kp_sql_translate($single, $this->kpDriver);
      if ($translated === '') continue;
      try {
        $res = parent::exec($translated);
        if ($res !== false) $affected += $res;
      } catch (PDOException $e) {
        // MySQL 8 does not support CREATE INDEX IF NOT EXISTS
        if ($this->kpDriver === 'mysql' && preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\s+IF\s+NOT\s+EXISTS\b/i', $translated)) {
          $noIf = preg_replace('/\bIF\s+NOT\s+EXISTS\s+/i', '', $translated, 1);
          try {
            $res = parent::exec($noIf);
            if ($res !== false) $affected += $res;
            continue;
          } catch (PDOException $e2) {
            if (str_contains($e2->getMessage(), 'Duplicate key name') || str_contains($e2->getMessage(), 'already exists')) {
              continue;
            }
            throw $e2;
          }
        }
        throw $e;
      }
    }
    return $affected;
  }

  public function lastInsertId(?string $name = null): string|false {
    if ($this->kpDriver === 'pgsql' && $name === null) {
      try {
        $val = parent::query('SELECT LASTVAL()')->fetchColumn();
        return $val !== false ? (string)$val : '0';
      } catch (Throwable $e) {
        return '0';
      }
    }
    return parent::lastInsertId($name);
  }
}
}

if (!function_exists('kp_connect_pdo')) {
function kp_connect_pdo(array $cfg): KpPdo {
  $driver = kp_normalize_db_driver((string)($cfg['driver'] ?? 'sqlite'));
  $opts = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_TIMEOUT => 5,
  ];

  if ($driver === 'pgsql') {
    $host = $cfg['host'] ?? '127.0.0.1';
    $port = $cfg['port'] ?: '5432';
    $name = $cfg['name'] ?? 'kutpod';
    $user = $cfg['user'] ?? 'kutpod';
    $pass = $cfg['pass'] ?? '';
    $dsn  = "pgsql:host={$host};port={$port};dbname={$name}";
    $pdo  = new KpPdo($dsn, $user, $pass, $opts, 'pgsql');
    $pdo->exec("SET TIME ZONE 'UTC'");
    return $pdo;
  }

  if ($driver === 'mysql') {
    $host = $cfg['host'] ?? '127.0.0.1';
    $port = $cfg['port'] ?: '3306';
    $name = $cfg['name'] ?? 'kutpod';
    $user = $cfg['user'] ?? 'kutpod';
    $pass = $cfg['pass'] ?? '';
    $dsn  = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    $pdo  = new KpPdo($dsn, $user, $pass, $opts, 'mysql');
    $pdo->exec("SET NAMES utf8mb4");
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
  }

  $path = (string)($cfg['path'] ?? (__DIR__ . '/../storage/kutpod.db'));
  $dir = dirname($path);
  if (!is_dir($dir)) @mkdir($dir, 0755, true);
  $pdo = new KpPdo('sqlite:' . $path, null, null, $opts, 'sqlite');
  $pdo->exec('PRAGMA foreign_keys = ON');
  $pdo->exec('PRAGMA journal_mode = WAL');
  $pdo->exec('PRAGMA synchronous = NORMAL');
  $pdo->exec('PRAGMA cache_size = -32000');
  $pdo->exec('PRAGMA temp_store = MEMORY');
  $pdo->exec('PRAGMA mmap_size = 268435456');
  $pdo->exec('PRAGMA busy_timeout = 5000');
  return $pdo;
}
}

if (!function_exists('kp_table_has_column')) {
function kp_table_has_column(PDO $pdo, string $table, string $column): bool {
  $driver = ($pdo instanceof KpPdo) ? $pdo->kpDriver : 'sqlite';
  if ($driver === 'pgsql') {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = ? AND column_name = ?");
    $st->execute([$table, $column]);
    return (bool)$st->fetchColumn();
  }
  if ($driver === 'mysql') {
    $st = $pdo->prepare("SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
    $st->execute([$table, $column]);
    return (bool)$st->fetchColumn();
  }
  $cols = $pdo->query("PRAGMA table_info(" . $table . ")")->fetchAll();
  foreach ($cols as $c) {
    if (($c['name'] ?? '') === $column) return true;
  }
  return false;
}
}

if (!function_exists('kp_db')) {
function kp_db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;

  $pdo = kp_connect_pdo(kp_db_config());

  // Schema base si falta. Sin seed: la BD queda limpia.
  $has = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'")->fetch();
  if (!$has) {
    $sqlPath = __DIR__ . '/../storage/schema.sql';
    if (file_exists($sqlPath)) $pdo->exec(file_get_contents($sqlPath));
  }

  // Verificar versión de esquema para evitar ejecuciones repetidas
  $current_version = 0;
  try {
    $stmt = $pdo->query("SELECT v FROM settings WHERE k = 'db_schema_version' LIMIT 1");
    if ($stmt) {
      $row = $stmt->fetch();
      if ($row && isset($row['v'])) {
        $current_version = (int)trim((string)$row['v'], "'\"");
      }
    }
  } catch (Throwable $e) {
    // La tabla settings o la clave no existen todavía
  }

  if ($current_version < 3) {
    if ($current_version < 2) {
      if ($current_version < 1) {
        try {
          $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT, updated_at TEXT DEFAULT (datetime('now')))");
        } catch (Throwable $e) {}

        // Auto-migraciones simples
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN apple_url TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN spotify_url TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN broadcast_links TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN flarum_tag_slug TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN flarum_enabled INTEGER NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN fixed_notes TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN guid TEXT"); } catch (Throwable $e) {}

        // Migraciones para Personas y Avatares
        try { $pdo->exec("ALTER TABLE users ADD COLUMN url TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE users ADD COLUMN bio TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE users ADD COLUMN is_guest INTEGER NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE users ADD COLUMN reset_token TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE users ADD COLUMN reset_expires INTEGER"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE users ADD COLUMN recovery_codes TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE episodes ADD COLUMN persons_json TEXT"); } catch (Throwable $e) {}

        // Migración Fediverso: unificar nombres
        try { $pdo->exec("ALTER TABLE fediverse_followers RENAME TO ap_followers"); } catch (Throwable $e) {}

        // Tabla de Alertas (Dashboard) ampliada para Fediverso
        try {
          $pdo->exec("CREATE TABLE IF NOT EXISTS alerts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL,
            title TEXT NOT NULL,
            body TEXT,
            link TEXT,
            actor_url TEXT,
            action_type TEXT,
            actor_avatar TEXT,
            actor_name TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            read_at TEXT
          )");
        } catch (Throwable $e) {}

        try { $pdo->exec("ALTER TABLE alerts ADD COLUMN actor_url TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE alerts ADD COLUMN action_type TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE alerts ADD COLUMN actor_avatar TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE alerts ADD COLUMN actor_name TEXT"); } catch (Throwable $e) {}

        // Tabla de Likes de ActivityPub (Fediverso)
        try {
          $pdo->exec("CREATE TABLE IF NOT EXISTS ap_likes (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            podcast_id  INTEGER NOT NULL REFERENCES podcasts(id) ON DELETE CASCADE,
            episode_id  INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
            actor_url   TEXT NOT NULL,
            actor_name  TEXT,
            actor_handle TEXT,
            actor_avatar TEXT,
            created_at  TEXT NOT NULL DEFAULT (datetime('now')),
            UNIQUE(episode_id, actor_url)
          )");
        } catch (Throwable $e) {}

        // Migraciones para api_tokens (Kut Editor)
        try {
          if (kp_table_has_column($pdo, 'api_tokens', 'name')) {
            $pdo->exec("CREATE TABLE api_tokens_new (
              id            INTEGER PRIMARY KEY AUTOINCREMENT,
              user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
              label         TEXT NOT NULL,
              token_hash    TEXT NOT NULL UNIQUE,
              prefix        TEXT,
              last_used_at  INTEGER,
              created_at    INTEGER NOT NULL
            )");
            try {
              $pdo->exec("INSERT INTO api_tokens_new (id, user_id, label, token_hash, created_at)
                          SELECT id, user_id, name, token_hash, strftime('%s', created_at) FROM api_tokens");
            } catch (Throwable $e) {}
            $pdo->exec("DROP TABLE api_tokens");
            $pdo->exec("ALTER TABLE api_tokens_new RENAME TO api_tokens");
          }
        } catch (Throwable $e) {}

        try { $pdo->exec("ALTER TABLE api_tokens ADD COLUMN label TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE api_tokens ADD COLUMN prefix TEXT"); } catch (Throwable $e) {}
        try { $pdo->exec("ALTER TABLE api_tokens ADD COLUMN last_used_at INTEGER"); } catch (Throwable $e) {}

        // Tabla de historial de actualizaciones
        try {
          $pdo->exec("CREATE TABLE IF NOT EXISTS updates (
            id             INTEGER PRIMARY KEY AUTOINCREMENT,
            from_version   TEXT NOT NULL,
            to_version     TEXT NOT NULL,
            status         TEXT NOT NULL DEFAULT 'applied',
            backup_path    TEXT,
            applied_at     TEXT NOT NULL DEFAULT (datetime('now')),
            rolled_back_at TEXT
          )");
        } catch (Throwable $e) {}

        try {
          $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '1') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
        } catch (Throwable $e) {}
      }

      try { $pdo->exec("ALTER TABLE episodes ADD COLUMN flarum_discussion_id TEXT"); } catch (Throwable $e) {}
      try {
        $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '2') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
      } catch (Throwable $e) {}
    }

    try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN meta_json TEXT"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE episodes ADD COLUMN meta_json TEXT"); } catch (Throwable $e) {}

    try {
      $active = ['fediverse'];
      $has_flarum = $pdo->query("SELECT v FROM settings WHERE k = 'flarum_url' LIMIT 1")->fetch();
      if ($has_flarum && !empty($has_flarum['v'])) {
        $active[] = 'flarum';
      }
      $pdo->prepare("INSERT INTO settings (k,v) VALUES ('active_plugins', ?) ON CONFLICT(k) DO NOTHING")
          ->execute([json_encode($active)]);
    } catch (Throwable $e) {}

    try {
      $podcasts = $pdo->query("SELECT id, flarum_enabled, flarum_tag_slug, meta_json FROM podcasts")->fetchAll();
      foreach ($podcasts as $pod) {
        if (!empty($pod['flarum_enabled']) || !empty($pod['flarum_tag_slug'])) {
          $meta = !empty($pod['meta_json']) ? json_decode($pod['meta_json'], true) : [];
          $meta['flarum_enabled'] = (int)($pod['flarum_enabled'] ?? 0);
          $meta['flarum_tag_slug'] = $pod['flarum_tag_slug'] ?? '';
          $pdo->prepare("UPDATE podcasts SET meta_json = ? WHERE id = ?")
              ->execute([json_encode($meta, JSON_UNESCAPED_UNICODE), $pod['id']]);
        }
      }
    } catch (Throwable $e) {}

    try {
      $episodes = $pdo->query("SELECT id, flarum_discussion_id, meta_json FROM episodes")->fetchAll();
      foreach ($episodes as $ep) {
        if (!empty($ep['flarum_discussion_id'])) {
          $meta = !empty($ep['meta_json']) ? json_decode($ep['meta_json'], true) : [];
          $meta['flarum_discussion_id'] = $ep['flarum_discussion_id'];
          $pdo->prepare("UPDATE episodes SET meta_json = ? WHERE id = ?")
              ->execute([json_encode($meta, JSON_UNESCAPED_UNICODE), $ep['id']]);
        }
      }
    } catch (Throwable $e) {}

    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '3') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 4) {
    try { $pdo->exec("ALTER TABLE users ADD COLUMN totp_secret TEXT"); } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '4') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 5) {
    try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN feed_redirect_slug TEXT"); } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '5') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 6) {
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_stats_daily_ep ON op3_stats_daily(episode_id, downloads)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_stats_daily_pod ON op3_stats_daily(podcast_id, date)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_geo_daily_ep ON op3_geo_daily(episode_id, date)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_apps_daily_ep ON op3_apps_daily(episode_id, date)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_episodes_status_pub ON episodes(status, published_at DESC)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_episodes_slug ON episodes(slug)"); } catch (Throwable $e) {}
    try { $pdo->exec("CREATE INDEX IF NOT EXISTS idx_alerts_unread ON alerts(read_at)"); } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '6') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 7) {
    try {
      $pdo->exec("UPDATE episodes SET published_at = COALESCE(publish_at, created_at, datetime('now')) WHERE status = 'published' AND (published_at IS NULL OR published_at = '')");
    } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '7') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 8) {
    try {
      $pdo->exec("CREATE TABLE IF NOT EXISTS ap_likes (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        podcast_id  INTEGER NOT NULL REFERENCES podcasts(id) ON DELETE CASCADE,
        episode_id  INTEGER NOT NULL REFERENCES episodes(id) ON DELETE CASCADE,
        actor_url   TEXT NOT NULL,
        actor_name  TEXT,
        actor_handle TEXT,
        actor_avatar TEXT,
        created_at  TEXT NOT NULL DEFAULT (datetime('now')),
        UNIQUE(episode_id, actor_url)
      )");
    } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '8') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 9) {
    try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN license TEXT"); } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '9') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 10) {
    try { $pdo->exec("ALTER TABLE podcasts ADD COLUMN update_frequency TEXT"); } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '10') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 11) {
    try {
      $pdo->exec("UPDATE alerts SET kind = 'milestones' WHERE kind = 'op3' AND (title LIKE '%alcanzadas%' OR title LIKE '%meta%')");
      $pdo->exec("UPDATE alerts SET kind = 'downloads' WHERE kind = 'op3'");
      $pdo->exec("CREATE INDEX IF NOT EXISTS idx_alerts_kind_read ON alerts(kind, read_at)");
    } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '11') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 12) {
    try {
      $pdo->exec("DELETE FROM ap_likes WHERE episode_id NOT IN (SELECT id FROM episodes)");
      $pdo->exec("DELETE FROM ap_likes WHERE id IN (SELECT l.id FROM ap_likes l JOIN episodes e ON e.id = l.episode_id WHERE l.podcast_id != e.podcast_id)");
      if (file_exists(__DIR__ . '/../activitypub.php')) {
        require_once __DIR__ . '/../activitypub.php';
        if (function_exists('kp_ap_cleanup_likes')) {
          kp_ap_cleanup_likes();
        }
      }
    } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '12') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 13) {
    try {
      if (file_exists(__DIR__ . '/../activitypub.php')) {
        require_once __DIR__ . '/../activitypub.php';
        if (function_exists('kp_ap_sync_likes_from_alerts')) {
          kp_ap_sync_likes_from_alerts();
        }
      }
    } catch (Throwable $e) {}
    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '13') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  if ($current_version < 14) {
    try {
      $hasTbl = function (string $t) use ($pdo): bool {
        return (bool)$pdo->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name=" . $pdo->quote($t))->fetchColumn();
      };
      $idx = [
        ['episodes',       "CREATE INDEX IF NOT EXISTS idx_episodes_slug_nc ON episodes(slug COLLATE NOCASE)"],
        ['podcasts',       "CREATE INDEX IF NOT EXISTS idx_podcasts_slug_nc ON podcasts(slug COLLATE NOCASE)"],
        ['episodes',       "CREATE INDEX IF NOT EXISTS idx_episodes_scheduled ON episodes(status, publish_at) WHERE status = 'scheduled'"],
        ['op3_downloads',  "CREATE INDEX IF NOT EXISTS idx_dl_date_bot ON op3_downloads(date, bot_type)"],
        ['op3_hits',       "CREATE INDEX IF NOT EXISTS idx_hits_pending ON op3_hits(id) WHERE processed = 0"],
        ['ap_delivery',    "CREATE INDEX IF NOT EXISTS idx_apd_status_next ON ap_delivery(status, next_try)"],
        ['ap_delivery',    "CREATE INDEX IF NOT EXISTS idx_apd_inbox_status ON ap_delivery(inbox, status)"],
        ['ap_outbox',      "CREATE INDEX IF NOT EXISTS idx_apo_podcast_id ON ap_outbox(podcast_id, id)"],
      ];
      foreach ($idx as [$tbl, $sql]) {
        if ($hasTbl($tbl)) { try { $pdo->exec($sql); } catch (Throwable $e) {} }
      }
      $pdo->exec("INSERT OR IGNORE INTO settings (k,v) VALUES ('enable_cache', '1')");
    } catch (Throwable $e) {}

    try {
      $pdo->exec("INSERT INTO settings (k,v) VALUES ('db_schema_version', '14') ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
    } catch (Throwable $e) {}
  }

  return $pdo;
}
}

if (!function_exists('kp_q')) {
function kp_q(string $sql, array $params = []): array {
  $st = kp_db()->prepare($sql); $st->execute($params);
  return $st->fetchAll();
}
function kp_one(string $sql, array $params = []): ?array {
  $st = kp_db()->prepare($sql); $st->execute($params);
  $r = $st->fetch(); return $r ?: null;
}
function kp_exec(string $sql, array $params = []): int {
  $st = kp_db()->prepare($sql); $st->execute($params);
  return (int) kp_db()->lastInsertId();
}
}
