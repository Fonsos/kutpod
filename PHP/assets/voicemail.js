(function () {
  'use strict';

  const API = '/plugins/voicemail/api.php';
  const MAX_SECS = 180;

  function pickMimeType() {
    if (typeof MediaRecorder === 'undefined') return '';
    if (typeof MediaRecorder.isTypeSupported !== 'function') return '';
    const candidates = [
      'audio/webm;codecs=opus',
      'audio/webm',
      'audio/ogg;codecs=opus',
      'audio/mp4;codecs=mp4a.40.2',
      'audio/mp4'
    ];
    for (let i = 0; i < candidates.length; i++) {
      try {
        if (MediaRecorder.isTypeSupported(candidates[i])) {
          return candidates[i];
        }
      } catch (e) {}
    }
    return '';
  }

  function extForMime(mime) {
    const m = String(mime || '').toLowerCase();
    if (m.indexOf('mp4') !== -1 || m.indexOf('aac') !== -1 || m.indexOf('m4a') !== -1) return 'm4a';
    if (m.indexOf('ogg') !== -1 || m.indexOf('opus') !== -1) return 'ogg';
    if (m.indexOf('wav') !== -1) return 'wav';
    if (m.indexOf('mpeg') !== -1 || m.indexOf('mp3') !== -1) return 'mp3';
    return 'webm';
  }

  function initVoicemail() {
    const root = document.getElementById('kp-voicemail');
    if (!root || root.dataset.vmBound === '1') return;
    root.dataset.vmBound = '1';

    const episodeId = parseInt(root.dataset.episodeId || '0', 10);
    if (!episodeId) return;

    let T = {};
    try {
      T = JSON.parse(root.dataset.i18n || '{}');
    } catch (e) {
      T = {};
    }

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
    const dictateBtn = document.getElementById('kp-vm-dictate-btn');
    const dictateLabel = document.getElementById('kp-vm-dictate-label');
    const textEl = document.getElementById('kp-vm-text');

    if (!recBtn || !fileEl || !sendBtn || !previewEl || !statusEl || !listEl) return;

    function refreshSendState() {
      const hasTxt = !!(textEl && textEl.value.trim());
      sendBtn.disabled = !pendingBlob && !hasTxt;
    }

    if (textEl) {
      textEl.addEventListener('input', refreshSendState);
    }

    const SpeechRec = window.SpeechRecognition || window.webkitSpeechRecognition;
    let recognition = null;
    let isDictating = false;
    if (dictateBtn && textEl) {
      dictateBtn.addEventListener('click', function () {
        textEl.hidden = false;
        if (!SpeechRec) {
          textEl.focus();
          setStatus('Tu navegador no soporta dictado directo; escribe tu comentario.', '');
          return;
        }
        if (isDictating && recognition) {
          try { recognition.stop(); } catch (e) {}
          return;
        }
        recognition = new SpeechRec();
        recognition.lang = (document.documentElement.lang || 'es').toLowerCase().startsWith('en') ? 'en-US' : 'es-ES';
        recognition.interimResults = true;
        recognition.continuous = true;
        const baseText = textEl.value ? (textEl.value.trim() + ' ') : '';
        recognition.onstart = function () {
          isDictating = true;
          if (dictateLabel) dictateLabel.textContent = T.dictate_stop || 'Detener dictado';
          setStatus(T.recording || 'Escuchando...');
        };
        recognition.onresult = function (ev) {
          let tr = '';
          for (let i = 0; i < ev.results.length; i++) {
            tr += ev.results[i][0].transcript;
          }
          textEl.value = (baseText + tr).trim();
          refreshSendState();
        };
        recognition.onerror = function () {
          isDictating = false;
          if (dictateLabel) dictateLabel.textContent = T.dictate || 'Dictar (texto)';
        };
        recognition.onend = function () {
          isDictating = false;
          if (dictateLabel) dictateLabel.textContent = T.dictate || 'Dictar (texto)';
          setStatus('');
          refreshSendState();
        };
        try { recognition.start(); } catch (e) { textEl.focus(); }
      });
    }

    if (authorEl) {
      try {
        const savedAuthor = localStorage.getItem('kp_vm_author') || '';
        if (savedAuthor && !authorEl.value) authorEl.value = savedAuthor;
        authorEl.addEventListener('input', function () {
          try { localStorage.setItem('kp_vm_author', authorEl.value.trim()); } catch (e) {}
        });
      } catch (e) {}
    }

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
      const n = Math.max(0, parseInt(s, 10) || 0);
      const m = Math.floor(n / 60);
      const r = n % 60;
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
      if (timerEl) timerEl.hidden = true;
    }

    function pauseAllPlayback() {
      if (typeof window.kpPausePlayer === 'function') {
        try { window.kpPausePlayer(); } catch (e) {}
      }
      document.querySelectorAll('audio, video').forEach(function (el) {
        try {
          if (!el.paused) el.pause();
        } catch (e) {}
      });
    }

    function stopRecording() {
      if (timerId) {
        clearInterval(timerId);
        timerId = null;
      }
      if (mediaRecorder && mediaRecorder.state !== 'inactive') {
        try {
          mediaRecorder.stop();
        } catch (e) {}
      }
      if (stream) {
        stream.getTracks().forEach(function (tr) { tr.stop(); });
        stream = null;
      }
      recBtn.classList.remove('is-recording');
      if (recLabel) recLabel.textContent = T.record || 'Grabar';
    }

    recBtn.addEventListener('click', async function () {
      if (mediaRecorder && mediaRecorder.state === 'recording') {
        stopRecording();
        return;
      }
      pauseAllPlayback();
      if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || typeof MediaRecorder === 'undefined') {
        setStatus(T.err_mic || 'Could not access microphone.', 'is-error');
        return;
      }
      try {
        stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      } catch (err) {
        setStatus(T.err_mic || 'Could not access microphone.', 'is-error');
        return;
      }

      resetMedia();
      chunks = [];
      elapsed = 0;

      const preferredMime = pickMimeType();
      try {
        mediaRecorder = preferredMime
          ? new MediaRecorder(stream, { mimeType: preferredMime })
          : new MediaRecorder(stream);
      } catch (err) {
        try {
          mediaRecorder = new MediaRecorder(stream);
        } catch (err2) {
          stream.getTracks().forEach(function (tr) { tr.stop(); });
          stream = null;
          setStatus(T.err_mic || 'Could not start recording.', 'is-error');
          return;
        }
      }

      mediaRecorder.ondataavailable = function (e) {
        if (e.data && e.data.size > 0) chunks.push(e.data);
      };

      mediaRecorder.onstop = function () {
        const mime = (mediaRecorder && mediaRecorder.mimeType) || preferredMime || 'audio/webm';
        const ext = extForMime(mime);
        pendingBlob = new Blob(chunks, { type: mime });
        pendingName = 'voicemail.' + ext;
        pendingDur = Math.max(1, elapsed);
        previewEl.src = URL.createObjectURL(pendingBlob);
        previewEl.hidden = false;
        sendBtn.disabled = false;
        setStatus('');
      };

      pauseAllPlayback();
      try {
        // Use timeslice on iOS Safari to guarantee dataavailable fires reliably
        mediaRecorder.start(250);
      } catch (err) {
        mediaRecorder.start();
      }

      recBtn.classList.add('is-recording');
      if (recLabel) recLabel.textContent = T.stop || 'Detener';
      if (timerEl) {
        timerEl.hidden = false;
        timerEl.textContent = fmt(0) + ' / 03:00';
      }
      setStatus(T.recording || 'Grabando...');
      timerId = setInterval(function () {
        elapsed++;
        if (timerEl) timerEl.textContent = fmt(elapsed) + ' / 03:00';
        if (elapsed >= MAX_SECS) {
          stopRecording();
          setStatus(T.err_max || 'Maximum length is 3 minutes.', 'is-error');
        }
      }, 1000);
    });

    fileEl.addEventListener('change', function () {
      if (mediaRecorder && mediaRecorder.state === 'recording') stopRecording();
      const f = fileEl.files && fileEl.files[0];
      if (!f) return;
      pendingBlob = f;
      pendingName = f.name || 'voicemail.mp3';
      pendingDur = 0;
      previewEl.src = URL.createObjectURL(f);
      previewEl.hidden = false;
      previewEl.onloadedmetadata = function () {
        if (isFinite(previewEl.duration)) {
          pendingDur = Math.ceil(previewEl.duration);
          if (pendingDur > MAX_SECS + 5) {
            setStatus(T.err_max || 'Maximum length is 3 minutes.', 'is-error');
            resetMedia();
          }
        }
      };
      sendBtn.disabled = false;
      setStatus('');
    });

    if (cancelReply) {
      cancelReply.addEventListener('click', function () {
        parentId = null;
        if (replyBanner) replyBanner.hidden = true;
      });
    }

    sendBtn.addEventListener('click', async function () {
      const cleanText = (textEl && textEl.value ? textEl.value : '').trim();
      if (!pendingBlob && !cleanText) {
        setStatus(T.err_empty || 'Record or choose an audio file first.', 'is-error');
        return;
      }
      sendBtn.disabled = true;
      setStatus(T.sending || 'Enviando...');
      const fd = new FormData();
      fd.append('episode_id', String(episodeId));
      if (parentId) fd.append('parent_id', String(parentId));
      const cleanAuthor = (authorEl && authorEl.value ? authorEl.value : '').trim();
      fd.append('author_name', cleanAuthor);
      try { if (cleanAuthor) localStorage.setItem('kp_vm_author', cleanAuthor); } catch (e) {}
      fd.append('duration_secs', String(pendingDur));
      if (cleanText) fd.append('transcript_text', cleanText);
      if (pendingBlob) fd.append('audio', pendingBlob, pendingName);

      try {
        const res = await fetch(API + '?action=submit', { method: 'POST', body: fd });
        const data = await res.json();
        if (!res.ok || !data.ok) {
          setStatus((data && data.error) ? data.error : 'Error', 'is-error');
          refreshSendState();
          return;
        }
        resetMedia();
        if (textEl) { textEl.value = ''; textEl.hidden = true; }
        parentId = null;
        if (replyBanner) replyBanner.hidden = true;
        setStatus(T.sent || 'Mensaje enviado!', 'is-ok');
        loadMessages();
      } catch (err) {
        setStatus('Error de red al enviar el mensaje.', 'is-error');
        refreshSendState();
      }
    });

    function renderNode(m, depth) {
      const isReply = (depth || 0) > 0;
      const wrap = document.createElement('div');
      wrap.className = 'kp-vm-item';

      const head = document.createElement('div');
      head.className = 'kp-vm-item-head';
      const author = document.createElement('span');
      author.className = 'kp-vm-item-author';
      const authorText = (m.author_name && String(m.author_name).trim()) ? String(m.author_name).trim() : 'Oyente';
      author.textContent = (isReply ? '↳ ' : '') + authorText;
      const meta = document.createElement('span');
      meta.className = 'kp-vm-item-meta';
      meta.textContent = (m.duration_secs ? fmt(m.duration_secs) : '') + (m.created_at ? ' · ' + String(m.created_at).slice(0, 10) : '');
      head.appendChild(author);
      head.appendChild(meta);
      wrap.appendChild(head);

      if (m.audio_url) {
        const audioUrl = m.audio_url;
        const durHint = parseInt(m.duration_secs, 10) || 0;
        const playerBox = document.createElement('div');
        playerBox.className = 'kp-mini-player';
        const pBtn = document.createElement('button');
        pBtn.type = 'button';
        pBtn.className = 'kp-mp-play';
        pBtn.textContent = '▶';
        const scrub = document.createElement('div');
        scrub.className = 'kp-mp-scrub';
        const fill = document.createElement('div');
        fill.className = 'kp-mp-fill';
        scrub.appendChild(fill);
        const tSpan = document.createElement('span');
        tSpan.className = 'kp-mp-time';
        tSpan.textContent = '00:00' + (durHint ? ' / ' + fmt(durHint) : '');
        const audio = document.createElement('audio');
        audio.preload = 'none';
        audio.src = audioUrl;
        pBtn.addEventListener('click', function () {
          if (audio.paused) { pauseAllPlayback(); audio.play().catch(function () {}); }
          else { audio.pause(); }
        });
        audio.addEventListener('play', function () { pBtn.textContent = '❚❚'; });
        audio.addEventListener('pause', function () { pBtn.textContent = '▶'; });
        audio.addEventListener('ended', function () { pBtn.textContent = '▶'; fill.style.width = '0%'; });
        audio.addEventListener('timeupdate', function () {
          const d = (isFinite(audio.duration) && audio.duration > 0) ? audio.duration : (durHint || 1);
          const c = audio.currentTime || 0;
          fill.style.width = Math.min(100, (c / d) * 100) + '%';
          tSpan.textContent = fmt(Math.floor(c)) + ' / ' + fmt(Math.floor(d));
        });
        scrub.addEventListener('click', function (ev) {
          const r = scrub.getBoundingClientRect();
          const d = (isFinite(audio.duration) && audio.duration > 0) ? audio.duration : durHint;
          if (d > 0) audio.currentTime = Math.max(0, Math.min(1, (ev.clientX - r.left) / r.width)) * d;
        });
        playerBox.appendChild(pBtn);
        playerBox.appendChild(scrub);
        playerBox.appendChild(tSpan);
        wrap.appendChild(playerBox);
        wrap.appendChild(audio);
      }

      if (m.transcript_text && String(m.transcript_text).trim()) {
        const bq = document.createElement('blockquote');
        bq.className = 'kp-vm-transcript';
        bq.textContent = String(m.transcript_text).trim();
        wrap.appendChild(bq);
      }

      const actions = document.createElement('div');
      actions.className = 'kp-vm-item-actions';
      const rBtn = document.createElement('button');
      rBtn.type = 'button';
      rBtn.className = 'kp-vm-link-btn';
      rBtn.textContent = T.reply || 'Responder';
      rBtn.addEventListener('click', function () {
        parentId = m.id;
        if (replyLabel) replyLabel.textContent = (T.replying_to || 'Respondiendo al mensaje #') + m.id + ' (' + authorText + ')';
        if (replyBanner) replyBanner.hidden = false;
        root.scrollIntoView({ behavior: 'smooth', block: 'center' });
        if (authorEl && !authorEl.value.trim()) {
          setTimeout(function () { authorEl.focus(); }, 250);
        }
      });
      actions.appendChild(rBtn);
      wrap.appendChild(actions);

      if (Array.isArray(m.replies) && m.replies.length > 0) {
        const rWrap = document.createElement('div');
        rWrap.className = 'kp-vm-replies';
        m.replies.forEach(function (rep) { rWrap.appendChild(renderNode(rep, (depth || 0) + 1)); });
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
          p.textContent = T.empty || '';
          listEl.appendChild(p);
          return;
        }
        msgs.forEach(function (m) { listEl.appendChild(renderNode(m, 0)); });
      } catch (err) {}
    }

    loadMessages();
  }

  window.kpInitVoicemail = initVoicemail;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initVoicemail);
  } else {
    initVoicemail();
  }
})();
