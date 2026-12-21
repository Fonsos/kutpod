<?php
declare(strict_types=1);

require_once __DIR__ . '/voicemail.php';

if (function_exists('kp_db')) {
    $pdo = kp_db();
} elseif (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
    $pdo = $GLOBALS['pdo'];
} else {
    $dbFile = dirname(__DIR__, 2) . '/storage/kutpod.db';
    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
}
vm_ensure_schema($pdo);

$notice = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['vm_action'] ?? '') === 'save_prefs') {
    $vmTr = !empty($_POST['transcript_voicemail_enabled']) ? '1' : '0';
    $epTr = !empty($_POST['transcript_episodes_enabled']) ? '1' : '0';
    $setStmt = $pdo->prepare("INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v, updated_at = datetime('now')");
    $setStmt->execute(['transcript_voicemail_enabled', $vmTr]);
    $setStmt->execute(['transcript_episodes_enabled', $epTr]);
    $notice = 'Preferencias de transcripción guardadas.';
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['vm_action'] ?? '') === 'delete') {
    $delId = (int)($_POST['id'] ?? 0);
    if ($delId > 0) {
        $count = vm_delete_thread($pdo, $delId);
        $notice = "Hilo eliminado ($count mensaje(s) borrados con sus audios).";
    }
}

require_once dirname(__DIR__, 2) . '/includes/transcript.php';
kp_transcript_ensure_schema($pdo);
$vmTrEnabled = kp_transcript_setting($pdo, 'transcript_voicemail_enabled', '1') === '1';
$epTrEnabled = kp_transcript_setting($pdo, 'transcript_episodes_enabled', '1') === '1';

$rows = $pdo->query('SELECT id, episode_id, parent_id, author_name, audio_url, duration_secs, created_at FROM voicemail_messages ORDER BY episode_id DESC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="card" style="padding:20px;margin-bottom:16px">
  <h3 style="margin-top:0">Transcripción automática (Whisper)</h3>
  <p style="color:#94a3b8;font-size:13px;margin-top:4px">Activa o desactiva la transcripción automática con Whisper. Si activas los episodios, cada podcast tendrá su propia opción para habilitar o deshabilitar la transcripción.</p>
  <form method="POST" style="display:flex;flex-direction:column;gap:10px">
    <?php if (function_exists('kp_csrf_field')) echo kp_csrf_field(); ?>
    <input type="hidden" name="vm_action" value="save_prefs">
    <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
      <input type="checkbox" name="transcript_voicemail_enabled" value="1" <?= $vmTrEnabled ? 'checked' : '' ?>>
      <span>Transcribir notas de voz (Voicemail)</span>
    </label>
    <label style="display:flex;align-items:center;gap:8px;cursor:pointer">
      <input type="checkbox" name="transcript_episodes_enabled" value="1" <?= $epTrEnabled ? 'checked' : '' ?>>
      <span>Transcribir episodios de podcasts (configurable por podcast)</span>
    </label>
    <div>
      <button type="submit" class="btn btn-primary" style="padding:7px 14px;border-radius:6px;cursor:pointer">Guardar preferencias</button>
    </div>
  </form>
</div>
<div class="card" style="padding:20px">
  <h2 style="margin-top:0">Mensajes de Voz (Voicemail)</h2>
  <p style="color:#94a3b8;font-size:13px">Al eliminar un mensaje se borran automáticamente todas las respuestas de su hilo y sus archivos de audio.</p>
  <?php if ($notice): ?>
    <div style="padding:10px 14px;margin-bottom:14px;border-radius:8px;background:rgba(16,185,129,0.15);color:#34d399;border:1px solid rgba(16,185,129,0.3)">
      <?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <?php if (empty($rows)): ?>
    <p style="color:#64748b">No hay mensajes de voz todavía.</p>
  <?php else: ?>
    <table style="width:100%;border-collapse:collapse">
      <thead>
        <tr style="border-bottom:1px solid rgba(148,163,184,0.2);text-align:left">
          <th style="padding:8px">ID</th>
          <th style="padding:8px">Episodio</th>
          <th style="padding:8px">Hilo</th>
          <th style="padding:8px">Autor</th>
          <th style="padding:8px">Audio</th>
          <th style="padding:8px">Dur.</th>
          <th style="padding:8px"></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr style="border-bottom:1px solid rgba(148,163,184,0.12)">
            <td style="padding:8px">#<?= (int)$r['id'] ?></td>
            <td style="padding:8px">Ep <?= (int)$r['episode_id'] ?></td>
            <td style="padding:8px"><?= !empty($r['parent_id']) ? '↳ #' . (int)$r['parent_id'] : 'Raíz' ?></td>
            <td style="padding:8px"><?= htmlspecialchars((string)$r['author_name'], ENT_QUOTES, 'UTF-8') ?></td>
            <td style="padding:8px"><audio controls preload="none" src="<?= htmlspecialchars((string)$r['audio_url'], ENT_QUOTES, 'UTF-8') ?>" style="height:32px"></audio></td>
            <td style="padding:8px"><?= (int)$r['duration_secs'] ?>s</td>
            <td style="padding:8px">
              <form method="POST" style="margin:0" onsubmit="return confirm('¿Eliminar este mensaje y todas sus respuestas?');">
                <?php if (function_exists('kp_csrf_field')) echo kp_csrf_field(); ?>
                <input type="hidden" name="vm_action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button type="submit" style="background:#991b1b;color:#fff;border:0;border-radius:6px;padding:6px 10px;cursor:pointer">Eliminar hilo</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
