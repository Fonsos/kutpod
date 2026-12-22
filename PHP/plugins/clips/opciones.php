<?php
declare(strict_types=1);

require_once __DIR__ . '/clips.php';

$pdo = function_exists('kp_db') ? kp_db() : $GLOBALS['pdo'];
clips_ensure_schema($pdo);

$notice = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $act = (string)($_POST['clip_action'] ?? '');
    $cid = (int)($_POST['id'] ?? 0);
    if ($cid > 0 && $act === 'delete') {
        $st = $pdo->prepare('SELECT audio_path FROM episode_clips WHERE id = ? LIMIT 1');
        $st->execute([$cid]);
        $path = (string)($st->fetchColumn() ?: '');
        if ($path !== '' && is_file($path)) {
            @unlink($path);
        }
        $pdo->prepare('DELETE FROM episode_clips WHERE id = ?')->execute([$cid]);
        $notice = "Clip #$cid eliminado correctamente.";
    } elseif ($cid > 0 && $act === 'edit') {
        $newTitle = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 100);
        if ($newTitle !== '') {
            $pdo->prepare('UPDATE episode_clips SET title = ? WHERE id = ?')->execute([$newTitle, $cid]);
            $notice = "Título del clip #$cid actualizado.";
        }
    }
}

$rows = $pdo->query('
    SELECT c.id, c.episode_id, c.title, c.start_sec, c.end_sec, c.duration_secs, c.audio_url, c.created_at,
           e.title AS ep_title
    FROM episode_clips c
    LEFT JOIN episodes e ON e.id = c.episode_id
    ORDER BY c.id DESC
')->fetchAll(PDO::FETCH_ASSOC);
?>
<div class="card" style="padding:20px">
  <h2 style="margin-top:0">Clips de Audio</h2>
  <p style="color:var(--text-3,#94a3b8);font-size:13px">Edita el título, reproduce, abre la página compartible o elimina los clips generados.</p>
  <?php if ($notice): ?>
    <div style="padding:10px 14px;margin-bottom:14px;border-radius:8px;background:rgba(16,185,129,0.15);color:#34d399;border:1px solid rgba(16,185,129,0.3)">
      <?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?>
    </div>
  <?php endif; ?>

  <?php if (empty($rows)): ?>
    <p style="color:var(--text-3,#64748b)">No hay clips creados todavía.</p>
  <?php else: ?>
    <table style="width:100%;border-collapse:collapse">
      <thead>
        <tr style="border-bottom:1px solid rgba(148,163,184,0.2);text-align:left">
          <th style="padding:8px">ID</th>
          <th style="padding:8px">Episodio</th>
          <th style="padding:8px">Título</th>
          <th style="padding:8px">Rango</th>
          <th style="padding:8px">Audio</th>
          <th style="padding:8px">Acciones</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr style="border-bottom:1px solid rgba(148,163,184,0.12)">
            <td style="padding:8px">#<?= (int)$r['id'] ?></td>
            <td style="padding:8px"><?= htmlspecialchars((string)($r['ep_title'] ?: ('Ep ' . (int)$r['episode_id'])), ENT_QUOTES, 'UTF-8') ?></td>
            <td style="padding:8px">
              <form method="POST" style="display:flex;gap:6px;align-items:center;margin:0">
                <?php if (function_exists('kp_csrf_field')) echo kp_csrf_field(); ?>
                <input type="hidden" name="clip_action" value="edit">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <input type="text" name="title" class="input" value="<?= htmlspecialchars((string)$r['title'], ENT_QUOTES, 'UTF-8') ?>" style="min-width:180px;padding:5px 8px;font-size:13px">
                <button type="submit" class="btn btn-ghost" style="padding:5px 9px;font-size:12px">Guardar</button>
              </form>
            </td>
            <td style="padding:8px;white-space:nowrap"><?= sprintf('%02d:%02d–%02d:%02d', intdiv((int)$r['start_sec'], 60), (int)$r['start_sec'] % 60, intdiv((int)$r['end_sec'], 60), (int)$r['end_sec'] % 60) ?> (<?= (int)$r['duration_secs'] ?>s)</td>
            <td style="padding:8px"><audio controls preload="none" src="<?= htmlspecialchars((string)$r['audio_url'], ENT_QUOTES, 'UTF-8') ?>" style="height:32px"></audio></td>
            <td style="padding:8px;white-space:nowrap">
              <a href="/clip/<?= (int)$r['id'] ?>" target="_blank" class="btn btn-ghost" style="padding:5px 9px;font-size:12px;text-decoration:none">Ver</a>
              <form method="POST" style="display:inline;margin:0" onsubmit="return confirm('¿Eliminar este clip permanentemente?');">
                <?php if (function_exists('kp_csrf_field')) echo kp_csrf_field(); ?>
                <input type="hidden" name="clip_action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                <button type="submit" style="background:#991b1b;color:#fff;border:0;border-radius:6px;padding:5px 9px;font-size:12px;cursor:pointer">Eliminar</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
