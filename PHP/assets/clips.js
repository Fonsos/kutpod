(function () {
  'use strict';

  const API = '/plugins/clips/api.php';

  function parseTime(val) {
    const s = String(val || '').trim();
    if (!s) return 0;
    if (/^\d+$/.test(s)) return parseInt(s, 10);
    const parts = s.split(':').map(function (n) { return parseInt(n, 10) || 0; });
    if (parts.length === 2) return parts[0] * 60 + parts[1];
    if (parts.length === 3) return parts[0] * 3600 + parts[1] * 60 + parts[2];
    return 0;
  }

  function fmt(sec) {
    const n = Math.max(0, parseInt(sec, 10) || 0);
    return String(Math.floor(n / 60)).padStart(2, '0') + ':' + String(n % 60).padStart(2, '0');
  }

  function initClips() {
    const root = document.getElementById('kp-clips');
    if (!root || root.dataset.clipsBound === '1') return;
    root.dataset.clipsBound = '1';

    const epId = parseInt(root.dataset.episodeId || '0', 10);
    if (!epId) return;
    const isAdmin = root.dataset.admin === '1';
    let T = {};
    try { T = JSON.parse(root.dataset.i18n || '{}'); } catch (e) {}

    const titleEl = document.getElementById('kp-clip-title');
    const startEl = document.getElementById('kp-clip-start');
    const endEl = document.getElementById('kp-clip-end');
    const nowBtn = document.getElementById('kp-clip-now');
    const createBtn = document.getElementById('kp-clip-create');
    const statusEl = document.getElementById('kp-clip-status');
    const listEl = document.getElementById('kp-clip-list');

    function setStatus(msg, cls) {
      if (!statusEl) return;
      statusEl.textContent = msg || '';
      statusEl.className = 'kp-vm-status' + (cls ? ' ' + cls : '');
    }

    if (nowBtn) {
      nowBtn.addEventListener('click', function () {
        let cur = 0;
        const vid = document.getElementById('kp-video-player');
        if (vid && !vid.paused && isFinite(vid.currentTime)) {
          cur = Math.floor(vid.currentTime);
        } else if (typeof window.kpGetPlayerTime === 'function') {
          cur = Math.floor(window.kpGetPlayerTime() || 0);
        }
        startEl.value = fmt(cur);
        endEl.value = fmt(cur + 30);
      });
    }

    if (createBtn) {
      createBtn.addEventListener('click', async function () {
        const s = parseTime(startEl.value);
        const e = parseTime(endEl.value);
        if (e <= s || (e - s) > 90) {
          setStatus('La duración del clip debe ser de 1 a 90 segundos.', 'is-error');
          return;
        }
        createBtn.disabled = true;
        setStatus(T.creating || 'Generando clip MP3...');
        const fd = new FormData();
        fd.append('episode_id', String(epId));
        fd.append('title', (titleEl && titleEl.value ? titleEl.value : '').trim());
        fd.append('start_sec', String(s));
        fd.append('end_sec', String(e));

        try {
          const res = await fetch(API + '?action=create', { method: 'POST', body: fd });
          const data = await res.json();
          if (!res.ok || !data.ok) {
            setStatus((data && data.error) ? data.error : 'Error', 'is-error');
            createBtn.disabled = false;
            return;
          }
          if (titleEl) titleEl.value = '';
          setStatus(T.created || '¡Clip creado!', 'is-ok');
          createBtn.disabled = false;
          loadClips();
        } catch (err) {
          setStatus('Error de red al crear el clip.', 'is-error');
          createBtn.disabled = false;
        }
      });
    }

    async function loadClips() {
      try {
        const res = await fetch(API + '?action=list&episode_id=' + encodeURIComponent(epId));
        const data = await res.json();
        listEl.innerHTML = '';
        const clips = (data && Array.isArray(data.clips)) ? data.clips : [];
        if (clips.length === 0) {
          const p = document.createElement('p');
          p.className = 'kp-vm-empty';
          p.textContent = T.empty || '';
          listEl.appendChild(p);
          return;
        }
        clips.forEach(function (c) {
          const item = document.createElement('div');
          item.className = 'kp-clip-item';

          const top = document.createElement('div');
          top.className = 'kp-clip-item-top';
          const strong = document.createElement('strong');
          strong.textContent = c.title || ('Clip #' + c.id);
          const meta = document.createElement('span');
          meta.style.color = 'var(--pub-muted,#7b7984)';
          meta.textContent = fmt(c.start_sec) + ' – ' + fmt(c.end_sec) + ' (' + c.duration_secs + 's)';
          top.appendChild(strong);
          top.appendChild(meta);
          item.appendChild(top);

          const clipUrl = c.audio_url || ('/clip/' + c.id + '/audio.mp3');
          const durHint = parseInt(c.duration_secs, 10) || 0;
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
          tSpan.textContent = '00:00 / ' + fmt(durHint);
          const audio = document.createElement('audio');
          audio.preload = 'none';
          audio.src = clipUrl;
          pBtn.addEventListener('click', function () {
            if (audio.paused) {
              if (typeof window.kpPausePlayer === 'function') { try { window.kpPausePlayer(); } catch (e) {} }
              document.querySelectorAll('audio, video').forEach(function (el) { if (el !== audio && !el.paused) try { el.pause(); } catch (e) {} });
              audio.play().catch(function () {});
            } else {
              audio.pause();
            }
          });
          audio.addEventListener('play', function () { pBtn.textContent = '❚❚'; });
          audio.addEventListener('pause', function () { pBtn.textContent = '▶'; });
          audio.addEventListener('ended', function () { pBtn.textContent = '▶'; fill.style.width = '0%'; });
          audio.addEventListener('timeupdate', function () {
            const d = (isFinite(audio.duration) && audio.duration > 0) ? audio.duration : (durHint || 1);
            const cTime = audio.currentTime || 0;
            fill.style.width = Math.min(100, (cTime / d) * 100) + '%';
            tSpan.textContent = fmt(Math.floor(cTime)) + ' / ' + fmt(Math.floor(d));
          });
          scrub.addEventListener('click', function (ev) {
            const r = scrub.getBoundingClientRect();
            const d = (isFinite(audio.duration) && audio.duration > 0) ? audio.duration : durHint;
            if (d > 0) audio.currentTime = Math.max(0, Math.min(1, (ev.clientX - r.left) / r.width)) * d;
          });
          playerBox.appendChild(pBtn);
          playerBox.appendChild(scrub);
          playerBox.appendChild(tSpan);
          item.appendChild(playerBox);
          item.appendChild(audio);

          const actions = document.createElement('div');
          actions.style.display = 'flex';
          actions.style.gap = '12px';
          actions.style.justifyContent = 'flex-end';

          const openA = document.createElement('a');
          openA.href = '/clip/' + c.id;
          openA.className = 'kp-vm-link-btn';
          openA.textContent = T.open || 'Abrir';
          actions.appendChild(openA);

          const copyBtn = document.createElement('button');
          copyBtn.type = 'button';
          copyBtn.className = 'kp-vm-link-btn';
          copyBtn.textContent = T.copy || 'Copiar enlace';
          copyBtn.addEventListener('click', function () {
            const url = window.location.origin + '/clip/' + c.id;
            if (navigator.clipboard) navigator.clipboard.writeText(url);
            copyBtn.textContent = T.copied || '¡Copiado!';
            setTimeout(function () { copyBtn.textContent = T.copy || 'Copiar enlace'; }, 1800);
          });
          actions.appendChild(copyBtn);

          if (isAdmin) {
            const delBtn = document.createElement('button');
            delBtn.type = 'button';
            delBtn.className = 'kp-vm-link-btn';
            delBtn.style.color = '#dc2626';
            delBtn.textContent = T.delete || 'Eliminar';
            delBtn.addEventListener('click', async function () {
              const df = new FormData();
              df.append('id', String(c.id));
              await fetch(API + '?action=delete', { method: 'POST', body: df });
              loadClips();
            });
            actions.appendChild(delBtn);
          }

          item.appendChild(actions);
          listEl.appendChild(item);
        });
      } catch (err) {}
    }

    loadClips();
  }

  window.kpInitClips = initClips;
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initClips);
  } else {
    initClips();
  }
})();
