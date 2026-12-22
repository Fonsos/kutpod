<?php
declare(strict_types=1);

function clips_ensure_schema(PDO $pdo): void {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $pk = $driver === 'pgsql' ? 'BIGSERIAL PRIMARY KEY'
        : ($driver === 'mysql' ? 'BIGINT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT');

    $pdo->exec("CREATE TABLE IF NOT EXISTS episode_clips (
        id $pk,
        episode_id INTEGER NOT NULL,
        title TEXT NOT NULL DEFAULT '',
        start_sec INTEGER NOT NULL DEFAULT 0,
        end_sec INTEGER NOT NULL DEFAULT 30,
        duration_secs INTEGER NOT NULL DEFAULT 0,
        audio_url TEXT NOT NULL DEFAULT '',
        audio_path TEXT NOT NULL DEFAULT '',
        created_at TEXT NOT NULL DEFAULT ''
    )");
}

function clips_list(PDO $pdo, int $episodeId): array {
    clips_ensure_schema($pdo);
    $st = $pdo->prepare('SELECT id, episode_id, title, start_sec, end_sec, duration_secs, audio_url, created_at FROM episode_clips WHERE episode_id = ? ORDER BY id DESC');
    $st->execute([$episodeId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function clips_render_widget(int $episodeId, bool $isAdmin = false): string {
    if ($episodeId <= 0) {
        return '';
    }
    $lang = function_exists('kp_detect_lang') ? kp_detect_lang() : 'es';
    $isEn = ($lang === 'en');
    $t = [
        'title'      => $isEn ? 'Audio clips' : 'Clips de audio',
        'sub'        => $isEn ? 'Create a short clip (max 90s) to share on social media' : 'Crea un fragmento corto (máx. 90s) para compartir en redes',
        'clip_title' => $isEn ? 'Clip title (optional)' : 'Título del clip (opcional)',
        'start'      => $isEn ? 'Start (mm:ss)' : 'Inicio (mm:ss)',
        'end'        => $isEn ? 'End (mm:ss)' : 'Fin (mm:ss)',
        'use_pos'    => $isEn ? 'Use current position' : 'Usar posición actual',
        'create'     => $isEn ? 'Create clip' : 'Crear clip',
        'creating'   => $isEn ? 'Generating MP3 clip...' : 'Generando clip MP3...',
        'created'    => $isEn ? 'Clip created!' : '¡Clip creado!',
        'copy'       => $isEn ? 'Copy link' : 'Copiar enlace',
        'copied'     => $isEn ? 'Copied!' : '¡Copiado!',
        'open'       => $isEn ? 'Open' : 'Abrir',
        'delete'     => $isEn ? 'Delete' : 'Eliminar',
        'empty'      => $isEn ? 'No clips yet for this episode.' : 'Aún no hay clips para este episodio.',
    ];
    $tJson = json_encode($t, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    ob_start();
    ?>
    <section class="kp-clips-section" id="kp-clips" data-episode-id="<?= (int)$episodeId ?>" data-admin="<?= $isAdmin ? '1' : '0' ?>" data-i18n="<?= htmlspecialchars($tJson, ENT_QUOTES, 'UTF-8') ?>">
      <div class="kp-clips-head">
        <strong style="color:var(--pub-text,#14131a);font-size:15px">✂️ <?= htmlspecialchars($t['title'], ENT_QUOTES, 'UTF-8') ?></strong>
        <span style="font-size:12.5px;color:var(--pub-muted,#7b7984)"><?= htmlspecialchars($t['sub'], ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <div class="kp-clips-card">
        <input type="text" id="kp-clip-title" class="kp-vm-input" maxlength="100" placeholder="<?= htmlspecialchars($t['clip_title'], ENT_QUOTES, 'UTF-8') ?>">
        <div class="kp-clips-row">
          <label class="kp-clips-field">
            <span><?= htmlspecialchars($t['start'], ENT_QUOTES, 'UTF-8') ?></span>
            <input type="text" id="kp-clip-start" class="kp-vm-input" value="00:00" placeholder="00:00">
          </label>
          <label class="kp-clips-field">
            <span><?= htmlspecialchars($t['end'], ENT_QUOTES, 'UTF-8') ?></span>
            <input type="text" id="kp-clip-end" class="kp-vm-input" value="00:30" placeholder="00:30">
          </label>
          <button type="button" id="kp-clip-now" class="kp-vm-btn kp-vm-btn-secondary"><?= htmlspecialchars($t['use_pos'], ENT_QUOTES, 'UTF-8') ?></button>
          <button type="button" id="kp-clip-create" class="kp-vm-btn kp-vm-btn-send"><?= htmlspecialchars($t['create'], ENT_QUOTES, 'UTF-8') ?></button>
        </div>
        <div id="kp-clip-status" class="kp-vm-status"></div>
      </div>
      <div id="kp-clip-list" class="kp-vm-list"></div>
    </section>
    <style>
      .kp-clips-section { margin-top: 28px; padding-top: 22px; border-top: 1px solid var(--pub-border, #e5e7eb); }
      .kp-clips-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 6px 12px; margin-bottom: 12px; }
      .kp-clips-card { background: var(--pub-surface, #fff); border: 1px solid var(--pub-border, #e5e7eb); border-radius: 12px; padding: 14px; display: flex; flex-direction: column; gap: 10px; }
      .kp-clips-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
      .kp-clips-field { display: flex; flex-direction: column; gap: 4px; font-size: 12px; color: var(--pub-muted, #7b7984); min-width: 110px; flex: 1; }
      .kp-clip-item { background: var(--pub-surface, #fff); border: 1px solid var(--pub-border, #e5e7eb); border-radius: 10px; padding: 12px 14px; display: flex; flex-direction: column; gap: 8px; }
      .kp-clip-item-top { display: flex; justify-content: space-between; align-items: center; gap: 8px; font-size: 13px; }
    </style>
    <?php
    return (string)ob_get_clean();
}
