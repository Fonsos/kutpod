<?php
// ============================================================================
// pages/fediverse.php — Federación ActivityPub
// ============================================================================
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../data.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  if (isset($_POST['action']) && $_POST['action'] === 'block_domain') {
    $d = trim($_POST['domain'] ?? '');
    if ($d) {
      kp_q("INSERT INTO fediverse_blocks (domain, reason, kind) VALUES (?, '', 'manual') ON CONFLICT(domain) DO UPDATE SET reason=excluded.reason, kind=excluded.kind", [$d]);
      // Eliminar seguidores de este dominio y cancelar entregas pendientes
      kp_q("DELETE FROM ap_followers WHERE LOWER(inbox) LIKE ? OR LOWER(actor_url) LIKE ?", ["%://$d/%", "%://$d/%"]);
      kp_q("UPDATE ap_delivery SET status='failed', last_error='Dominio bloqueado' WHERE status='pending' AND LOWER(inbox) LIKE ?", ["%://$d/%"]);
    }
    header('Location: /admin/fediverse');
    exit;
  }
  if (isset($_POST['action']) && $_POST['action'] === 'delete_follower') {
    $fid = (int)($_POST['follower_id'] ?? 0);
    if ($fid > 0) {
      $f = kp_one("SELECT podcast_id, inbox, actor_url FROM ap_followers WHERE id = ?", [$fid]);
      if ($f) {
        if (!empty($f['inbox'])) {
          require_once __DIR__ . '/../activitypub.php';
          kp_ap_remove_follower_by_inbox($f['inbox'], "Eliminado manualmente desde panel fediverso", (int)($f['podcast_id'] ?? 0) ?: null);
        } else {
          kp_q("DELETE FROM ap_followers WHERE id = ?", [$fid]);
        }
      }
    }
    header('Location: /admin/fediverse');
    exit;
  }
  if (isset($_POST['action']) && $_POST['action'] === 'clean_dead_followers') {
    require_once __DIR__ . '/../activitypub.php';
    $deadInboxes = kp_q("SELECT DISTINCT inbox FROM ap_delivery WHERE status = 'failed' OR attempts >= 3");
    $purged = 0;
    foreach ($deadInboxes as $row) {
      if (!empty($row['inbox'])) {
        kp_ap_remove_follower_by_inbox($row['inbox'], "Limpieza manual de seguidores con errores");
        $purged++;
      }
    }
    kp_alert('system', 'Limpieza completada', "Se han purgado $purged seguidores con errores o inaccesibles.", '');
    header('Location: /admin/fediverse?purged_followers=' . (int)$purged);
    exit;
  }
  if (isset($_POST['action']) && $_POST['action'] === 'unblock_domain') {
    $d = $_POST['domain'] ?? '';
    if ($d) {
      kp_q("DELETE FROM fediverse_blocks WHERE domain = ?", [$d]);
    }
    header('Location: /admin/fediverse');
    exit;
  }
  if (isset($_POST['action']) && $_POST['action'] === 'refederate') {
    $epId = (int)($_POST['episode_id'] ?? 0);
    if ($epId > 0 && kp_plugin_is_active('fediverse')) {
      require_once __DIR__ . '/../activitypub.php';
      try {
        kp_ap_publish_episode($epId, true);
        kp_alert('system', 'Re-envío solicitado', 'El episodio se ha encolado para re-envío al Fediverso.', '');
        header('Location: /admin/fediverse?refederated=1');
        exit;
      } catch (Throwable $e) {
        kp_alert('system', 'Error al re-enviar', $e->getMessage(), '');
      }
    }
  }
  if (isset($_POST['action']) && $_POST['action'] === 'defederate') {
    $epId = (int)($_POST['episode_id'] ?? 0);
    if ($epId > 0 && kp_plugin_is_active('fediverse')) {
      require_once __DIR__ . '/../activitypub.php';
      try {
        kp_ap_delete_episode($epId);
        kp_alert('system', 'Eliminación solicitada', 'El post de este episodio en el Fediverso se ha encolado para eliminación.', '');
        header('Location: /admin/fediverse?defederated=1');
        exit;
      } catch (Throwable $e) {
        kp_alert('system', 'Error al eliminar del Fediverso', $e->getMessage(), '');
      }
    }
  }
  if (isset($_POST['action']) && $_POST['action'] === 'clean_likes') {
    require_once __DIR__ . '/../activitypub.php';
    $cleaned = kp_ap_cleanup_likes();
    kp_alert('system', 'Limpieza completada', "Se han limpiado $cleaned likes erróneos o duplicados del Fediverso.", '');
    header('Location: /admin/fediverse?cleaned=' . (int)$cleaned);
    exit;
  }
}

$podcasts = kp_podcasts();
$domain   = kp_instance()['domain'];

// Lectura real · si las tablas no existen / están vacías → empty state.
$followers = []; $blocked_domains = []; $blocked_users = []; $recent_episodes = [];
$total_followers = 0; $total_notes = 0; $total_boosts = 0;
try {
  $followers       = kp_q("SELECT f.id, f.handle, f.handle as name, f.actor_url, f.inbox, p.title as podcast_title, '#6b7280' as color, f.followed_at as since, 'Siguiendo a ' || p.title as action FROM ap_followers f JOIN podcasts p ON p.id = f.podcast_id ORDER BY f.followed_at DESC LIMIT 50") ?: [];
  $followers_by_podcast = [];
  foreach (kp_q("SELECT id, podcast_id, handle, actor_url, inbox, followed_at FROM ap_followers ORDER BY followed_at DESC") ?: [] as $fr) {
    $followers_by_podcast[(int)$fr['podcast_id']][] = $fr;
  }
  $blocked_domains = kp_q("SELECT domain, kind, created_at as since, reason FROM fediverse_blocks ORDER BY created_at DESC") ?: [];
  $total_followers = (int)(kp_one("SELECT count(*) c FROM ap_followers")['c'] ?? 0);
  $total_notes     = (int)(kp_one("SELECT count(*) c FROM ap_outbox WHERE type = 'Create'")['c'] ?? 0);
  $total_boosts    = 0; // Not implemented yet
  $recent_episodes = kp_q("SELECT e.*, e.season as s, e.number as n, p.title as podcast_title, p.color as podcast_color, p.cover as podcast_cover, SUBSTR(p.title, 1, 1) as podcast_initial, p.federate, COALESCE(e.published_at, e.publish_at, e.created_at) as display_date FROM episodes e JOIN podcasts p ON p.id = e.podcast_id WHERE p.federate = 1 AND e.status = 'published' ORDER BY COALESCE(e.published_at, e.publish_at, e.created_at) DESC LIMIT 10") ?: [];
} catch (Throwable $e) {}
?>
<?php if (isset($_GET['refederated']) && $_GET['refederated'] === '1'): ?>
  <div class="alert success" style="margin-bottom:var(--gap);display:flex;align-items:center;gap:8px;padding:12px;background:#10b98122;color:#10b981;border-radius:8px;border:1px solid #10b98144;font-size:14px">
    <?= icon('check', 16) ?> <?= __('fedi_refederate_success', 'El episodio se ha encolado para re-envío al Fediverso.') ?>
  </div>
<?php endif; ?>
<?php if (isset($_GET['defederated']) && $_GET['defederated'] === '1'): ?>
  <div class="alert success" style="margin-bottom:var(--gap);display:flex;align-items:center;gap:8px;padding:12px;background:#10b98122;color:#10b981;border-radius:8px;border:1px solid #10b98144;font-size:14px">
    <?= icon('check', 16) ?> <?= __('fedi_defederate_success', 'El post de este episodio en el Fediverso se ha encolado para eliminación.') ?>
  </div>
<?php endif; ?>
<?php if (isset($_GET['cleaned'])): ?>
  <div class="alert success" style="margin-bottom:var(--gap);display:flex;align-items:center;gap:8px;padding:12px;background:#10b98122;color:#10b981;border-radius:8px;border:1px solid #10b98144;font-size:14px">
    <?= icon('check', 16) ?> <?= __('fedi_clean_likes_success', 'Se han depurado los likes del Fediverso (:count eliminados/corregidos).', ['count' => (int)$_GET['cleaned']]) ?>
  </div>
<?php endif; ?>
<?php if (isset($_GET['purged_followers'])): ?>
  <div class="alert success" style="margin-bottom:var(--gap);display:flex;align-items:center;gap:8px;padding:12px;background:#10b98122;color:#10b981;border-radius:8px;border:1px solid #10b98144;font-size:14px">
    <?= icon('check', 16) ?> <?= __raw('queue_purged_count', 'Se han eliminado <strong>:count</strong> seguidores inaccesibles o con errores.', ['count' => (int)$_GET['purged_followers']]) ?>
  </div>
<?php endif; ?>

<div class="page-head">
  <div>
    <h1 class="page-title"><?= __('fedi_title', 'Fediverso') ?></h1>
    <p class="page-sub"><?= __('fedi_sub', 'Federación ActivityPub · cada podcast es una cuenta citable desde Mastodon · cada episodio una nota') ?></p>
  </div>
  <div class="row" style="gap:8px">
    <form method="POST" style="margin:0;padding:0;display:inline-block" onsubmit="return confirm('<?= e(__('fedi_confirm_clean_followers', '¿Deseas eliminar de la lista a todos los seguidores con entregas fallidas o inaccesibles?')) ?>')">
      <?= kp_csrf_field() ?>
      <input type="hidden" name="action" value="clean_dead_followers">
      <button type="submit" class="btn" style="display:inline-flex;align-items:center;gap:6px">
        <?= icon('userMinus', 13) ?> <?= __('fedi_clean_followers_btn', 'Depurar seguidores caídos') ?>
      </button>
    </form>
    <form method="POST" style="margin:0;padding:0;display:inline-block" onsubmit="return confirm('<?= e(__('fedi_confirm_clean_likes', '¿Deseas analizar y depurar likes duplicados o asignados erróneamente en los episodios?')) ?>')">
      <?= kp_csrf_field() ?>
      <input type="hidden" name="action" value="clean_likes">
      <button type="submit" class="btn" style="display:inline-flex;align-items:center;gap:6px">
        <?= icon('sparkles', 13) ?> <?= __('fedi_clean_likes_btn', 'Depurar likes') ?>
      </button>
    </form>
    <a class="btn btn-primary" href="<?= admin_url('preferences') ?>"><?= icon('settings',13) ?> <?= __('fedi_configure_instance', 'Configurar instancia') ?></a>
  </div>
</div>

<div class="stat-grid">
  <?= stat_card(__('fedi_federated_accounts', 'Cuentas federadas'), (string)count($podcasts), '', ['sub'=>__('fedi_one_per_podcast', 'Una por podcast')]) ?>
  <?= stat_card(__('fedi_total_followers', 'Seguidores totales'), number_format($total_followers), '', ['sub'=>'ActivityPub']) ?>
  <?= stat_card(__('fedi_published_notes', 'Notas publicadas'), number_format($total_notes), '', ['sub'=>__('fedi_federated_episodes', 'Episodios federados')]) ?>
  <?= stat_card(__('fedi_blocked_domains', 'Dominios bloqueados'), (string)count($blocked_domains), '', ['sub'=>__('fedi_local_list', 'Lista local')]) ?>
</div>

<div class="card card-lg" style="padding:28px;margin-top:24px">
  <div class="card-head">
    <div>
      <div class="card-title"><?= __('fedi_federated_accounts', 'Cuentas federadas') ?></div>
      <div class="page-sub" style="margin-top:4px;font-size:12.5px"><?= __('fedi_accounts_desc', 'Una cuenta ActivityPub por podcast · citables desde cualquier instancia Mastodon') ?></div>
    </div>
    <a class="btn" href="https://docs.joinmastodon.org/spec/activitypub/" target="_blank" rel="noopener"><?= icon('file',13) ?> Spec ActivityPub</a>
  </div>
  <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:14px;margin-top:18px">
    <?php if (!$podcasts): ?>
      <div class="page-sub" style="padding:40px;text-align:center;grid-column:1/-1"><?= __('fedi_no_podcasts_yet', 'Aún no hay podcasts.') ?> <a class="pub-link" href="/admin/new-podcast"><?= __('fedi_create_first_podcast', 'Crea el primero →') ?></a></div>
    <?php endif; foreach ($podcasts as $p): $eps = (int)($p['episodes'] ?? 0);
      // Conteos reales por podcast (si las tablas existen)
      $f_count = 0; $n_count = $eps; $b_count = 0;
      try {
        $f_count = (int)(kp_one("SELECT count(*) c FROM ap_followers WHERE podcast_id = ?", [$p['db_id']])['c'] ?? 0);
        $b_count = 0; // Boosts not implemented yet
      } catch (Throwable $e) {}
    ?>
      <div style="padding:16px;border:1px solid var(--border);border-radius:12px">
        <div class="row" style="gap:12px;align-items:center">
          <?php if (!empty($p['cover'])): ?>
            <img src="<?= e($p['cover']) ?>" style="width:44px;height:44px;border-radius:10px;object-fit:cover;flex-shrink:0" alt="">
          <?php else: ?>
            <div style="width:44px;height:44px;border-radius:10px;background:linear-gradient(135deg,<?= e($p['color']) ?>,<?= e($p['color']) ?>99);color:white;font-weight:700;font-size:16px;display:grid;place-items:center;flex-shrink:0"><?= e($p['initial']) ?></div>
          <?php endif; ?>
          <div style="flex:1;min-width:0">
            <div style="font-weight:500;font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($p['title']) ?></div>
            <div style="font-size:12px;color:var(--text-3);font-family:ui-monospace,monospace;margin-top:2px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">@<?= e($p['id']) ?>@<?= e($domain) ?></div>
          </div>
          <span class="tag" style="background:#10b98122;color:#10b981;font-size:11px;flex-shrink:0"><?= __('active', 'activa') ?></span>
        </div>
        <div class="row" style="gap:22px;margin-top:14px;padding-top:14px;border-top:1px solid var(--border);font-size:12.5px;align-items:center">
          <div role="button" tabindex="0" onclick="openPodcastFollowersModal(<?= (int)$p['db_id'] ?>, <?= htmlspecialchars(json_encode($p['title']), ENT_QUOTES, 'UTF-8') ?>)" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openPodcastFollowersModal(<?= (int)$p['db_id'] ?>, <?= htmlspecialchars(json_encode($p['title']), ENT_QUOTES, 'UTF-8') ?>);}" style="cursor:pointer;padding:4px 8px;margin:-4px -8px;border-radius:8px;transition:background 0.15s" onmouseover="this.style.background='var(--surface-2)'" onmouseout="this.style.background='transparent'" title="<?= e(__('fedi_view_followers', 'Ver seguidores de este podcast')) ?>">
            <div style="color:var(--text-3);font-size:10.5px;text-transform:uppercase;letter-spacing:0.06em;font-weight:600;display:flex;align-items:center;gap:4px">
              <?= __('followers', 'Seguidores') ?> <span style="color:var(--accent);font-size:10px">↗</span>
            </div>
            <div class="tabular" style="font-weight:600;margin-top:3px;font-size:14px;color:var(--accent)"><?= number_format($f_count) ?></div>
          </div>
          <div>
            <div style="color:var(--text-3);font-size:10.5px;text-transform:uppercase;letter-spacing:0.06em;font-weight:600"><?= __('notes', 'Notas') ?></div>
            <div class="tabular" style="font-weight:600;margin-top:3px;font-size:14px"><?= $n_count ?></div>
          </div>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
  <div style="margin-top:18px;padding:14px;background:var(--surface-2);border-radius:10px;font-size:12.5px;color:var(--text-2)">
    <?= icon('globe',14) ?> <?= __('fedi_public_url', 'URL pública:') ?> <code><?= e($domain) ?>/@&lt;podcast&gt;</code> · <?= __('fedi_webfinger_hint', 'perfil WebFinger válido en <code>/.well-known/webfinger</code>') ?>
  </div>
</div>

<div class="card card-lg" style="padding:0;margin-top:24px">
  <div class="card-head" style="padding:20px 24px">
    <div class="card-title"><?= __('fedi_recent_episodes', 'Últimos episodios federados') ?></div>
  </div>
  <div class="list">
    <div style="overflow-x:auto;">
      <div style="min-width: 600px;">
        <?php if (!$recent_episodes): ?>
          <div class="page-sub" style="padding:40px;text-align:center"><?= __('fedi_no_episodes', 'No hay episodios federados.') ?></div>
        <?php endif; foreach ($recent_episodes as $ep): ?>
          <div style="display:grid;grid-template-columns:44px 1.6fr 1fr 190px;gap:18px;padding:14px 24px;align-items:center;border-bottom:1px solid var(--border);font-size:13.5px">
            <?php
              $cover = $ep['cover'] ?: ($ep['podcast_cover'] ?? '');
              $pColor = $ep['podcast_color'] ?: 'var(--accent)';
              $pInitial = $ep['podcast_initial'] ?: strtoupper(substr($ep['podcast_title'] ?? '?', 0, 1));
              if ($cover) {
                echo '<img src="'.e($cover).'" style="width:36px;height:36px;border-radius:8px;object-fit:cover" alt="">';
              } else {
                echo '<div style="width:36px;height:36px;border-radius:8px;background:linear-gradient(135deg,'.e($pColor).','.e($pColor).'99);color:white;font-weight:700;display:grid;place-items:center">'.e($pInitial).'</div>';
              }
            ?>
            <div style="min-width:0">
              <div style="font-weight:500;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($ep['title']) ?></div>
              <?php
                $epDate = $ep['display_date'] ?? ($ep['published_at'] ?: ($ep['publish_at'] ?: ($ep['created_at'] ?? '')));
                $epTime = !empty($epDate) ? kp_relative_time(is_numeric($epDate) ? (int)$epDate : strtotime($epDate)) : '—';
              ?>
              <div style="font-size:12px;color:var(--text-3);margin-top:2px">S<?= (int)($ep['season'] ?? $ep['s'] ?? 0) ?> · E<?= (int)($ep['number'] ?? $ep['n'] ?? 0) ?> · <?= e($epTime) ?></div>
            </div>
            <div style="font-size:13px;color:var(--text-2);overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e($ep['podcast_title']) ?></div>
            <div style="text-align:right">
              <form method="POST" style="margin:0;padding:0;display:inline-block" onsubmit="return confirm('<?= e(__('fedi_confirm_refederate', '¿Estás seguro de que quieres volver a enviar este episodio al Fediverso?')) ?>')">
                <?= kp_csrf_field() ?>
                <input type="hidden" name="action" value="refederate">
                <input type="hidden" name="episode_id" value="<?= (int)$ep['id'] ?>">
                <button type="submit" class="btn" style="padding:4px 8px;font-size:12px;display:inline-flex;align-items:center;gap:4px;color:var(--accent);border-color:var(--accent)"><?= icon('globe',12) ?> <?= __('fedi_btn_resend', 'Re-enviar') ?></button>
              </form>
              <form method="POST" style="margin:0;padding:0;display:inline-block" onsubmit="return confirm('<?= e(__('fedi_confirm_defederate', '¿Estás seguro de que deseas eliminar este post del Fediverso? Esto enviará una actividad Delete a tus seguidores.')) ?>')">
                <?= kp_csrf_field() ?>
                <input type="hidden" name="action" value="defederate">
                <input type="hidden" name="episode_id" value="<?= (int)$ep['id'] ?>">
                <button type="submit" class="btn" style="padding:4px 8px;font-size:12px;display:inline-flex;align-items:center;gap:4px;color:#ef4444;border-color:#ef4444;margin-left:6px"><?= icon('trash',12) ?> <?= __('delete', 'Eliminar') ?></button>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<div class="card card-lg" style="padding:0;margin-top:24px">
  <div class="card-head" style="padding:20px 24px">
    <div class="card-title"><?= __('fedi_recent_activity', 'Actividad reciente') ?></div>
  </div>
  <div class="list">
    <div style="overflow-x:auto;">
      <div style="min-width: 600px;">
        <?php if (!$followers): ?>
      <div class="page-sub" style="padding:40px;text-align:center"><?= __('fedi_no_activity', 'Sin actividad federada todavía. Cuando alguien siga uno de tus podcasts desde Mastodon, aparecerá aquí.') ?></div>
    <?php endif; foreach ($followers as $f): ?>
      <div style="display:grid;grid-template-columns:44px 1fr 1fr 200px 40px;gap:18px;padding:14px 24px;align-items:center;border-bottom:1px solid var(--border);font-size:13.5px">
        <div style="width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg,<?= e($f['color']) ?>,<?= e($f['color']) ?>99);color:white;font-weight:700;display:grid;place-items:center"><?= e(strtoupper(substr($f['name']?:'?',0,1))) ?></div>
        <div>
          <div style="font-weight:500"><?= e($f['name']) ?></div>
          <div style="font-size:12px;color:var(--text-3);font-family:ui-monospace,monospace;margin-top:2px"><?= e($f['handle']) ?></div>
        </div>
        <div style="font-size:12.5px;color:var(--text-2)"><?= e($f['action']) ?></div>
        <div style="font-size:12px;color:var(--text-3)"><?= e($f['since']) ?></div>
        <div style="text-align:right">
          <form method="POST" style="margin:0;display:inline" onsubmit="return confirm('<?= e(__('fedi_confirm_delete_follower', '¿Deseas eliminar a este seguidor de la federación?')) ?>')">
            <?= kp_csrf_field() ?>
            <input type="hidden" name="action" value="delete_follower">
            <input type="hidden" name="follower_id" value="<?= (int)($f['id'] ?? 0) ?>">
            <button type="submit" class="btn btn-ghost" title="<?= __('delete', 'Eliminar') ?>" style="color:#ef4444;padding:4px">
              <?= icon('trash', 14) ?>
            </button>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<div class="grid-12" style="gap:24px;margin-top:24px">
  <div class="card card-lg span-12" style="padding:28px">
    <div class="card-head">
      <div class="card-title"><?= __('fedi_blocked_domains', 'Dominios bloqueados') ?></div>
      <form method="POST" id="form-block-domain" style="display:none;">
        <?= kp_csrf_field() ?>
        <input type="hidden" name="action" value="block_domain">
        <input type="hidden" name="domain" id="block-domain-input">
      </form>
      <button class="btn" type="button" onclick="let d = prompt('<?= e(__('fedi_prompt_block_domain', 'Introduce el dominio a bloquear (ej. mastodon.social):')) ?>'); if(d){ document.getElementById('block-domain-input').value=d; document.getElementById('form-block-domain').submit(); }"><?= icon('plus',13) ?> <?= __('add', 'Añadir') ?></button>
    </div>
    <div class="list" style="margin-top:14px">
      <div style="overflow-x:auto;">
        <div style="min-width: 400px;">
          <?php if (!$blocked_domains): ?><div class="page-sub" style="padding:20px 4px"><?= __('fedi_no_blocked_domains', 'Sin dominios bloqueados.') ?></div><?php endif; ?>
      <?php foreach ($blocked_domains as $d): $auto = ($d['kind'] ?? '')==='Auto'; ?>
        <div style="display:grid;grid-template-columns:1fr 90px 110px 1fr 40px;gap:14px;padding:12px 4px;align-items:center;border-bottom:1px solid var(--border);font-size:13px">
          <div style="font-family:ui-monospace,monospace;font-weight:500"><?= e($d['domain']) ?></div>
          <div><span class="tag" style="background:<?= $auto?'#f59e0b22':'var(--surface-2)' ?>;color:<?= $auto?'#f59e0b':'var(--text-3)' ?>;font-size:11px"><?= e($d['kind']) ?></span></div>
          <div style="color:var(--text-3);font-size:12px"><?= e($d['since']) ?></div>
          <div style="color:var(--text-3);font-size:12.5px"><?= e($d['reason']) ?></div>
          <form method="POST" style="margin:0;padding:0">
            <?= kp_csrf_field() ?>
            <input type="hidden" name="action" value="unblock_domain">
            <input type="hidden" name="domain" value="<?= e($d['domain']) ?>">
            <button class="kebab" type="submit" title="<?= __('fedi_unblock', 'Desbloquear') ?>" style="color:var(--text-3)" onclick="return confirm('<?= e(__('fedi_confirm_unblock', '¿Desbloquear :domain?')) ?>'.replace(':domain', '<?= e($d['domain']) ?>'))"><?= icon('trash',14) ?></button>
          </form>
        </div>
        <?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</div>



<div id="kp-podcast-followers-modal" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.65);backdrop-filter:blur(4px);align-items:center;justify-content:center;padding:20px" onclick="if(event.target===this) closePodcastFollowersModal()">
  <div class="card card-lg" style="width:100%;max-width:680px;max-height:82vh;display:flex;flex-direction:column;padding:0;overflow:hidden">
    <div class="card-head" style="padding:18px 24px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:12px">
      <div>
        <div class="card-title" id="kp-followers-modal-title"><?= __('followers', 'Seguidores') ?></div>
        <div class="page-sub" id="kp-followers-modal-count" style="font-size:12.5px;margin-top:2px"></div>
      </div>
      <button type="button" class="btn" onclick="closePodcastFollowersModal()"><?= __('close', 'Cerrar') ?></button>
    </div>
    <div style="padding:12px 24px;border-bottom:1px solid var(--border)">
      <input type="text" id="kp-followers-modal-search" class="input" placeholder="<?= e(__('fedi_search_follower', 'Buscar por usuario o instancia...')) ?>" oninput="filterPodcastFollowersModal()" style="width:100%">
    </div>
    <div id="kp-followers-modal-list" style="overflow-y:auto;flex:1;padding:6px 0"></div>
  </div>
</div>

<form method="POST" id="kp-modal-delete-follower-form" style="display:none">
  <?= kp_csrf_field() ?>
  <input type="hidden" name="action" value="delete_follower">
  <input type="hidden" name="follower_id" id="kp-modal-delete-follower-id">
</form>

<script>
const KP_FOLLOWERS_BY_PODCAST = <?= json_encode($followers_by_podcast ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
let kpCurrentFollowersList = [];

function openPodcastFollowersModal(podcastId, podcastTitle) {
  kpCurrentFollowersList = KP_FOLLOWERS_BY_PODCAST[String(podcastId)] || KP_FOLLOWERS_BY_PODCAST[podcastId] || [];
  document.getElementById('kp-followers-modal-title').textContent = podcastTitle + ' · <?= e(__('followers', 'Seguidores')) ?>';
  document.getElementById('kp-followers-modal-search').value = '';
  renderPodcastFollowersModal(kpCurrentFollowersList);
  const modal = document.getElementById('kp-podcast-followers-modal');
  modal.style.display = 'flex';
}

function closePodcastFollowersModal() {
  document.getElementById('kp-podcast-followers-modal').style.display = 'none';
}

function filterPodcastFollowersModal() {
  const q = (document.getElementById('kp-followers-modal-search').value || '').toLowerCase().trim();
  if (!q) {
    renderPodcastFollowersModal(kpCurrentFollowersList);
    return;
  }
  const filtered = kpCurrentFollowersList.filter(f =>
    (f.handle || '').toLowerCase().includes(q) ||
    (f.actor_url || '').toLowerCase().includes(q) ||
    (f.inbox || '').toLowerCase().includes(q)
  );
  renderPodcastFollowersModal(filtered);
}

function renderPodcastFollowersModal(rows) {
  const countEl = document.getElementById('kp-followers-modal-count');
  const listEl = document.getElementById('kp-followers-modal-list');
  countEl.textContent = rows.length + ' <?= e(strtolower(__('followers', 'seguidores'))) ?>';

  if (!rows.length) {
    listEl.innerHTML = '<div class="page-sub" style="padding:36px;text-align:center"><?= e(__('fedi_no_followers', 'Sin seguidores registrados.')) ?></div>';
    return;
  }

  listEl.innerHTML = rows.map(f => {
    let label = (f.handle && f.handle.trim() && f.handle.trim() !== '?') ? f.handle.trim() : '';
    if (!label && f.actor_url) {
      try {
        const u = new URL(f.actor_url);
        const seg = u.pathname.replace(/\/+$/, '').split('/').pop() || '';
        label = seg ? `@${seg}@${u.host}` : f.actor_url;
      } catch (e) {
        label = f.actor_url;
      }
    }
    if (!label) label = '?';
    const initial = label.replace(/^@/, '').charAt(0).toUpperCase() || '?';
    const actorUrl = f.actor_url || '#';
    const inbox = f.inbox || '';
    const date = f.followed_at || '';
    return `
      <div style="display:flex;align-items:center;gap:12px;padding:12px 24px;border-bottom:1px solid var(--border);font-size:13px">
        <div style="width:32px;height:32px;border-radius:50%;background:var(--surface-2);color:var(--text-1);font-weight:600;display:grid;place-items:center;flex-shrink:0">${escapeHtmlKp(initial)}</div>
        <div style="flex:1;min-width:0">
          <div style="font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">
            <a href="${escapeHtmlKp(actorUrl)}" target="_blank" rel="noopener" style="color:inherit;text-decoration:none">${escapeHtmlKp(label)}</a>
          </div>
          <div style="font-size:11.5px;color:var(--text-3);font-family:ui-monospace,monospace;overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${escapeHtmlKp(inbox || actorUrl)}</div>
        </div>
        <div style="font-size:12px;color:var(--text-3);white-space:nowrap">${escapeHtmlKp(date)}</div>
        <button type="button" class="kebab" title="<?= e(__('delete', 'Eliminar')) ?>" style="color:var(--text-3)" onclick="if(confirm('<?= e(__('fedi_confirm_remove_follower', '¿Eliminar este seguidor?')) ?>')){ document.getElementById('kp-modal-delete-follower-id').value='${Number(f.id)}'; document.getElementById('kp-modal-delete-follower-form').submit(); }">✕</button>
      </div>
    `;
  }).join('');
}

function escapeHtmlKp(str) {
  return String(str).replace(/[&<>"']/g, s => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[s]));
}
</script>
