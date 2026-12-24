<?php
// pages/broadcast.php — configuración de redes sociales y plataformas de podcast
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/platforms.php';

$podcast_slug = $_GET['podcast'] ?? '';
$p = kp_find_podcast($podcast_slug);

if (!$p) {
    header('Location: /admin/podcasts');
    exit;
}

$pdo = kp_db();

// Load existing broadcast configuration
$broadcast_links = [];
if (!empty($p['broadcast_links'])) {
    $broadcast_links = json_decode($p['broadcast_links'], true) ?: [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $new_links = [];
    $raw_links = $_POST['links'] ?? [];
    
    foreach ($raw_links as $type => $slugs) {
        foreach ($slugs as $slug => $data) {
            $link = trim($data['link'] ?? '');
            $account_id = trim($data['account_id'] ?? '');
            $visible = isset($data['visible']) ? true : false;
            
            // Only save if either link or ID is provided, or if it was previously configured
            if ($link !== '' || $account_id !== '' || $visible) {
                $new_links[$slug] = [
                    'type' => $type,
                    'link' => $link,
                    'account_id' => $account_id,
                    'visible' => $visible
                ];
            }
        }
    }
    
    $json = json_encode($new_links);
    $pdo->prepare("UPDATE podcasts SET broadcast_links = ? WHERE slug = ?")->execute([$json, $p['id']]);
    
    setcookie('kp_flash', 'Enlaces de plataformas guardados', time() + 30, '/');
    header('Location: /admin/broadcast?podcast=' . urlencode($p['id']));
    exit;
}

$platformsData = \KutPod\KpPlatforms::DATA;

function get_platform_svg($type, $slug) {
    $path = __DIR__ . '/../public/assets/platforms/' . $type . '/' . $slug . '.svg';
    if (!file_exists($path)) {
        $path = __DIR__ . '/../public/assets/platforms/' . $type . '/default.svg';
    }
    if (file_exists($path)) {
        return file_get_contents($path);
    }
    return icon('link', 24); // Fallback to internal icon
}

?>

<div class="page-head">
    <div class="row" style="gap:16px;align-items:center">
        <a class="btn btn-ghost" href="/admin/podcast/<?= e($p['id']) ?>" style="padding:0;width:32px;height:32px;justify-content:center"><?= icon('arrowLeft',16) ?></a>
        <div>
            <h1 class="page-title">Broadcast</h1>
            <p class="page-sub"><?= __raw('bc_sub', 'Publica :title en plataformas y enlaza tus redes sociales.', ['title' => $p['title']]) ?></p>
        </div>
    </div>
    <div class="row" style="gap:8px;flex-wrap:wrap">
        <button type="submit" form="broadcast-form" class="btn btn-primary"><?= icon('check',13) ?> <?= __('save', 'Guardar') ?></button>
    </div>
</div>

<form method="POST" id="broadcast-form">
    <?= kp_csrf_field() ?>
    <?php
      $bcTabs = [
        'podcasting' => ['label' => __('bc_nav_podcasting', 'Podcasting'), 'title' => __('bc_section_podcasting', 'Directorios de Podcasts'), 'icon' => 'rss'],
        'social'     => ['label' => __('bc_nav_social', 'Redes Sociales'), 'title' => __('bc_section_social', 'Redes Sociales'), 'icon' => 'globe'],
        'funding'    => ['label' => __('bc_nav_funding', 'Financiamiento'), 'title' => __('bc_section_funding', 'Plataformas de Financiamiento'), 'icon' => 'star'],
      ];
    ?>
    <div class="kp-pref-shell" data-auto-tabs="1" style="margin-top:20px">
        <div class="kp-pref-tabs-wrap">
            <nav class="kp-pref-tabs" role="tablist">
                <?php foreach ($bcTabs as $type => $meta): ?>
                    <a href="#<?= $type ?>" class="kp-pref-tab <?= $type === 'podcasting' ? 'active' : '' ?>" data-tab="<?= $type ?>" role="tab"><?= icon($meta['icon'], 14) ?> <span><?= e($meta['label']) ?></span></a>
                <?php endforeach; ?>
            </nav>
            <div class="kp-pref-select-wrap">
                <select class="select kp-pref-select" aria-label="Broadcast">
                    <?php foreach ($bcTabs as $type => $meta): ?>
                        <option value="<?= $type ?>"><?= e($meta['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <?php foreach ($bcTabs as $type => $meta): $title = $meta['title']; ?>
            <section id="<?= $type ?>" class="card card-lg kp-pref-panel <?= $type === 'podcasting' ? 'active' : '' ?>" data-panel="<?= $type ?>" style="padding:0;overflow:hidden">
                <header class="section-head" style="padding:24px 24px 16px;border-bottom:1px solid var(--border);margin:0">
                    <h2 style="font-size:18px;font-weight:600"><?= $title ?></h2>
                </header>
                <div class="list" style="padding:12px">
                    <?php 
                    $platforms = $platformsData[$type] ?? [];
                    // Sort platforms alphabetically by label
                    uasort($platforms, function($a, $b) { return strcasecmp($a['label'], $b['label']); });
                    
                    foreach ($platforms as $slug => $plat): 
                        $cfg = $broadcast_links[$slug] ?? ['link'=>'', 'account_id'=>'', 'visible'=>false];
                        $hasData = ($cfg['link'] !== '' || $cfg['account_id'] !== '');
                    ?>
                    <div class="row" style="align-items:flex-start;padding:16px;border-bottom:1px solid var(--border-soft);gap:20px;background:<?= $hasData ? 'var(--surface-2)' : 'transparent' ?>;border-radius:12px;margin-bottom:8px">
                        <div style="flex:0 0 48px;height:48px;border-radius:12px;background:var(--surface);display:grid;place-items:center;color:var(--text);border:1px solid var(--border)">
                            <div style="width:24px;height:24px;font-size:24px;display:grid;place-items:center">
                                <?= get_platform_svg($type, $slug) ?>
                            </div>
                        </div>
                        <div style="flex:1;min-width:0">
                            <div class="row" style="justify-content:space-between;margin-bottom:12px">
                                <div>
                                    <div style="font-size:15px;font-weight:600"><?= e($plat['label']) ?></div>
                                    <div class="row" style="gap:12px;margin-top:4px;font-size:12px">
                                        <a href="<?= e($plat['home_url']) ?>" target="_blank" style="color:var(--text-3);text-decoration:none"><?= icon('externalLink',10) ?> <?= __('website', 'Website') ?></a>
                                        <?php if (!empty($plat['submit_url'])): ?>
                                        <a href="<?= e($plat['submit_url']) ?>" target="_blank" style="color:var(--accent);text-decoration:none"><?= icon('plus',10) ?> <?= __('register', 'Registrarse') ?></a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <label class="toggle-row" style="gap:10px">
                                    <span style="font-size:13px;color:var(--text-2);font-weight:500"><?= __('bc_show_on_web', 'Mostrar en web') ?></span>
                                    <label class="toggle">
                                        <input type="checkbox" name="links[<?= $type ?>][<?= $slug ?>][visible]" <?= $cfg['visible'] ? 'checked' : '' ?>>
                                        <span class="toggle-track"></span>
                                    </label>
                                </label>
                            </div>
                            <div class="grid-12" style="gap:16px">
                                <div class="field span-8">
                                    <label class="label"><?= __('url_link', 'URL / Enlace') ?></label>
                                    <input class="input" type="url" name="links[<?= $type ?>][<?= $slug ?>][link]" value="<?= e($cfg['link']) ?>" placeholder="<?= e($plat['home_url']) ?>...">
                                </div>
                                <div class="field span-4">
                                    <label class="label"><?= __('bc_account_id_optional', 'Account ID (Opcional)') ?></label>
                                    <input class="input" type="text" name="links[<?= $type ?>][<?= $slug ?>][account_id]" value="<?= e($cfg['account_id']) ?>" placeholder="<?= __('bc_account_placeholder', '@usuario o ID') ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <?php endforeach; ?>
        <div class="kp-unsaved-bar" role="status" aria-live="polite">
            <span class="kp-unsaved-text"><?= __('pref_unsaved_changes', 'Tienes cambios sin guardar') ?></span>
            <div class="kp-unsaved-actions">
                <button type="button" class="btn btn-ghost btn-sm" data-kp-discard><?= __('pref_discard', 'Descartar') ?></button>
                <button type="submit" form="broadcast-form" class="btn btn-primary btn-sm"><?= __('save', 'Guardar') ?></button>
            </div>
        </div>
    </div>
</form>
