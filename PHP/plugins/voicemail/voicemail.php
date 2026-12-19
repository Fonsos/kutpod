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
        created_at TEXT NOT NULL DEFAULT ''
    )");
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
    <section class="kp-vm-section" id="kp-voicemail" data-episode-id="<?= (int)$episodeId ?>">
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

          <span id="kp-vm-timer" class="kp-vm-timer" hidden>00:00 / 03:00</span>
          <button type="button" id="kp-vm-send-btn" class="kp-vm-btn kp-vm-btn-send" disabled><?= htmlspecialchars($t['send'], ENT_QUOTES, 'UTF-8') ?></button>
        </div>

        <audio id="kp-vm-preview" class="kp-vm-preview" controls hidden></audio>
        <div id="kp-vm-status" class="kp-vm-status" role="status" aria-live="polite"></div>
      </div>

      <div id="kp-vm-list" class="kp-vm-list"></div>
    </section>

    <style>
      .kp-vm-section {
        margin-top: 28px;
        padding-top: 22px;
        border-top: 1px solid var(--border, #e5e7eb);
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
        color: var(--text-1, var(--text, #111827));
      }
      .kp-vm-title {
        margin: 0 !important;
      }
      .kp-vm-sub {
        font-size: 13px;
        color: var(--text-3, #6b7280);
      }
      .kp-vm-card {
        background: var(--surface, var(--card, #ffffff));
        border: 1px solid var(--border, #e5e7eb);
        border-radius: 12px;
        padding: 16px;
        display: flex;
        flex-direction: column;
        gap: 12px;
      }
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
      .kp-vm-link-btn {
        background: none;
        border: 0;
        color: inherit;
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
        border: 1px solid var(--border, #d1d5db);
        background: var(--bg, #f9fafb);
        color: var(--text-1, var(--text, #111827));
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
        color: var(--text-1, var(--text, #111827));
        border-color: var(--border, #d1d5db);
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
        color: var(--text-3, #6b7280);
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
        color: var(--text-3, #6b7280);
        margin: 4px 0 0;
      }
      .kp-vm-item {
        background: var(--surface, var(--card, #ffffff));
        border: 1px solid var(--border, #e5e7eb);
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
        color: var(--text-1, var(--text, #111827));
      }
      .kp-vm-item-meta {
        color: var(--text-3, #6b7280);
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
        border-left: 2px solid var(--border, #e5e7eb);
        display: flex;
        flex-direction: column;
        gap: 8px;
      }
    </style>

    <script>
    (function(){
      const root = document.getElementById('kp-voicemail');
      if (!root) return;
      const episodeId = parseInt(root.dataset.episodeId || '0', 10);
      if (!episodeId) return;
      const T = <?= $tJson ?>;
      const API = '/plugins/voicemail/api.php';
      const MAX_SECS = 180;

      const authorEl = document.getElementById('kp-vm-author');
      const recBtn = document.getElementById('kp-vm-rec-btn');
      const recLabel = document.getElementById('kp-vm-rec-label');
      const fileEl = document.getElementById('kp-vm-file');
      const timerEl = document.getElementById('kp-vm-timer');
      const sendBtn = document.getElementById('kp-vm-send-btn');
      const previewEl = document.getElementById('kp-vm-preview');
      const statusEl = document.getElementById('kp-vm-status');
      const listEl = document.getElementById('kp-vm-list');
      const replyBanner = document.getElementById('kp-vm-reply-banner');
      const replyLabel = document.getElementById('kp-vm-reply-label');
      const cancelReply = document.getElementById('kp-vm-cancel-reply');

      let mediaRecorder = null;
      let stream = null;
      let chunks = [];
      let timerId = null;
      let elapsed = 0;
      let pendingBlob = null;
      let pendingName = 'voicemail.webm';
      let pendingDur = 0;
      let parentId = null;

      function fmt(s) {
        const m = Math.floor(s / 60);
        const r = s % 60;
        return String(m).padStart(2, '0') + ':' + String(r).padStart(2, '0');
      }

      function setStatus(msg, cls) {
        statusEl.textContent = msg || '';
        statusEl.className = 'kp-vm-status' + (cls ? ' ' + cls : '');
      }

      function resetMedia() {
        pendingBlob = null;
        pendingDur = 0;
        sendBtn.disabled = true;
        previewEl.hidden = true;
        previewEl.removeAttribute('src');
        fileEl.value = '';
        timerEl.hidden = true;
      }

      function stopRecording() {
        if (timerId) { clearInterval(timerId); timerId = null; }
        if (mediaRecorder && mediaRecorder.state !== 'inactive') {
          mediaRecorder.stop();
        }
        if (stream) {
          stream.getTracks().forEach(tr => tr.stop());
          stream = null;
        }
        recBtn.classList.remove('is-recording');
        recLabel.textContent = T.record;
      }

      recBtn.addEventListener('click', async () => {
        if (mediaRecorder && mediaRecorder.state === 'recording') {
          stopRecording();
          return;
        }
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof MediaRecorder === 'undefined') {
          setStatus(T.err_mic, 'is-error');
          return;
        }
        try {
          stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        } catch (err) {
          setStatus(T.err_mic, 'is-error');
          return;
        }
        resetMedia();
        chunks = [];
        elapsed = 0;
        let opts = {};
        if (MediaRecorder.isTypeSupported('audio/webm;codecs=opus')) opts.mimeType = 'audio/webm;codecs=opus';
        else if (MediaRecorder.isTypeSupported('audio/webm')) opts.mimeType = 'audio/webm';
        else if (MediaRecorder.isTypeSupported('audio/ogg;codecs=opus')) opts.mimeType = 'audio/ogg;codecs=opus';

        mediaRecorder = new MediaRecorder(stream, opts);
        mediaRecorder.ondataavailable = (e) => { if (e.data && e.data.size > 0) chunks.push(e.data); };
        mediaRecorder.onstop = () => {
          const mime = mediaRecorder.mimeType || 'audio/webm';
          const ext = mime.includes('ogg') ? 'ogg' : 'webm';
          pendingBlob = new Blob(chunks, { type: mime });
          pendingName = 'voicemail.' + ext;
          pendingDur = Math.max(1, elapsed);
          previewEl.src = URL.createObjectURL(pendingBlob);
          previewEl.hidden = false;
          sendBtn.disabled = false;
          setStatus('');
        };
        mediaRecorder.start();
        recBtn.classList.add('is-recording');
        recLabel.textContent = T.stop;
        timerEl.hidden = false;
        timerEl.textContent = fmt(0) + ' / 03:00';
        setStatus(T.recording);
        timerId = setInterval(() => {
          elapsed++;
          timerEl.textContent = fmt(elapsed) + ' / 03:00';
          if (elapsed >= MAX_SECS) {
            stopRecording();
            setStatus(T.err_max, 'is-error');
          }
        }, 1000);
      });

      fileEl.addEventListener('change', () => {
        if (mediaRecorder && mediaRecorder.state === 'recording') stopRecording();
        const f = fileEl.files && fileEl.files[0];
        if (!f) return;
        pendingBlob = f;
        pendingName = f.name || 'voicemail.mp3';
        pendingDur = 0;
        const url = URL.createObjectURL(f);
        previewEl.src = url;
        previewEl.hidden = false;
        previewEl.onloadedmetadata = () => {
          if (isFinite(previewEl.duration)) {
            pendingDur = Math.ceil(previewEl.duration);
            if (pendingDur > MAX_SECS + 5) {
              setStatus(T.err_max, 'is-error');
              resetMedia();
              return;
            }
          }
        };
        sendBtn.disabled = false;
        setStatus('');
      });

      cancelReply.addEventListener('click', () => {
        parentId = null;
        replyBanner.hidden = true;
      });

      sendBtn.addEventListener('click', async () => {
        if (!pendingBlob) {
          setStatus(T.err_empty, 'is-error');
          return;
        }
        sendBtn.disabled = true;
        setStatus(T.sending);
        const fd = new FormData();
        fd.append('episode_id', String(episodeId));
        if (parentId) fd.append('parent_id', String(parentId));
        fd.append('author_name', (authorEl.value || '').trim());
        fd.append('duration_secs', String(pendingDur));
        fd.append('audio', pendingBlob, pendingName);

        try {
          const res = await fetch(API + '?action=submit', { method: 'POST', body: fd });
          const data = await res.json();
          if (!res.ok || !data.ok) {
            setStatus((data && data.error) ? data.error : 'Error', 'is-error');
            sendBtn.disabled = false;
            return;
          }
          resetMedia();
          parentId = null;
          replyBanner.hidden = true;
          setStatus(T.sent, 'is-ok');
          loadMessages();
        } catch (err) {
          setStatus('Error de red al enviar el audio.', 'is-error');
          sendBtn.disabled = false;
        }
      });

      function renderNode(m) {
        const wrap = document.createElement('div');
        wrap.className = 'kp-vm-item';

        const head = document.createElement('div');
        head.className = 'kp-vm-item-head';
        const author = document.createElement('span');
        author.className = 'kp-vm-item-author';
        author.textContent = m.author_name || 'Oyente';
        const meta = document.createElement('span');
        meta.className = 'kp-vm-item-meta';
        meta.textContent = (m.duration_secs ? fmt(parseInt(m.duration_secs, 10) || 0) : '') + (m.created_at ? ' · ' + String(m.created_at).slice(0, 10) : '');
        head.appendChild(author);
        head.appendChild(meta);
        wrap.appendChild(head);

        const audio = document.createElement('audio');
        audio.controls = true;
        audio.preload = 'none';
        audio.src = m.audio_url || (API + '?action=audio&id=' + encodeURIComponent(m.id));
        wrap.appendChild(audio);

        const actions = document.createElement('div');
        actions.className = 'kp-vm-item-actions';
        const rBtn = document.createElement('button');
        rBtn.type = 'button';
        rBtn.className = 'kp-vm-link-btn';
        rBtn.textContent = T.reply;
        rBtn.addEventListener('click', () => {
          parentId = m.id;
          replyLabel.textContent = T.replying_to + m.id + ' (' + (m.author_name || 'Oyente') + ')';
          replyBanner.hidden = false;
          root.scrollIntoView({ behavior: 'smooth', block: 'center' });
        });
        actions.appendChild(rBtn);
        wrap.appendChild(actions);

        if (Array.isArray(m.replies) && m.replies.length > 0) {
          const rWrap = document.createElement('div');
          rWrap.className = 'kp-vm-replies';
          m.replies.forEach(rep => rWrap.appendChild(renderNode(rep)));
          wrap.appendChild(rWrap);
        }
        return wrap;
      }

      async function loadMessages() {
        try {
          const res = await fetch(API + '?action=list&episode_id=' + encodeURIComponent(episodeId));
          const data = await res.json();
          listEl.innerHTML = '';
          const msgs = (data && Array.isArray(data.messages)) ? data.messages : [];
          if (msgs.length === 0) {
            const p = document.createElement('p');
            p.className = 'kp-vm-empty';
            p.textContent = T.empty;
            listEl.appendChild(p);
            return;
          }
          msgs.forEach(m => listEl.appendChild(renderNode(m)));
        } catch (err) {
          // keep silent on list load failure
        }
      }

      loadMessages();
    })();
    </script>
    <?php
    return (string)ob_get_clean();
}
