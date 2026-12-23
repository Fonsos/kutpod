<?php
// pages/preferences.php — preferencias de instancia + OP3
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/op3-stats.php';

kp_require_role('owner', 'admin');

// POST · guardar campos de instancia en tabla settings
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'appearance') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  
  foreach (['admin_theme', 'admin_accent', 'public_theme', 'public_accent'] as $k) {
      if (!empty($_POST[$k])) {
          $set->execute([$k, trim($_POST[$k])]);
      }
  }

  // Remove old cookie if it exists to clean up
  if (isset($_COOKIE['kp_theme'])) {
      setcookie('kp_theme', '', time() - 3600, '/');
  }

  setcookie('kp_flash', 'Apariencia actualizada', time() + 30, '/');
  header('Location: /admin/preferences'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'instance') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?)
                           ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  foreach (['instance_name','instance_domain','instance_tagline','owner_name','timezone','site_language'] as $k) {
    if (isset($_POST[$k])) {
      $val = trim($_POST[$k]);
      $set->execute([$k, $val]);
      if ($k === 'site_language') {
        kp_set_lang($val);
        try { kp_cache_flush(); } catch (Throwable $e) {}
      }
    }
  }
  
  if (!empty($_FILES['instance_logo']['tmp_name']) && is_uploaded_file($_FILES['instance_logo']['tmp_name'])) {
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo ? finfo_file($finfo, $_FILES['instance_logo']['tmp_name']) : '';
    if ($finfo) finfo_close($finfo);
    $mimeMap = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','image/x-icon'=>'ico','image/vnd.microsoft.icon'=>'ico'];
    if (isset($mimeMap[$mime])) {
      $ext = $mimeMap[$mime];
      $name_file = 'instance_logo_' . bin2hex(random_bytes(8)) . '.' . $ext;
      $dest = __DIR__ . '/../media/' . $name_file;
      if (move_uploaded_file($_FILES['instance_logo']['tmp_name'], $dest)) {
        $set->execute(['instance_logo', '/media/' . $name_file]);
      }
    }
  }

  setcookie('kp_flash', 'Preferencias guardadas', time() + 30, '/');
  header('Location: /admin/preferences'); exit;
}


if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'ffmpeg_id3') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  $set->execute(['auto_id3_tags', !empty($_POST['auto_id3_tags']) ? '1' : '0']);
  setcookie('kp_flash', __('pref_id3_saved', 'Preferencia de etiquetas ID3 guardada'), time() + 30, '/');
  header('Location: /admin/preferences#ffmpeg'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'whisper_episodes') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  $set->execute(['transcript_episodes_enabled', !empty($_POST['transcript_episodes_enabled']) ? '1' : '0']);
  setcookie('kp_flash', 'Preferencia de transcripción de episodios guardada', time() + 30, '/');
  header('Location: /admin/preferences#ffmpeg'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'security_ip') {
  $rawIps = trim((string)($_POST['admin_ip_allowlist'] ?? ''));
  if ($rawIps !== '' && !kp_ip_in_allowlist(kp_client_ip(), $rawIps)) {
    setcookie('kp_flash', __('pref_ip_self_lock_err', 'Tu IP actual debe estar incluida para evitar bloquearte'), time() + 30, '/');
    header('Location: /admin/preferences#seguridad'); exit;
  }
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  $set->execute(['admin_ip_allowlist', $rawIps]);
  setcookie('kp_flash', __('pref_ip_saved', 'Control de acceso por IP actualizado'), time() + 30, '/');
  header('Location: /admin/preferences#seguridad'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'smtp') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  foreach (['smtp_host','smtp_port','smtp_user','smtp_pass','smtp_crypto','from_email','alert_email_to'] as $k) {
    if (isset($_POST[$k])) $set->execute([$k, trim($_POST[$k])]);
  }
  $allowedKinds = ['voicemail', 'fediverse', 'downloads', 'milestones', 'system'];
  $rawKinds = $_POST['alert_email_kinds'] ?? [];
  if (!is_array($rawKinds)) $rawKinds = [];
  $selectedKinds = array_values(array_intersect($allowedKinds, array_map('strval', $rawKinds)));
  $set->execute(['alert_email_kinds', json_encode($selectedKinds)]);

  $test_smtp = !empty($_POST['test_smtp']);
  if ($test_smtp) {
    require_once __DIR__ . '/../includes/mail.php';
    $to = $current_user['email'] ?? '';
    if ($to) {
      $subject = "Prueba de conexión SMTP - KutPod";
      $body = "¡Hola!\n\nEste es un mensaje de prueba para verificar que la configuración del servidor de correo en tu instancia de KutPod es correcta.\n\nFecha y hora: " . date('Y-m-d H:i:s') . "\n\nSaludos,\nEl equipo de KutPod";
      
      $ok = kp_send_mail($to, $subject, $body);
      if ($ok) {
        header('Location: /admin/preferences?smtp_test=success&to=' . urlencode($to) . '#correo'); exit;
      } else {
        header('Location: /admin/preferences?smtp_test=error#correo'); exit;
      }
    } else {
      header('Location: /admin/preferences?smtp_test=no_email#correo'); exit;
    }
  } else {
    setcookie('kp_flash', 'Configuración de correo guardada', time() + 30, '/');
    header('Location: /admin/preferences#correo'); exit;
  }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'update_token') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  $token = trim($_POST['update_github_token'] ?? '');
  $set->execute(['update_github_token', $token]);
  setcookie('kp_flash', $token ? 'Token de GitHub guardado' : 'Token de GitHub eliminado', time() + 30, '/');
  header('Location: /admin/preferences#update-token'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'cache_settings') {
  $set = kp_db()->prepare("INSERT INTO settings (k,v) VALUES (?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v, updated_at=datetime('now')");
  $enable = !empty($_POST['enable_cache']) ? '1' : '0';
  $set->execute(['enable_cache', $enable]);
  setcookie('kp_flash', 'Preferencias de caché guardadas', time() + 30, '/');
  header('Location: /admin/preferences#mantenimiento'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'cache_clear') {
  require_once __DIR__ . '/../includes/cache.php';
  kp_cache_clear();
  setcookie('kp_flash', 'Caché vaciada correctamente', time() + 30, '/');
  header('Location: /admin/preferences#mantenimiento'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'db_cleanup') {
  require_once __DIR__ . '/../cli/cleanup.php';
  setcookie('kp_flash', 'Base de datos limpiada correctamente', time() + 30, '/');
  header('Location: /admin/preferences#mantenimiento'); exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['_form'] ?? '') === 'queue_clear') {
  kp_db()->exec("DELETE FROM ap_delivery WHERE status='delivered'");
  setcookie('kp_flash', 'Procesos completados eliminados', time() + 30, '/');
  header('Location: /admin/preferences#mantenimiento'); exit;
}


$lastSync = kp_op3_last_sync();
$rulesCount = kp_op3_rules_count();
$inst = kp_instance();
?>
<div class="page-head">
  <div><h1 class="page-title"><?= __('nav_preferences') ?></h1>
  <p class="page-sub"><?= __('pref_desc', 'Instancia, apariencia, mantenimiento y API') ?></p></div>
</div>


<div class="kp-pref-shell">
  <div class="kp-pref-tabs-wrap">
    <nav class="kp-pref-tabs" role="tablist" aria-label="<?= __('nav_preferences') ?>">
      <a href="#apariencia" class="kp-pref-tab active" data-tab="apariencia" role="tab"><?= icon('palette', 14) ?> <span><?= __('pref_tab_appearance', 'Apariencia') ?></span><span class="kp-tab-dot"></span></a>
      <a href="#instancia" class="kp-pref-tab" data-tab="instancia" role="tab"><?= icon('globe', 14) ?> <span><?= __('pref_tab_instance', 'Instancia') ?></span><span class="kp-tab-dot"></span></a>
      <a href="#correo" class="kp-pref-tab" data-tab="correo" role="tab"><?= icon('inbox', 14) ?> <span><?= __('pref_smtp_header', 'Correo Electrónico') ?></span><span class="kp-tab-dot"></span></a>
      <a href="#api" class="kp-pref-tab" data-tab="api" role="tab"><?= icon('share', 14) ?> <span><?= __('nav_api', 'API') ?></span></a>
      <a href="#update-token" class="kp-pref-tab" data-tab="update-token" role="tab"><?= icon('refreshCw', 14) ?> <span><?= __('nav_update', 'Actualizaciones') ?></span><span class="kp-tab-dot"></span></a>
      <a href="#ffmpeg" class="kp-pref-tab" data-tab="ffmpeg" role="tab"><?= icon('cpu', 14) ?> <span><?= __('pref_ffmpeg_header', 'Dependencias (FFmpeg)') ?></span><span class="kp-tab-dot"></span></a>
      <a href="#op3" class="kp-pref-tab" data-tab="op3" role="tab"><?= icon('chart', 14) ?> <span>OP3 (<?= __('nav_analytics', 'Métricas') ?>)</span></a>
      <a href="#mantenimiento" class="kp-pref-tab" data-tab="mantenimiento" role="tab"><?= icon('archive', 14) ?> <span><?= __('pref_maint_header', 'Mantenimiento') ?></span><span class="kp-tab-dot"></span></a>
      <a href="#migracion" class="kp-pref-tab" data-tab="migracion" role="tab"><?= icon('externalLink', 14) ?> <span><?= __('pref_migr_header', 'Migración URL') ?></span></a>
      <a href="#seguridad" class="kp-pref-tab" data-tab="seguridad" role="tab"><?= icon('shield', 14) ?> <span><?= __('pref_tab_security', 'Seguridad') ?></span><span class="kp-tab-dot"></span></a>
    </nav>
    <div class="kp-pref-select-wrap">
      <select id="kp-pref-select" class="select kp-pref-select" aria-label="<?= __('nav_preferences') ?>">
        <option value="apariencia"><?= __('pref_tab_appearance', 'Apariencia') ?></option>
        <option value="instancia"><?= __('pref_tab_instance', 'Instancia') ?></option>
        <option value="correo"><?= __('pref_smtp_header', 'Correo Electrónico') ?></option>
        <option value="api"><?= __('nav_api', 'API') ?></option>
        <option value="update-token"><?= __('nav_update', 'Actualizaciones') ?></option>
        <option value="ffmpeg"><?= __('pref_ffmpeg_header', 'Dependencias (FFmpeg)') ?></option>
        <option value="op3">OP3 (<?= __('nav_analytics', 'Métricas') ?>)</option>
        <option value="mantenimiento"><?= __('pref_maint_header', 'Mantenimiento') ?></option>
        <option value="migracion"><?= __('pref_migr_header', 'Migración URL') ?></option>
        <option value="seguridad"><?= __('pref_tab_security', 'Seguridad') ?></option>
      </select>
    </div>
  </div>

  <form id="apariencia" class="card kp-pref-panel active" data-panel="apariencia" data-track-dirty="1" method="POST">
    <?= kp_csrf_field() ?>
    <input type="hidden" name="_form" value="appearance">
    <div class="card-title" style="margin-bottom:14px"><?= __('pref_header_appearance_admin', 'Apariencia del Dashboard (Admin)') ?></div>
    <div class="field-row">
      <div class="field">
        <div class="label"><?= __('pref_admin_theme_label', 'Tema de la interfaz') ?></div>
        <select class="select" name="admin_theme">
          <?php $adm_th = kp_setting('admin_theme', 'dark'); ?>
          <option value="dark" <?= $adm_th === 'dark' ? 'selected' : '' ?>><?= __('pref_theme_dark', 'Oscuro') ?></option>
          <option value="light" <?= $adm_th === 'light' ? 'selected' : '' ?>><?= __('pref_theme_light', 'Claro') ?></option>
        </select>
      </div>
      <div class="field">
        <div class="label"><?= __('pref_admin_accent_label', 'Color de acento') ?></div>
        <select class="select" name="admin_accent">
          <?php $adm_acc = kp_setting('admin_accent', '#ff5f7e'); ?>
          <option value="#ff5f7e" <?= $adm_acc === '#ff5f7e' ? 'selected' : '' ?>><?= __('pref_accent_pink', 'Rosa KutPod') ?></option>
          <option value="#f97316" <?= $adm_acc === '#f97316' ? 'selected' : '' ?>><?= __('pref_accent_orange', 'Naranja') ?></option>
          <option value="#10b981" <?= $adm_acc === '#10b981' ? 'selected' : '' ?>><?= __('pref_accent_green', 'Verde') ?></option>
          <option value="#3b82f6" <?= $adm_acc === '#3b82f6' ? 'selected' : '' ?>><?= __('pref_accent_blue', 'Azul') ?></option>
          <option value="#8b5cf6" <?= $adm_acc === '#8b5cf6' ? 'selected' : '' ?>><?= __('pref_accent_violet', 'Violeta') ?></option>
        </select>
      </div>
    </div>

    <div class="card-title" style="margin-bottom:14px;margin-top:24px;border-top:1px solid var(--border);padding-top:24px"><?= __('pref_header_appearance_public', 'Apariencia del Sitio Público (Home)') ?></div>
    <div class="field-row">
      <div class="field">
        <div class="label"><?= __('pref_admin_theme_label', 'Tema del sitio') ?></div>
        <select class="select" name="public_theme">
          <?php $pub_th = kp_setting('public_theme', 'light'); ?>
          <option value="light" <?= $pub_th === 'light' ? 'selected' : '' ?>><?= __('pref_theme_light', 'Claro') ?></option>
          <option value="dark" <?= $pub_th === 'dark' ? 'selected' : '' ?>><?= __('pref_theme_dark', 'Oscuro') ?></option>
        </select>
      </div>
      <div class="field">
        <div class="label"><?= __('pref_admin_accent_label', 'Color de acento') ?></div>
        <select class="select" name="public_accent">
          <?php $pub_acc = kp_setting('public_accent', '#ff5f7e'); ?>
          <option value="#ff5f7e" <?= $pub_acc === '#ff5f7e' ? 'selected' : '' ?>><?= __('pref_accent_pink', 'Rosa KutPod') ?></option>
          <option value="#f97316" <?= $pub_acc === '#f97316' ? 'selected' : '' ?>><?= __('pref_accent_orange', 'Naranja') ?></option>
          <option value="#10b981" <?= $pub_acc === '#10b981' ? 'selected' : '' ?>><?= __('pref_accent_green', 'Verde') ?></option>
          <option value="#3b82f6" <?= $pub_acc === '#3b82f6' ? 'selected' : '' ?>><?= __('pref_accent_blue', 'Azul') ?></option>
          <option value="#8b5cf6" <?= $pub_acc === '#8b5cf6' ? 'selected' : '' ?>><?= __('pref_accent_violet', 'Violeta') ?></option>
        </select>
      </div>
    </div>

    <button class="btn btn-primary" type="submit" style="margin-top:20px"><?= __('pref_apply_appearance', 'Aplicar apariencia') ?></button>
  </form>

  <form id="instancia" class="card kp-pref-panel" data-panel="instancia" data-track-dirty="1" method="POST" enctype="multipart/form-data">
    <?= kp_csrf_field() ?>
    <input type="hidden" name="_form" value="instance">
    <div class="card-title" style="margin-bottom:14px"><?= __('pref_tab_instance') ?></div>
    <div class="kp-pref-grid-2">
      <div class="field">
        <div class="label"><?= __('pref_instance_name') ?></div>
        <input class="input" name="instance_name" value="<?= e($inst['name']) ?>">
      </div>
      <div class="field">
        <div class="label"><?= __('pref_owner_label', 'Propietario ("Podcasts de...")') ?></div>
        <input class="input" name="owner_name" value="<?= e($inst['owner']) ?>" placeholder="Ernesto">
      </div>
      <div class="field">
        <div class="label"><?= __('pref_domain_label', 'Dominio') ?></div>
        <input class="input" name="instance_domain" value="<?= e($inst['domain']) ?>">
      </div>
      <div class="field">
        <div class="label"><?= __('pref_tagline_label', 'Tagline (opcional)') ?></div>
        <input class="input" name="instance_tagline" value="<?= e($inst['tagline']) ?>" placeholder="Tres podcasts, un feed propio.">
      </div>
      <div class="field">
        <div class="label"><?= __('pref_language_title') ?></div>
        <select class="select" name="site_language">
          <option value="es" <?= kp_setting('site_language', 'es') === 'es' ? 'selected' : '' ?>><?= __('spanish') ?> (Spanish)</option>
          <option value="en" <?= kp_setting('site_language', 'es') === 'en' ? 'selected' : '' ?>><?= __('english') ?> (English)</option>
        </select>
        <div class="help" style="margin-top:4px"><?= __('pref_language_desc') ?></div>
      </div>
      <div class="field">
        <div class="label"><?= __('pref_server_timezone', 'Zona horaria del servidor') ?></div>
        <select class="select" name="timezone">
          <option value=""><?= __('pref_default_timezone', ['tz' => date_default_timezone_get()]) ?></option>
          <?php foreach (timezone_identifiers_list() as $tz): ?>
            <option value="<?= e($tz) ?>" <?= kp_setting('timezone') === $tz ? 'selected' : '' ?>><?= e($tz) ?></option>
          <?php endforeach; ?>
        </select>
        <div class="help" style="margin-top:4px"><?= __('pref_timezone_help', ['time' => '<strong>' . date('Y-m-d H:i:s') . '</strong>']) ?></div>
      </div>
      <div class="field kp-pref-full">
        <div class="label"><?= __('pref_logo_favicon', 'Logotipo / Favicon (opcional)') ?></div>
        <div style="display:flex;align-items:center;gap:10px">
          <input class="input" type="file" name="instance_logo" id="instance_logo" accept="image/*" style="flex:1">
          <button id="instance_logo_cancel" type="button" class="btn btn-ghost" style="display:none;color:var(--red);padding:4px 8px;font-size:12px"><?= icon('x',12) ?> <?= __('pref_cancel', 'Cancelar') ?></button>
        </div>
        <?php $logo = kp_setting('instance_logo'); if ($logo): ?>
          <div style="margin-top:6px"><img src="<?= e($logo) ?>" style="height:32px;border-radius:4px"></div>
        <?php endif; ?>
      </div>
    </div>
    <button class="btn btn-primary" type="submit" style="margin-top:16px"><?= __('save', 'Guardar') ?></button>
  </form>


  <form id="correo" class="card kp-pref-panel" data-panel="correo" data-track-dirty="1" method="POST">
    <?= kp_csrf_field() ?>
    <input type="hidden" name="_form" value="smtp">
    <?php if (isset($_GET['smtp_test'])): ?>
      <?php if ($_GET['smtp_test'] === 'success'): ?>
        <div class="card" style="padding:14px;margin-bottom:16px;border:1px solid rgba(16,185,129,0.3);background:rgba(16,185,129,0.05);color:var(--text);box-shadow:none">
          <div class="row" style="gap:10px;align-items:center">
            <div style="color:#10b981;display:grid;place-items:center"><?= icon('check',16) ?></div>
            <div style="font-size:13px;font-weight:500"><?= __('pref_smtp_success', ['to' => '<strong>' . e($_GET['to'] ?? '') . '</strong>']) ?></div>
          </div>
        </div>
      <?php elseif ($_GET['smtp_test'] === 'error'): ?>
        <div class="card" style="padding:14px;margin-bottom:16px;border:1px solid rgba(239,68,68,0.3);background:rgba(239,68,68,0.05);color:var(--text);box-shadow:none">
          <div class="row" style="gap:10px;align-items:flex-start">
            <div style="color:#ef4444;margin-top:2px;display:grid;place-items:center"><?= icon('x',16) ?></div>
            <div class="col" style="gap:4px">
              <div style="font-size:13px;font-weight:600;color:#ef4444"><?= __('error', 'Error') ?></div>
              <div style="font-size:12.5px;color:var(--text-3);line-height:1.4"><?= __('pref_smtp_error') ?></div>
            </div>
          </div>
        </div>
      <?php elseif ($_GET['smtp_test'] === 'no_email'): ?>
        <div class="card" style="padding:14px;margin-bottom:16px;border:1px solid rgba(245,158,11,0.3);background:rgba(245,158,11,0.05);color:var(--text);box-shadow:none">
          <div class="row" style="gap:10px;align-items:center">
            <div style="color:#f59e0b;display:grid;place-items:center"><?= icon('bell',16) ?></div>
            <div style="font-size:13px;font-weight:500"><?= __('pref_smtp_no_email') ?></div>
          </div>
        </div>
      <?php endif; ?>
    <?php endif; ?>
    <div class="card-title" style="margin-bottom:14px"><?= __('pref_smtp_header', 'Correo Electrónico (SMTP)') ?></div>
    <div style="font-size:12.5px;color:var(--text-3);margin-bottom:12px"><?= __('pref_smtp_desc') ?></div>
    <div class="field-row">
      <div class="field">
        <div class="label"><?= __('pref_smtp_host_label', 'Host SMTP') ?></div>
        <input class="input" name="smtp_host" value="<?= e(kp_setting('smtp_host', '')) ?>" placeholder="smtp.tuservidor.com">
      </div>
      <div class="field" style="flex:0.5">
        <div class="label"><?= __('pref_smtp_port_label', 'Puerto') ?></div>
        <input class="input" type="number" name="smtp_port" value="<?= e(kp_setting('smtp_port', '465')) ?>" placeholder="465">
      </div>
    </div>
    <div class="field-row" style="margin-top:12px">
      <div class="field">
        <div class="label"><?= __('pref_smtp_user_label', 'Usuario SMTP') ?></div>
        <input class="input" name="smtp_user" value="<?= e(kp_setting('smtp_user', '')) ?>" placeholder="usuario@tuservidor.com">
      </div>
      <div class="field">
        <div class="label"><?= __('pref_smtp_pass_label', 'Contraseña SMTP') ?></div>
        <input class="input" type="password" name="smtp_pass" value="<?= e(kp_setting('smtp_pass', '')) ?>" placeholder="••••••••">
      </div>
    </div>
    <div class="field-row" style="margin-top:12px">
      <div class="field">
        <div class="label"><?= __('pref_smtp_crypto_label', 'Cifrado') ?></div>
        <select class="select" name="smtp_crypto">
          <?php $crypto = kp_setting('smtp_crypto', 'ssl'); ?>
          <option value="ssl" <?= $crypto==='ssl'?'selected':'' ?>><?= __('pref_crypto_ssl') ?></option>
          <option value="tls" <?= $crypto==='tls'?'selected':'' ?>><?= __('pref_crypto_tls') ?></option>
          <option value="" <?= $crypto===''?'selected':'' ?>><?= __('pref_crypto_none') ?></option>
        </select>
      </div>
      <div class="field">
        <div class="label"><?= __('pref_smtp_from_label', 'Correo del Remitente (From)') ?></div>
        <input class="input" type="email" name="from_email" value="<?= e(kp_setting('from_email', '')) ?>" placeholder="noreply@tuservidor.com">
      </div>
    </div>
    <?php
      $emailKinds = json_decode(kp_setting('alert_email_kinds', '[]'), true);
      if (!is_array($emailKinds)) $emailKinds = [];
      $alertKindOpts = [
        'voicemail'  => __('nav_voicemail', 'Voicemail (nuevas notas de voz y respuestas)'),
        'fediverse'  => __('nav_fediverse', 'Fediverso (seguidores, menciones, favoritos)'),
        'downloads'  => __('alerts_tab_downloads', 'Descargas (informes OP3)'),
        'milestones' => __('alerts_tab_milestones', 'Hitos (metas de descargas alcanzadas)'),
        'system'     => __('alerts_tab_system', 'Sistema (seguridad, plugins, errores)'),
      ];
    ?>
    <div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border)">
      <div class="label" style="margin-bottom:6px"><?= __('pref_alert_email_title', 'Notificaciones de Alertas por Email') ?></div>
      <div style="font-size:12.5px;color:var(--text-3);margin-bottom:10px"><?= __('pref_alert_email_desc', 'Elige qué categorías de alertas quieres recibir automáticamente en tu correo cuando ocurran.') ?></div>
      <div class="field" style="margin-bottom:10px">
        <div class="label"><?= __('pref_alert_email_to', 'Correo de destino para alertas (opcional)') ?></div>
        <input class="input" type="email" name="alert_email_to" value="<?= e(kp_setting('alert_email_to', '')) ?>" placeholder="<?= e($current_user['email'] ?? 'admin@tuservidor.com') ?>">
      </div>
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:8px">
        <?php foreach ($alertKindOpts as $kKey => $kLabel): ?>
          <label style="display:flex;align-items:center;gap:8px;padding:8px 10px;border-radius:8px;background:var(--surface-2);border:1px solid var(--border);font-size:13px;cursor:pointer">
            <input type="checkbox" name="alert_email_kinds[]" value="<?= e($kKey) ?>" <?= in_array($kKey, $emailKinds, true) ? 'checked' : '' ?>>
            <span><?= e($kLabel) ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="row" style="gap:10px;margin-top:14px">
      <button class="btn btn-primary" type="submit"><?= __('pref_smtp_save_btn', 'Guardar configuración SMTP') ?></button>
      <button class="btn" type="submit" name="test_smtp" value="1"><?= __('pref_smtp_test_btn', 'Probar envío de correo') ?></button>
    </div>
  </form>

  <div id="api" class="card kp-pref-panel" data-panel="api">
    <div class="card-head">
      <div>
        <div class="card-title"><?= __('pref_api_header', 'API y Contraseñas de Aplicación') ?></div>
        <div style="font-size:12.5px;color:var(--text-3);margin-top:4px">
          <?= __('pref_api_desc') ?>
        </div>
      </div>
    </div>
    <div style="font-size:13.5px;line-height:1.5;margin-top:14px">
      <p><?= __('pref_api_text') ?></p>
      <div style="margin-top:16px">
        <a class="btn btn-primary" href="<?= admin_url('api') ?>" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none">
          <?= icon('share', 13) ?> <?= __('pref_api_go_btn', 'Ir al Gestor de Tokens de API') ?>
        </a>
      </div>
    </div>
  </div>

  <form class="card kp-pref-panel" data-panel="update-token" data-track-dirty="1" method="POST" id="update-token">
    <?= kp_csrf_field() ?>
    <input type="hidden" name="_form" value="update_token">
    <div class="card-title" style="margin-bottom:14px"><?= icon('refreshCw',16) ?> <?= __('pref_updates_header', 'Actualizaciones (GitHub · Opcional para desarrollo)') ?></div>
    <div style="font-size:12.5px;color:var(--text-3);margin-bottom:12px"><?= __('pref_updates_desc') ?></div>
    <div class="field">
      <div class="label"><?= __('pref_updates_pat_label') ?> <span style="font-weight:normal;color:var(--text-3);font-size:11px"><?= __('pref_updates_pat_help') ?></span></div>
      <input class="input" name="update_github_token" value="<?= e(kp_setting('update_github_token', '')) ?>" placeholder="github_pat_xxxxxxxxxxxxxxxxx" style="font-family:ui-monospace,monospace">
    </div>
    <div class="row" style="gap:10px;margin-top:14px">
      <button class="btn btn-primary" type="submit"><?= __('pref_updates_save_token', 'Guardar token') ?></button>
      <a class="btn" href="/admin/update"><?= icon('search',13) ?> <?= __('pref_updates_go_btn', 'Ir a Actualizaciones') ?></a>
    </div>
  </form>

  <div id="ffmpeg" class="card kp-pref-panel" data-panel="ffmpeg">
    <div class="card-head">
      <div>
        <div class="card-title"><?= __('pref_ffmpeg_header', 'Dependencias (FFmpeg)') ?></div>
        <div style="font-size:12.5px;color:var(--text-3);margin-top:4px">
          <?= __('pref_ffmpeg_desc') ?>
        </div>
      </div>
      <?php
      require_once __DIR__ . '/../includes/ffmpeg.php';
      $has_ffmpeg = kp_has_ffmpeg();
      ?>
      <span class="pill"><?= $has_ffmpeg ? __('pref_ffmpeg_installed', 'Instalado') : __('pref_ffmpeg_not_installed', 'No instalado') ?></span>
    </div>

    <div class="row" style="gap:10px;margin-top:14px;flex-wrap:wrap">
      <button class="btn <?= $has_ffmpeg ? 'btn-ghost' : 'btn-primary' ?>" id="ffmpeg-install-btn" type="button" onclick="kpInstallFFmpeg(this)">
        <?= icon($has_ffmpeg ? 'refresh' : 'download', 13) ?> <?= $has_ffmpeg ? __('pref_ffmpeg_reinstall', 'Reinstalar FFmpeg') : __('pref_ffmpeg_install_local', 'Instalar FFmpeg localmente') ?>
      </button>
      <div id="ffmpeg-status" style="font-size:12.5px;color:var(--text-3);align-self:center"></div>
    </div>

    <form method="POST" data-track-dirty="1" style="margin-top:16px;padding-top:16px;border-top:1px solid var(--border)">
      <?= kp_csrf_field() ?>
      <input type="hidden" name="_form" value="ffmpeg_id3">
      <label class="toggle-row" style="margin-bottom:10px">
        <span>
          <strong><?= __('pref_id3_title', 'Escribir etiquetas ID3v2 automáticamente en MP3') ?></strong><br>
          <span class="help"><?= __('pref_id3_desc', 'Opcional. Al subir o publicar un MP3 local (desde KutPod o KutEditor), incrusta título, podcast, autor, número de episodio y portada usando ffmpeg -c copy sin recodificar el audio.') ?></span>
        </span>
        <label class="toggle">
          <input type="checkbox" name="auto_id3_tags" value="1" <?= kp_setting('auto_id3_tags', '0') === '1' ? 'checked' : '' ?> <?= $has_ffmpeg ? '' : 'disabled' ?>>
          <span class="toggle-track"></span>
        </label>
      </label>
      <button type="submit" class="btn btn-sm" <?= $has_ffmpeg ? '' : 'disabled' ?>><?= __('save_changes', 'Guardar cambios') ?></button>
    </form>

    <hr style="border:0;border-top:1px solid var(--border);margin:16px 0">

    <form method="post" data-track-dirty="1">
      <?= kp_csrf_field() ?>
      <input type="hidden" name="_form" value="whisper_episodes">
      <label class="toggle-row" style="margin-bottom:10px">
        <span>
          <strong>Transcripción automática de episodios (Whisper)</strong><br>
          <span class="help">Activa o desactiva de forma independiente la transcripción automática de episodios con Whisper (configurable luego por cada podcast, sin depender del plugin Voicemail).</span>
        </span>
        <label class="toggle">
          <input type="checkbox" name="transcript_episodes_enabled" value="1" <?= kp_setting('transcript_episodes_enabled', '1') === '1' ? 'checked' : '' ?>>
          <span class="toggle-track"></span>
        </label>
      </label>
      <button type="submit" class="btn btn-sm"><?= __('save_changes', 'Guardar cambios') ?></button>
    </form>
  </div>


  <div id="op3" class="card kp-pref-panel" data-panel="op3">
    <div class="card-head">
      <div>
        <div class="card-title"><?= __('pref_op3_header', 'OP3 · Tracker nativo de descargas') ?></div>
        <div style="font-size:12.5px;color:var(--text-3);margin-top:4px">
          <?= __('pref_op3_desc') ?>
        </div>
      </div>
      <span class="pill"><?= kp_op3_tables_exist() ? __('pref_op3_active', 'Activo') : __('pref_op3_pending', 'Pendiente de primer worker') ?></span>
    </div>

    <div class="grid-12" style="margin-top:14px;gap:12px">
      <div class="card span-4" style="background:var(--surface-2);padding:14px">
        <div style="font-size:11px;color:var(--text-3);text-transform:uppercase;letter-spacing:0.06em">Endpoint</div>
        <div style="font-family:ui-monospace,monospace;font-size:13px;margin-top:6px">/r/{show}/{ep}/audio.mp3</div>
      </div>
      <div class="card span-4" style="background:var(--surface-2);padding:14px">
        <div style="font-size:11px;color:var(--text-3);text-transform:uppercase;letter-spacing:0.06em"><?= __('pref_op3_antibot_rules', 'Reglas anti-bot') ?></div>
        <div class="tabular" style="font-size:22px;font-weight:600;margin-top:2px"><?= number_format($rulesCount) ?></div>
        <div style="font-size:11px;color:var(--text-3)"><?= __('pref_op3_loaded_in_db', 'cargadas en BD') ?></div>
      </div>
      <div class="card span-4" style="background:var(--surface-2);padding:14px">
        <div style="font-size:11px;color:var(--text-3);text-transform:uppercase;letter-spacing:0.06em"><?= __('pref_op3_last_sync', 'Última sincronización') ?></div>
        <div style="font-size:13px;margin-top:6px"><?= $lastSync ? e(date('d M Y · H:i', strtotime($lastSync['updated_at']))) : '—' ?></div>
      </div>
    </div>

    <div class="row" style="gap:10px;margin-top:14px;flex-wrap:wrap">
      <button class="btn btn-primary" id="op3-sync-btn" type="button" onclick="kpOp3Sync(this)">
        <?= icon('refresh',13) ?> <?= __('pref_op3_sync_btn', 'Sincronizar reglas desde OP3') ?>
      </button>
      <a class="btn" href="/storage/OP3-README.md" target="_blank">
        <?= icon('file',13) ?> <?= __('pref_op3_docs_btn', 'Ver documentación') ?>
      </a>
      <div id="op3-sync-status" style="font-size:12.5px;color:var(--text-3);align-self:center"></div>
    </div>
  </div>

  <div id="mantenimiento" class="card kp-pref-panel" data-panel="mantenimiento">
    <div class="card-head">
      <div>
        <div class="card-title"><?= __('pref_maint_header', 'Mantenimiento') ?></div>
        <div style="font-size:12.5px;color:var(--text-3);margin-top:4px">
          <?= __('pref_maint_desc') ?>
        </div>
      </div>
      <span class="pill"><?= kp_setting('enable_cache', false) ? __('pref_maint_cache_active', 'Caché Activada') : __('pref_maint_cache_inactive', 'Caché Desactivada') ?></span>
    </div>

    <form method="POST" data-track-dirty="1" style="margin-top:14px;display:flex;align-items:center;gap:12px">
      <?= kp_csrf_field() ?>
      <input type="hidden" name="_form" value="cache_settings">
      <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
        <input type="checkbox" name="enable_cache" value="1" <?= kp_setting('enable_cache', false) ? 'checked' : '' ?>>
        <span style="font-size:13px"><?= __('pref_maint_enable_cache', 'Habilitar caché local (almacenada en cache.db)') ?></span>
      </label>
      <button class="btn btn-primary" type="submit" style="padding:4px 10px;font-size:12px"><?= __('save', 'Guardar') ?></button>
    </form>

    <div class="grid-12" style="margin-top:24px;border-top:1px solid var(--border);padding-top:24px;gap:16px">
      <form class="card span-4" method="POST" style="background:var(--surface-2);padding:16px">
        <?= kp_csrf_field() ?>
        <input type="hidden" name="_form" value="cache_clear">
        <div style="font-weight:600;font-size:13.5px;margin-bottom:6px"><?= __('pref_maint_sys_cache', 'Caché del Sistema') ?></div>
        <div style="font-size:12px;color:var(--text-3);margin-bottom:14px;line-height:1.5"><?= __('pref_maint_sys_cache_desc') ?></div>
        <button class="btn" type="submit" style="background:#dc2626;color:white;border-color:#dc2626;font-weight:600;width:100%" onclick="return confirm('¿Seguro que deseas vaciar toda la caché actual?')"><?= icon('trash', 13) ?> <?= __('pref_maint_clear_cache_btn', 'Limpiar Caché') ?></button>
      </form>

      <form class="card span-4" method="POST" style="background:var(--surface-2);padding:16px">
        <?= kp_csrf_field() ?>
        <input type="hidden" name="_form" value="db_cleanup">
        <div style="font-weight:600;font-size:13.5px;margin-bottom:6px"><?= __('pref_maint_db', 'Base de Datos') ?></div>
        <div style="font-size:12px;color:var(--text-3);margin-bottom:14px;line-height:1.5"><?= __('pref_maint_db_desc') ?></div>
        <button class="btn" type="submit" style="background:#f59e0b;color:white;border-color:#f59e0b;font-weight:600;width:100%" onclick="return confirm('¿Limpiar historial de DB? Esta acción no se puede deshacer.')"><?= icon('trash', 13) ?> <?= __('pref_maint_clean_db_btn', 'Limpiar DB') ?></button>
      </form>

      <form class="card span-4" method="POST" style="background:var(--surface-2);padding:16px">
        <?= kp_csrf_field() ?>
        <input type="hidden" name="_form" value="queue_clear">
        <div style="font-weight:600;font-size:13.5px;margin-bottom:6px"><?= __('pref_maint_queue', 'Cola de Procesos') ?></div>
        <div style="font-size:12px;color:var(--text-3);margin-bottom:14px;line-height:1.5"><?= __('pref_maint_queue_desc') ?></div>
        <button class="btn" type="submit" style="font-weight:600;width:100%" onclick="return confirm('¿Limpiar procesos entregados?');"><?= icon('trash', 13) ?> <?= __('pref_maint_clean_queue_btn', 'Limpiar Procesos') ?></button>
      </form>
    </div>
  </div>

  <div id="migracion" class="card kp-pref-panel" data-panel="migracion">
    <div class="card-head">
      <div>
        <div class="card-title"><?= __('pref_migr_header', 'Migrar URL base') ?></div>
        <div style="font-size:12.5px;color:var(--text-3);margin-top:4px">
          <?= __('pref_migr_desc') ?>
        </div>
      </div>
    </div>

    <div class="grid-12" style="margin-top:14px;gap:12px">
      <div class="field span-6">
        <label class="label">URL actual (origen)</label>
        <input class="input" id="rw_from" placeholder="https://test.tupodcast.com" style="font-family:ui-monospace,monospace">
        <div class="help" style="margin-top:4px">Sin barra final. Ej: <code>https://import.tupodcast.com</code></div>
      </div>
      <div class="field span-6">
        <label class="label">URL nueva (destino)</label>
        <input class="input" id="rw_to" placeholder="https://www.tupodcast.com" style="font-family:ui-monospace,monospace">
        <div class="help" style="margin-top:4px">Sin barra final. Ej: <code>https://www.tupodcast.com</code></div>
      </div>
    </div>

    <div class="row" style="gap:10px;margin-top:14px;flex-wrap:wrap">
      <button class="btn" type="button" onclick="kpRewriteBaseUrl(true)">
        <?= icon('search',13) ?> Simular (dry-run)
      </button>
      <button class="btn btn-primary" type="button" onclick="kpRewriteBaseUrl(false)">
        <?= icon('arrowRight',13) ?> Reescribir ahora
      </button>
      <div id="rw_status" style="font-size:12.5px;color:var(--text-3);align-self:center"></div>
    </div>

    <pre id="rw_report" style="display:none;background:var(--surface-2);padding:14px;border-radius:8px;margin-top:14px;font-size:12px;overflow:auto;max-height:300px;font-family:ui-monospace,monospace;white-space:pre-wrap;color:var(--text)"></pre>

    <div style="font-size:12px;color:var(--text-3);margin-top:14px;line-height:1.55">
      <strong style="color:var(--text-2)"><?= __('pref_rw_what_rewritten', 'Qué se reescribe:') ?></strong> <?= __('pref_rw_what_desc', 'portadas y banners de podcasts · audio_url, cover, transcripciones, capítulos y notas de episodios · bloques de páginas estáticas · custom tags XML del RSS.') ?>
      <strong style="color:var(--text-2)"><?= __('pref_rw_not_touched', 'No se toca:') ?></strong> <?= __('pref_rw_not_touched_desc', 'contraseñas, tokens, contadores ni datos de OP3 (los hashes son irreversibles). Recomendado: <em>simular</em> primero para ver qué cambia.') ?>
    </div>
  </div>

  <!-- Control de acceso por IP al panel admin -->
  <form id="seguridad" class="card kp-pref-panel" data-panel="seguridad" data-track-dirty="1" method="POST">
    <?= kp_csrf_field() ?>
    <input type="hidden" name="_form" value="security_ip">
    <div class="card-title" style="margin-bottom:8px"><?= __('pref_ip_title', 'Control de acceso por IP (Panel Admin)') ?></div>
    <div style="font-size:12.5px;color:var(--text-3);margin-bottom:12px">
      <?= __('pref_ip_desc', 'Opcional. Lista de IPs o rangos CIDR permitidos (uno por línea o separados por comas). Déjalo vacío para permitir acceso desde cualquier IP.') ?>
      · <?= __('pref_ip_yours', 'Tu IP actual:') ?> <code id="kp-my-ip"><?= e(kp_client_ip()) ?></code>
    </div>
    <textarea class="textarea" id="admin_ip_allowlist" name="admin_ip_allowlist" rows="3" placeholder="203.0.113.10&#10;192.168.1.0/24" style="font-family:ui-monospace,monospace;font-size:12.5px"><?= e(kp_setting('admin_ip_allowlist', '')) ?></textarea>
    <div class="row" style="gap:10px;margin-top:12px;flex-wrap:wrap">
      <button type="button" class="btn" onclick="const ta=document.getElementById('admin_ip_allowlist');const ip=document.getElementById('kp-my-ip').textContent.trim();if(ip && !ta.value.includes(ip)){ta.value=(ta.value.trim()?ta.value.trim()+'\n':'')+ip;}">+ <?= __('pref_ip_add_mine', 'Añadir mi IP actual') ?></button>
      <button type="submit" class="btn btn-primary"><?= icon('shield',13) ?> <?= __('save_changes', 'Guardar cambios') ?></button>
    </div>
  </form>
  <!-- Barra flotante de cambios sin guardar -->
  <div id="kp-unsaved-bar" class="kp-unsaved-bar" role="status" aria-live="polite">
    <span class="kp-unsaved-text"><?= __('pref_unsaved_changes', 'Tienes cambios sin guardar') ?></span>
    <div class="kp-unsaved-actions">
      <button type="button" class="btn btn-ghost btn-sm" id="kp-unsaved-discard"><?= __('pref_discard', 'Descartar') ?></button>
      <button type="button" class="btn btn-primary btn-sm" id="kp-unsaved-save"><?= __('save_changes', 'Guardar cambios') ?></button>
    </div>
  </div>
</div>

<script>
const PREF_I18N = {
  ffmpegDownloading: <?= json_encode(__('pref_ffmpeg_downloading', 'Descargando y extrayendo FFmpeg... (Puede tomar varios minutos)')) ?>,
  ffmpegNetError: <?= json_encode(__('pref_ffmpeg_net_error', '❌ Error de red o timeout al descargar')) ?>,
  op3Downloading: <?= json_encode(__('pref_op3_downloading', 'Descargando bots.ts…')) ?>,
  op3SyncStartedBg: <?= json_encode(__('pref_op3_sync_started_bg', '✓ Sincronización iniciada en background')) ?>,
  op3SyncUpdated: <?= json_encode(__('pref_op3_sync_updated', '✓ {hashes} hashes + {patterns} patrones actualizados')) ?>,
  rwFillBoth: <?= json_encode(__('pref_rw_fill_both', '❌ Rellena ambos campos')) ?>,
  rwConfirm: <?= json_encode(__('pref_rw_confirm', '¿Reescribir TODO el contenido de {from} → {to}? Esto es irreversible.')) ?>,
  rwSimulating: <?= json_encode(__('pref_rw_simulating', 'Simulando…')) ?>,
  rwRewriting: <?= json_encode(__('pref_rw_rewriting', 'Reescribiendo…')) ?>,
  rwIdenticalNoop: <?= json_encode(__('pref_rw_identical_noop', 'Las URLs son idénticas, nada que hacer')) ?>,
  rwSimResult: <?= json_encode(__('pref_rw_sim_result', '✓ Simulación · {count} filas se modificarían')) ?>,
  rwMigrationCompleted: <?= json_encode(__('pref_rw_migration_completed', '✓ Migración completada · {count} filas actualizadas')) ?>,
  rwNone: <?= json_encode(__('pref_rw_none', '(ninguno)')) ?>
};

const logoInput = document.getElementById('instance_logo');
const logoCancel = document.getElementById('instance_logo_cancel');

logoInput?.addEventListener('change', function() {
  if (this.files[0]) {
    if (logoCancel) logoCancel.style.display = 'inline-flex';
  } else {
    if (logoCancel) logoCancel.style.display = 'none';
  }
});

logoCancel?.addEventListener('click', function() {
  if (logoInput) logoInput.value = '';
  this.style.display = 'none';
});
function kpInstallFFmpeg(btn){
  const status = document.getElementById('ffmpeg-status');
  btn.disabled = true; status.textContent = PREF_I18N.ffmpegDownloading;
  fetch('/install-ffmpeg.php', {method:'POST'})
    .then(r => r.json())
    .then(j => {
      if (j.error) { status.textContent = '❌ ' + j.error; btn.disabled = false; }
      else { status.textContent = '✓ ' + j.message; setTimeout(()=>location.reload(), 2000); }
    })
    .catch(e => { status.textContent = PREF_I18N.ffmpegNetError; btn.disabled = false; });
}

function kpOp3Sync(btn){
  const status = document.getElementById('op3-sync-status');
  btn.disabled = true; status.textContent = PREF_I18N.op3Downloading;
  fetch('/op3-sync.php', {method:'POST'})
    .then(r => r.json())
    .then(j => {
      if (j.error) { status.textContent = '❌ ' + j.error; }
      else if (j.starting) { status.textContent = PREF_I18N.op3SyncStartedBg; }
      else { status.textContent = PREF_I18N.op3SyncUpdated.replace('{hashes}', j.hashes||0).replace('{patterns}', j.patterns||0); setTimeout(()=>location.reload(), 1200); }
    })
    .catch(e => status.textContent = '❌ ' + e.message)
    .finally(() => btn.disabled = false);
}

function kpRewriteBaseUrl(dry){
  const from = document.getElementById('rw_from').value.trim();
  const to   = document.getElementById('rw_to').value.trim();
  const status = document.getElementById('rw_status');
  const report = document.getElementById('rw_report');
  if (!from || !to) { status.textContent = PREF_I18N.rwFillBoth; return; }
  if (!dry && !confirm(PREF_I18N.rwConfirm.replace('{from}', from).replace('{to}', to))) return;
  status.textContent = dry ? PREF_I18N.rwSimulating : PREF_I18N.rwRewriting;
  report.style.display = 'none';
  const body = new URLSearchParams({from, to, _csrf: '<?= kp_csrf_token() ?>'});
  if (dry) body.set('dry', '1');
  fetch('/rewrite-base-url.php', {method:'POST', body})
    .then(r => r.json())
    .then(j => {
      if (j.error) { status.textContent = '❌ ' + j.error; return; }
      if (j.noop) { status.textContent = PREF_I18N.rwIdenticalNoop; return; }
      const changes = j.changes || {};
      const lines = Object.entries(changes).map(([k,v]) => `  ${k}: ${v}`).join('\n');
      status.textContent = dry
        ? PREF_I18N.rwSimResult.replace('{count}', j.total||0)
        : PREF_I18N.rwMigrationCompleted.replace('{count}', j.total||0);
      report.textContent = `${j.from}  →  ${j.to}\n\nCambios:\n${lines || '  ' + PREF_I18N.rwNone}`;
      report.style.display = 'block';
    })
    .catch(e => status.textContent = '❌ ' + e.message);
}

(function() {
  const tabs = Array.from(document.querySelectorAll('.kp-pref-tab'));
  const panels = Array.from(document.querySelectorAll('.kp-pref-panel'));
  const prefSelect = document.getElementById('kp-pref-select');
  const bar = document.getElementById('kp-unsaved-bar');
  const saveBtn = document.getElementById('kp-unsaved-save');
  const discardBtn = document.getElementById('kp-unsaved-discard');
  const dirtyForms = new Set();

  function activateTab(id, scrollTab) {
    const targetPanel = panels.find(p => p.dataset.panel === id) || panels[0];
    if (!targetPanel) return;
    const activeId = targetPanel.dataset.panel;

    tabs.forEach(t => {
      const isAct = t.dataset.tab === activeId;
      t.classList.toggle('active', isAct);
      t.setAttribute('aria-selected', isAct ? 'true' : 'false');
      if (isAct && scrollTab) {
        t.scrollIntoView({ behavior: 'smooth', inline: 'center', block: 'nearest' });
      }
    });
    panels.forEach(p => {
      p.classList.toggle('active', p.dataset.panel === activeId);
    });
    if (prefSelect && prefSelect.value !== activeId) {
      prefSelect.value = activeId;
    }
    if (window.location.hash !== '#' + activeId) {
      history.replaceState(null, '', '#' + activeId);
    }
  }

  function syncDirtyUI() {
    tabs.forEach(t => {
      const panel = panels.find(p => p.dataset.panel === t.dataset.tab);
      const hasDirty = panel && Array.from(dirtyForms).some(f => panel === f || panel.contains(f));
      t.classList.toggle('is-dirty', !!hasDirty);
    });
    if (bar) bar.classList.toggle('visible', dirtyForms.size > 0);
  }

  tabs.forEach(t => {
    t.addEventListener('click', function(e) {
      e.preventDefault();
      activateTab(this.dataset.tab, true);
    });
  });

  prefSelect?.addEventListener('change', function() {
    activateTab(this.value, false);
  });

  window.addEventListener('hashchange', function() {
    const h = window.location.hash.replace('#', '');
    if (h) activateTab(h, true);
  });

  document.querySelectorAll('.kp-pref-shell form[data-track-dirty="1"]').forEach(form => {
    const markDirty = () => { dirtyForms.add(form); syncDirtyUI(); };
    form.addEventListener('input', markDirty);
    form.addEventListener('change', markDirty);
  });

  discardBtn?.addEventListener('click', function() {
    dirtyForms.forEach(f => f.reset());
    dirtyForms.clear();
    if (logoCancel) logoCancel.style.display = 'none';
    syncDirtyUI();
  });

  saveBtn?.addEventListener('click', function() {
    const activePanel = panels.find(p => p.classList.contains('active'));
    let target = activePanel && Array.from(dirtyForms).find(f => activePanel === f || activePanel.contains(f));
    if (!target) target = Array.from(dirtyForms)[0];
    if (!target) return;
    if (typeof target.requestSubmit === 'function') target.requestSubmit();
    else target.submit();
  });

  const initial = window.location.hash.replace('#', '');
  if (initial && panels.some(p => p.dataset.panel === initial)) {
    activateTab(initial, false);
  }
})();
</script>
