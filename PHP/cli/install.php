<?php
// ============================================================================
// KutPod · instalador
// ============================================================================
// Uso:
//   CLI:  php php/cli/install.php
//   WEB:  abrir https://www.tupodcast.com/cli/install.php  (se autodesactiva tras instalar)
//
// Crea: BD SQLite, esquema, tablas OP3, usuario owner inicial, .env con
// APP_KEY y marcador install.lock para evitar reejecución.
// ============================================================================

$ROOT = dirname(__DIR__);
$DB   = $ROOT . '/storage/kutpod.db';
$LOCK = $ROOT . '/storage/install.lock';
$ENV  = $ROOT . '/.env';
$cli  = php_sapi_name() === 'cli';

$lang = (isset($_GET['lang']) && in_array($_GET['lang'], ['en', 'es']))
  ? $_GET['lang']
  : ((isset($_POST['lang']) && in_array($_POST['lang'], ['en', 'es']))
    ? $_POST['lang']
    : (str_contains($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '', 'en') ? 'en' : 'es'));

$t = [
  'es' => [
    'title' => 'Instalar KutPod',
    'already_installed' => 'KutPod ya está instalado.',
    'delete_lock' => 'Borra <code>storage/install.lock</code> para reinstalar.',
    'config_instance' => 'Configura tu instancia. Esto se ejecuta una sola vez.',
    'instance_name' => 'Nombre de la instancia',
    'domain' => 'Dominio',
    'your_name' => 'Tu nombre',
    'admin_email' => 'Email de admin',
    'password' => 'Contraseña',
    'min_8' => 'mín. 8 caracteres',
    'install_btn' => 'Instalar',
    'installing' => 'Instalando KutPod…',
    'installed_title' => '✓ KutPod instalado',
    'login_with' => 'Inicia sesión con',
    'password_as_set' => 'contraseña la que pusiste arriba.',
    'go_to_studio' => 'Ir al Studio →',
    'view_public_site' => 'Ver sitio público',
    'next_steps' => 'Próximos pasos',
    'step_cron' => 'Configura el cron:',
    'step_op3' => 'Entra a <strong>Preferencias → OP3</strong> y haz click en <em>Sincronizar reglas</em> para descargar la lista completa de bot-IPs.',
    'step_geolite' => '(Opcional) Descarga GeoLite2-City.mmdb a <code>storage/geoip/</code> si no estás detrás de Cloudflare.',
    'step_protect' => 'Borra o protege <code>cli/install.php</code> para mayor seguridad.',
    'invalid_data' => 'Datos inválidos. Email válido y contraseña ≥ 8 caracteres.',
  ],
  'en' => [
    'title' => 'Install KutPod',
    'already_installed' => 'KutPod is already installed.',
    'delete_lock' => 'Delete <code>storage/install.lock</code> to reinstall.',
    'config_instance' => 'Configure your instance. This only runs once.',
    'instance_name' => 'Instance name',
    'domain' => 'Domain',
    'your_name' => 'Your name',
    'admin_email' => 'Admin email',
    'password' => 'Password',
    'min_8' => 'min. 8 characters',
    'install_btn' => 'Install',
    'installing' => 'Installing KutPod…',
    'installed_title' => '✓ KutPod installed',
    'login_with' => 'Log in with',
    'password_as_set' => 'password configured above.',
    'go_to_studio' => 'Go to Studio →',
    'view_public_site' => 'View public site',
    'next_steps' => 'Next steps',
    'step_cron' => 'Set up cron job:',
    'step_op3' => 'Go to <strong>Preferences → OP3</strong> and click <em>Synchronize rules</em> to download the full bot-IP list.',
    'step_geolite' => '(Optional) Download GeoLite2-City.mmdb to <code>storage/geoip/</code> if not behind Cloudflare.',
    'step_protect' => 'Delete or protect <code>cli/install.php</code> for added security.',
    'invalid_data' => 'Invalid data. Valid email and password ≥ 8 characters required.',
  ]
][$lang];

function out(string $msg, string $tag = 'info'): void {
  global $cli;
  if ($cli) { echo "[" . str_pad($tag, 5) . "] $msg\n"; return; }
  $color = ['info'=>'#666','ok'=>'#0a7','err'=>'#c33','warn'=>'#c80'][$tag] ?? '#333';
  echo "<div style='font-family:ui-monospace,monospace;font-size:13px;padding:4px 12px;color:$color'>[$tag] " . htmlspecialchars($msg) . "</div>";
}

function ask(string $q, string $default = ''): string {
  global $cli;
  if (!$cli) return $_POST[$q] ?? $default;
  echo "  $q" . ($default ? " [$default]" : '') . ": ";
  $a = trim(fgets(STDIN));
  return $a !== '' ? $a : $default;
}

// ---------------------------------------------------------------------------
// Si NO es CLI y no hay POST, muestra formulario web
// ---------------------------------------------------------------------------
if (!$cli && $_SERVER['REQUEST_METHOD'] !== 'POST') {
  if (file_exists($LOCK) || file_exists($DB)) {
    http_response_code(403);
    exit('<h1>' . $t['already_installed'] . '</h1><p>' . $t['delete_lock'] . '</p>');
  }
  ?>
  <!doctype html><html lang="<?= htmlspecialchars($lang) ?>"><head><meta charset="utf-8"><title><?= htmlspecialchars($t['title']) ?></title>
  <style>body{font-family:system-ui;max-width:520px;margin:60px auto;padding:0 24px;color:#222}
  h1{font-size:28px;letter-spacing:-0.02em}label{display:block;margin:14px 0 4px;font-size:13px;font-weight:600}
  input{width:100%;padding:10px 12px;border:1px solid #ddd;border-radius:8px;font-size:14px;box-sizing:border-box}
  button{margin-top:20px;padding:12px 20px;background:#5b8def;color:white;border:0;border-radius:8px;font-weight:600;cursor:pointer;font-size:14px}
  small{color:#888}</style></head><body>
  <div style="display:flex;justify-content:space-between;align-items:center">
    <h1 style="margin:0"><?= htmlspecialchars($t['title']) ?></h1>
    <div style="font-size:12px">
      <a href="?lang=es" style="<?= $lang === 'es' ? 'font-weight:700;color:#5b8def;background:#eef4ff;' : 'color:#888;' ?>text-decoration:none;padding:4px 8px;border-radius:4px;border:1px solid <?= $lang === 'es' ? '#5b8def' : '#ddd' ?>">ES</a>
      <a href="?lang=en" style="<?= $lang === 'en' ? 'font-weight:700;color:#5b8def;background:#eef4ff;' : 'color:#888;' ?>text-decoration:none;padding:4px 8px;border-radius:4px;border:1px solid <?= $lang === 'en' ? '#5b8def' : '#ddd' ?>;margin-left:4px">EN</a>
    </div>
  </div>
  <p><?= htmlspecialchars($t['config_instance']) ?></p>
  <form method="POST">
    <input type="hidden" name="lang" value="<?= htmlspecialchars($lang) ?>">
    <label><?= htmlspecialchars($t['instance_name']) ?></label><input name="instance" value="KutPod" required>
    <label><?= htmlspecialchars($t['domain']) ?></label><input name="domain" value="<?= htmlspecialchars($_SERVER['HTTP_HOST'] ?? 'www.tupodcast.com') ?>" required>
    <label><?= htmlspecialchars($t['your_name']) ?></label><input name="name" required>
    <label><?= htmlspecialchars($t['admin_email']) ?></label><input name="email" type="email" required>
    <label><?= htmlspecialchars($t['password']) ?> <small>(<?= htmlspecialchars($t['min_8']) ?>)</small></label><input name="password" type="password" minlength="8" required>
    <label>Base de datos / Database</label>
    <select name="db_driver" id="kp-db-driver" style="width:100%;padding:9px 11px;border:1px solid #d5d5d7;border-radius:8px;font-size:14px;background:white" onchange="document.getElementById('kp-db-net').style.display=(this.value==='sqlite'?'none':'block')">
      <option value="sqlite" selected>SQLite (local)</option>
      <option value="pgsql">PostgreSQL</option>
      <option value="mysql">MariaDB / MySQL</option>
    </select>
    <div id="kp-db-net" style="display:none;margin-top:8px;padding:10px 12px;border:1px solid #e5e5ea;border-radius:8px;background:#fafafa">
      <label style="margin-top:4px">DB Host</label><input name="db_host" value="127.0.0.1">
      <label>DB Port</label><input name="db_port" value="5432">
      <label>DB Name</label><input name="db_name" value="kutpod">
      <label>DB User</label><input name="db_user" value="kutpod">
      <label>DB Password</label><input name="db_pass" type="password">
    </div>
    <!-- Sin podcast demo: el instalador deja la BD lista para datos reales. -->
    <button type="submit"><?= htmlspecialchars($t['install_btn']) ?></button>
  </form></body></html>
  <?php
  exit;
}

// ---------------------------------------------------------------------------
// Ejecución
// ---------------------------------------------------------------------------
if (!$cli) echo "<!doctype html><body style='background:#fafafa;padding:40px;font-family:system-ui'><h1>" . htmlspecialchars($t['installing']) . "</h1>";

if (file_exists($LOCK)) { out('Ya instalado. Borra storage/install.lock para reinstalar.', 'err'); exit(1); }

require_once $ROOT . '/includes/db.php';

// Parse CLI flags if provided
$cliArgs = [];
if ($cli) {
  foreach (array_slice($argv ?? [], 1) as $arg) {
    if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
      [$ak, $av] = explode('=', substr($arg, 2), 2);
      $cliArgs[$ak] = $av;
    }
  }
}

$dbDriver = $cli
  ? kp_normalize_db_driver((string)($cliArgs['db-driver'] ?? 'sqlite'))
  : kp_normalize_db_driver((string)($_POST['db_driver'] ?? 'sqlite'));

$extMap = ['sqlite' => 'pdo_sqlite', 'pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql'];
$reqExt = $extMap[$dbDriver] ?? 'pdo_sqlite';
if (!extension_loaded($reqExt)) { out("Falta extensión PHP {$reqExt} para {$dbDriver}", 'err'); exit(1); }
out('PHP ' . PHP_VERSION . " · {$reqExt} OK", 'ok');

foreach (['storage', 'storage/uploads', 'storage/pages', 'storage/geoip', 'storage/backups', 'media', 'media/audio', 'media/covers'] as $d) {
  $p = $ROOT . '/' . $d;
  if (!is_dir($p)) { @mkdir($p, 0775, true); out("creado $d/", 'ok'); }
  if (!is_writable($p)) { out("$d/ no es escribible (chmod 775)", 'warn'); }
}

// Datos
$instance = $cli ? ($cliArgs['instance'] ?? ask('Nombre de la instancia', 'KutPod')) : ($_POST['instance'] ?? 'KutPod');
$domain   = $cli ? ($cliArgs['domain']   ?? ask('Dominio', 'www.tupodcast.com'))      : ($_POST['domain']   ?? 'www.tupodcast.com');
$name     = $cli ? ($cliArgs['name']     ?? ask('Tu nombre'))                         : ($_POST['name']     ?? '');
$email    = $cli ? ($cliArgs['email']    ?? ask('Email de admin'))                    : ($_POST['email']    ?? '');
$password = $cli ? ($cliArgs['password'] ?? ask('Contraseña (mín. 8)'))               : ($_POST['password'] ?? '');
if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
  out($t['invalid_data'], 'err'); exit(1);
}

$dbCfg = [
  'driver' => $dbDriver,
  'host'   => $cli ? ($cliArgs['db-host'] ?? '127.0.0.1') : ($_POST['db_host'] ?? '127.0.0.1'),
  'port'   => $cli ? ($cliArgs['db-port'] ?? ($dbDriver === 'mysql' ? '3306' : '5432')) : ($_POST['db_port'] ?? ($dbDriver === 'mysql' ? '3306' : '5432')),
  'name'   => $cli ? ($cliArgs['db-name'] ?? 'kutpod') : ($_POST['db_name'] ?? 'kutpod'),
  'user'   => $cli ? ($cliArgs['db-user'] ?? 'kutpod') : ($_POST['db_user'] ?? 'kutpod'),
  'pass'   => $cli ? ($cliArgs['db-pass'] ?? '') : ($_POST['db_pass'] ?? ''),
  'path'   => $cli ? ($cliArgs['db-path'] ?? $DB) : $DB,
];

// Guardar storage/db.php antes de llamar a kp_db()
$dbPhp = "<?php\nreturn " . var_export($dbCfg, true) . ";\n";
file_put_contents($ROOT . '/storage/db.php', $dbPhp);
@chmod($ROOT . '/storage/db.php', 0600);

// BD + esquema base + migraciones
try {
  $pdo = kp_db();
  out("BD conectada y esquema aplicado ({$dbDriver})", 'ok');
} catch (Throwable $e) {
  @unlink($ROOT . '/storage/db.php');
  out("No se pudo conectar a {$dbDriver}: " . $e->getMessage(), 'err');
  exit(1);
}

// Schema OP3 (idempotente, lo hace el tracker)
try {
  require_once $ROOT . '/includes/op3-tracker.php';
  kp_op3_ensure_schema();
  out('Tablas OP3 listas (hits, downloads, stats_daily, geo, apps, botip_rules)', 'ok');

  // Usuario owner (idempotente por si hubo un intento parcial previo)
  $hash = password_hash($password, PASSWORD_BCRYPT);
  $stCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
  $stCheck->execute([$email]);
  $existingUid = $stCheck->fetchColumn();
  if ($existingUid) {
    $pdo->prepare("UPDATE users SET name = ?, password_hash = ?, role = 'owner' WHERE id = ?")
        ->execute([$name, $hash, $existingUid]);
    $uid = (int)$existingUid;
  } else {
    $pdo->prepare("INSERT INTO users (email,name,password_hash,role) VALUES (?,?,?,'owner')")
        ->execute([$email, $name, $hash]);
    $uid = (int)$pdo->lastInsertId();
  }
  out("Usuario owner #$uid creado · $email", 'ok');

  // .env con APP_KEY + dominio + instancia
  $appKey = bin2hex(random_bytes(32));
  $env = "APP_NAME=\"$instance\"\nAPP_DOMAIN=$domain\nAPP_KEY=$appKey\nAPP_DB=storage/kutpod.db\nAPP_ENV=production\n";
  if (@file_put_contents($ENV, $env) === false) {
    throw new RuntimeException("No se pudo escribir $ENV (revisa permisos de escritura)");
  }
  @chmod($ENV, 0600);
  out('.env escrito · APP_KEY generada (32 bytes)', 'ok');

  // settings · nombre/dominio en BD para que Preferencias los lea
  $pdo->exec("CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT, updated_at TEXT DEFAULT (datetime('now')))");
  $set = $pdo->prepare("INSERT INTO settings (k,v) VALUES (?,?)
                        ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  $set->execute(['instance_name', $instance]);
  $set->execute(['instance_domain', $domain]);
  $set->execute(['owner_name', $name]);
  $set->execute(['owner_email', $email]);
  $set->execute(['site_language', $lang]);
  $set->execute(['installed_at', date('c')]);
  $set->execute(['enable_cache', '1']);
  out('settings cargadas', 'ok');

  // Seed bot rules (offline, ~5 patrones). Después sincroniza desde el panel.
  $count = (int)$pdo->query("SELECT count(*) FROM op3_botip_rules")->fetchColumn();
  out("Reglas anti-bot: $count cargadas · sincroniza desde Preferencias para la lista completa", 'ok');

  // Lock
  if (@file_put_contents($LOCK, date('c') . " · instalado por $email\n") === false) {
    throw new RuntimeException("No se pudo escribir $LOCK (revisa permisos de escritura en storage/)");
  }
  @chmod($LOCK, 0644);
  out('install.lock escrito · instalador desactivado', 'ok');
} catch (Throwable $e) {
  out('Error durante la instalación: ' . $e->getMessage(), 'err');
  exit(1);
}

// Resumen final
if (!$cli) {
  echo "<div style='background:#0a7;color:white;padding:20px 24px;border-radius:12px;margin-top:24px;font-family:system-ui'>
        <h2 style='margin:0 0 8px'>" . htmlspecialchars($t['installed_title']) . "</h2>
        <p style='margin:0 0 16px'>" . htmlspecialchars($t['login_with']) . " <strong>" . htmlspecialchars($email) . "</strong> · " . htmlspecialchars($t['password_as_set']) . "</p>
        <a href='/admin' style='display:inline-block;padding:10px 16px;background:white;color:#0a7;border-radius:8px;text-decoration:none;font-weight:600'>" . htmlspecialchars($t['go_to_studio']) . "</a>
        <a href='/' style='display:inline-block;padding:10px 16px;color:white;border:1px solid rgba(255,255,255,0.4);border-radius:8px;text-decoration:none;font-weight:600;margin-left:8px'>" . htmlspecialchars($t['view_public_site']) . "</a>
        </div>
        <details style='margin-top:24px;font-family:system-ui;font-size:13px;color:#666'>
        <summary>" . htmlspecialchars($t['next_steps']) . "</summary>
        <ol>
          <li>" . htmlspecialchars($t['step_cron']) . " <code>*/15 * * * * php " . realpath($ROOT . '/cli/op3-worker.php') . "</code></li>
          <li>" . $t['step_op3'] . "</li>
          <li>" . $t['step_geolite'] . "</li>
          <li>" . $t['step_protect'] . "</li>
        </ol>
        </details></body>";
} else {
  echo "\n";
  out("Instalado. Inicia sesión en https://$domain con $email", 'ok');
  out("Siguiente paso: cron OP3 → */15 * * * * php $ROOT/cli/op3-worker.php", 'info');
  out("Y sincroniza reglas anti-bot desde Preferencias → OP3.", 'info');
}
