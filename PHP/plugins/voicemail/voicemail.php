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
        transcript_text TEXT DEFAULT '',
        created_at TEXT NOT NULL DEFAULT ''
    )");
    if ($driver === 'sqlite') {
        $cols = $pdo->query("PRAGMA table_info(voicemail_messages)")->fetchAll(PDO::FETCH_COLUMN, 1);
        if (!in_array('transcript_text', $cols, true)) {
            $pdo->exec("ALTER TABLE voicemail_messages ADD COLUMN transcript_text TEXT DEFAULT ''");
        }
    }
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

function vm_render_widget(int $episodeId, ?PDO $pdo = null): string {
    if ($episodeId <= 0) {
        return '';
    }
    $lang = function_exists('kp_detect_lang') ? kp_detect_lang() : 'es';
    $isEn = ($lang === 'en');

    $t = [
        'title'       => $isEn ? 'Voice messages' : 'Mensajes de voz',
        'subtitle'    => $isEn ? 'Leave a voice note or reply to the episode (max 3 min)' : 'Deja una nota de voz o responde al episodio (máx. 3 min)',
        'name_ph'     => $isEn ? 'Your name' : 'Tu nombre',
        'record'      => $isEn ? 'Record' : 'Grabar',
        'stop'        => $isEn ? 'Stop' : 'Detener',
        'upload'      => $isEn ? 'Upload audio' : 'Subir audio',
        'dictate'     => $isEn ? 'Dictate (text)' : 'Dictar (texto)',
        'dictate_stop'=> $isEn ? 'Stop dictating' : 'Detener dictado',
        'text_ph'     => $isEn ? 'Dictate or write your comment...' : 'Dicta o escribe tu comentario...',
        'send'        => $isEn ? 'Send message' : 'Enviar mensaje',
        'cancel'      => $isEn ? 'Cancel' : 'Cancelar',
        'reply'       => $isEn ? 'Reply' : 'Responder',
        'replying_to' => $isEn ? 'Replying to message #' : 'Respondiendo al mensaje #',
        'empty'       => $isEn ? 'No voice messages yet. Be the first to leave one!' : 'Aún no hay mensajes de voz. ¡Sé el primero en dejar uno!',
        'recording'   => $isEn ? 'Recording...' : 'Grabando...',
        'sending'     => $isEn ? 'Sending...' : 'Enviando...',
        'sent'        => $isEn ? 'Voice message sent!' : '¡Mensaje de voz enviado!',
        'err_mic'     => $isEn ? 'Could not access the microphone. Check browser permissions or upload an audio file.' : 'No se pudo acceder al micrófono. Revisa los permisos del navegador o sube un archivo de audio.',
        'err_empty'   => $isEn ? 'Record or choose an audio file first.' : 'Primero graba o selecciona un archivo de audio.',
        'err_max'     => $isEn ? 'Maximum recording length is 3 minutes.' : 'La duración máxima es de 3 minutos.',
    ];

    $tJson = json_encode($t, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    ob_start();
    ?>
    <section class="kp-vm-section" id="kp-voicemail" data-episode-id="<?= (int)$episodeId ?>" data-i18n="<?= htmlspecialchars($tJson, ENT_QUOTES, 'UTF-8') ?>">
      <div class="kp-vm-head">
        <div class="kp-vm-title-wrap">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/>
            <path d="M19 10v2a7 7 0 0 1-14 0v-2"/>
            <line x1="12" x2="12" y1="19" y2="22"/>
          </svg>
          <h3 class="pub-ep-subheading kp-vm-title"><?= htmlspecialchars($t['title'], ENT_QUOTES, 'UTF-8') ?></h3>
        </div>
        <span class="kp-vm-sub"><?= htmlspecialchars($t['subtitle'], ENT_QUOTES, 'UTF-8') ?></span>
      </div>

      <div class="kp-vm-card">
        <div id="kp-vm-reply-banner" class="kp-vm-reply-banner" hidden>
          <span id="kp-vm-reply-label"></span>
          <button type="button" id="kp-vm-cancel-reply" class="kp-vm-link-btn"><?= htmlspecialchars($t['cancel'], ENT_QUOTES, 'UTF-8') ?></button>
        </div>

        <div class="kp-vm-row">
          <input type="text" id="kp-vm-author" class="kp-vm-input" maxlength="80" placeholder="<?= htmlspecialchars($t['name_ph'], ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="kp-vm-controls">
          <button type="button" id="kp-vm-rec-btn" class="kp-vm-btn kp-vm-btn-primary">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/>
              <path d="M19 10v2a7 7 0 0 1-14 0v-2"/>
              <line x1="12" x2="12" y1="19" y2="22"/>
            </svg>
            <span id="kp-vm-rec-label"><?= htmlspecialchars($t['record'], ENT_QUOTES, 'UTF-8') ?></span>
          </button>

          <label class="kp-vm-btn kp-vm-btn-secondary" for="kp-vm-file">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
              <polyline points="17 8 12 3 7 8"/>
              <line x1="12" x2="12" y1="3" y2="15"/>
            </svg>
            <span><?= htmlspecialchars($t['upload'], ENT_QUOTES, 'UTF-8') ?></span>
            <input type="file" id="kp-vm-file" accept="audio/*" hidden>
          </label>

          <button type="button" id="kp-vm-dictate-btn" class="kp-vm-btn kp-vm-btn-secondary">
            <span>🗣️</span>
            <span id="kp-vm-dictate-label"><?= htmlspecialchars($t['dictate'], ENT_QUOTES, 'UTF-8') ?></span>
          </button>

          <span id="kp-vm-timer" class="kp-vm-timer" hidden>00:00 / 03:00</span>
          <button type="button" id="kp-vm-send-btn" class="kp-vm-btn kp-vm-btn-send" disabled><?= htmlspecialchars($t['send'], ENT_QUOTES, 'UTF-8') ?></button>
        </div>

        <textarea id="kp-vm-text" class="kp-vm-input" rows="2" maxlength="2000" placeholder="<?= htmlspecialchars($t['text_ph'], ENT_QUOTES, 'UTF-8') ?>" style="resize:vertical" hidden></textarea>
        <audio id="kp-vm-preview" class="kp-vm-preview" controls hidden></audio>
        <div id="kp-vm-status" class="kp-vm-status" role="status" aria-live="polite"></div>
      </div>

      <div id="kp-vm-list" class="kp-vm-list"></div>
    </section>

    <style>
      .kp-vm-section {
        margin-top: 28px;
        padding-top: 22px;
        border-top: 1px solid var(--pub-border, #e5e7eb);
      }
      .kp-vm-head {
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        justify-content: space-between;
        gap: 6px 14px;
        margin-bottom: 12px;
      }
      .kp-vm-title-wrap {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        color: var(--pub-text, #14131a);
      }
      .kp-vm-title {
        margin: 0 !important;
      }
      .kp-vm-sub {
        font-size: 13px;
        color: var(--pub-muted, #7b7984);
      }
      .kp-vm-card {
        background: var(--pub-surface, #ffffff);
        border: 1px solid var(--pub-border, #e5e7eb);
        border-radius: 12px;
        padding: 16px;
        display: flex;
        flex-direction: column;
        gap: 12px;
      }
      .kp-vm-reply-banner[hidden] { display: none !important; }
      .kp-vm-reply-banner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 8px 12px;
        border-radius: 8px;
        background: rgba(234, 88, 12, 0.08);
        color: var(--accent, #ea580c);
        font-size: 13px;
        font-weight: 500;
      }
      .kp-mini-player {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 8px 12px;
        border-radius: 10px;
        background: var(--pub-bg, #faf8f4);
        border: 1px solid var(--pub-border, #e5e7eb);
      }
      .kp-mp-play {
        width: 32px;
        height: 32px;
        border-radius: 50%;
        border: 0;
        background: var(--accent, #ea580c);
        color: #fff;
        display: grid;
        place-items: center;
        cursor: pointer;
        flex-shrink: 0;
        font-size: 12px;
        transition: opacity .15s ease;
      }
      .kp-mp-play:hover { opacity: .88; }
      .kp-mp-scrub {
        flex: 1;
        height: 6px;
        border-radius: 999px;
        background: var(--pub-border, #d1d5db);
        cursor: pointer;
        overflow: hidden;
      }
      .kp-mp-fill {
        height: 100%;
        width: 0%;
        background: var(--accent, #ea580c);
        border-radius: 999px;
      }
      .kp-mp-time {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 11.5px;
        color: var(--pub-muted, #7b7984);
        white-space: nowrap;
      }
      .kp-vm-transcript {
        margin: 8px 0 0;
        padding: 8px 12px;
        border-left: 3px solid var(--accent, #ea580c);
        background: var(--pub-bg, #faf8f4);
        border-radius: 0 8px 8px 0;
        font-size: 13.5px;
        line-height: 1.5;
        color: var(--pub-text-2, #3d3c47);
      }
      .kp-vm-link-btn {
        background: none;
        border: 0;
        color: var(--pub-text-2, #3d3c47);
        text-decoration: underline;
        cursor: pointer;
        font-size: 13px;
        padding: 0;
      }
      .kp-vm-input {
        width: 100%;
        box-sizing: border-box;
        padding: 9px 12px;
        border-radius: 8px;
        border: 1px solid var(--pub-border, #d1d5db);
        background: var(--pub-bg, #faf8f4);
        color: var(--pub-text, #14131a);
        font-size: 14px;
      }
      .kp-vm-input:focus {
        outline: none;
        border-color: var(--accent, #ea580c);
      }
      .kp-vm-controls {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px;
      }
      .kp-vm-btn {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        padding: 8px 14px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        cursor: pointer;
        border: 1px solid transparent;
        transition: opacity .15s ease, transform .1s ease;
        user-select: none;
      }
      .kp-vm-btn:disabled {
        opacity: .45;
        cursor: not-allowed;
      }
      .kp-vm-btn-primary {
        background: #1e293b;
        color: #ffffff;
      }
      .kp-vm-btn-primary.is-recording {
        background: #dc2626;
        color: #ffffff;
      }
      .kp-vm-btn-secondary {
        background: transparent;
        color: var(--pub-text, #14131a);
        border-color: var(--pub-border, #d1d5db);
      }
      .kp-vm-btn-send {
        background: var(--accent, #ea580c);
        color: #ffffff;
        margin-left: auto;
      }
      .kp-vm-timer {
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: 13px;
        color: #dc2626;
        font-weight: 600;
      }
      .kp-vm-preview {
        width: 100%;
        height: 38px;
      }
      .kp-vm-status {
        font-size: 13px;
        color: var(--pub-muted, #7b7984);
      }
      .kp-vm-status.is-error { color: #dc2626; }
      .kp-vm-status.is-ok { color: #16a34a; }
      .kp-vm-list {
        margin-top: 14px;
        display: flex;
        flex-direction: column;
        gap: 10px;
      }
      .kp-vm-empty {
        font-size: 13px;
        color: var(--pub-muted, #7b7984);
        margin: 4px 0 0;
      }
      .kp-vm-item {
        background: var(--pub-surface, #ffffff);
        border: 1px solid var(--pub-border, #e5e7eb);
        border-radius: 10px;
        padding: 12px 14px;
      }
      .kp-vm-item-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        margin-bottom: 8px;
        font-size: 13px;
      }
      .kp-vm-item-author {
        font-weight: 600;
        color: var(--pub-text, #14131a);
      }
      .kp-vm-item-meta {
        color: var(--pub-muted, #7b7984);
        font-size: 12px;
      }
      .kp-vm-item audio {
        width: 100%;
        height: 36px;
      }
      .kp-vm-item-actions {
        margin-top: 6px;
        display: flex;
        justify-content: flex-end;
      }
      .kp-vm-replies {
        margin-top: 10px;
        padding-left: 16px;
        border-left: 2px solid var(--pub-border, #e5e7eb);
        display: flex;
        flex-direction: column;
        gap: 8px;
      }
    </style>
    <?php
    return (string)ob_get_clean();
}
