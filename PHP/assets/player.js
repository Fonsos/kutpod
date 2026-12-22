/* Sticky audio player para el sitio público (kutpod.io) */
(() => {
  const audio = new Audio();
  const emitPlayerState = () => {
    try {
      window.dispatchEvent(new CustomEvent('kp:playerstate', {
        detail: {
          src: audio.src || audio.currentSrc || '',
          currentTime: isFinite(audio.currentTime) ? audio.currentTime : 0,
          duration: isFinite(audio.duration) ? audio.duration : 0,
          paused: audio.paused,
          speed: audio.playbackRate || 1
        }
      }));
    } catch (e) {}
  };
  ['play', 'pause', 'ended', 'timeupdate', 'loadedmetadata', 'ratechange'].forEach((ev) => {
    audio.addEventListener(ev, emitPlayerState);
  });
  window.kpGetPlayerState = () => ({
    src: audio.src || audio.currentSrc || '',
    currentTime: isFinite(audio.currentTime) ? audio.currentTime : 0,
    duration: isFinite(audio.duration) ? audio.duration : 0,
    paused: audio.paused,
    speed: audio.playbackRate || 1
  });
  window.kpIsSameTrack = (s) => isSameTrack(audio.src || '', s) || isSameTrack(audio.currentSrc || '', s);
  window.kpPausePlayer = () => {
    try {
      if (!audio.paused) audio.pause();
    } catch (e) {}
  };
  window.kpGetPlayerTime = () => {
    try {
      return isFinite(audio.currentTime) ? audio.currentTime : 0;
    } catch (e) {
      return 0;
    }
  };
  window.kpSeekPlayer = (t) => {
    if (!isFinite(t) || t < 0) return;
    const apply = () => {
      try { audio.currentTime = t; } catch (e) {}
    };
    if (audio.readyState >= 1) apply();
    else audio.addEventListener('loadedmetadata', apply, { once: true });
  };
  // Siempre pausar el video inline si el reproductor de audio arranca por cualquier vía
  audio.addEventListener('play', () => {
    const vp = document.getElementById('kp-video-player');
    if (vp && !vp.paused) {
      try { vp.pause(); } catch (e) {}
    }
  });
  let state = { ep: null, podcast: null, playing: false, speed: 1 };
  let activeEpParam = null;
  let activePodParam = null;
  let accumulatedSeconds = 0;
  let lastTick = null;
  let startReported = false;
  let completedReported = false;

  function sendTelemetry(isBeacon = false) {
    if (!activeEpParam || accumulatedSeconds <= 0) return;
    const secsToSend = Math.round(accumulatedSeconds);
    accumulatedSeconds = 0;
    const body = JSON.stringify({
      episode_id: activeEpParam,
      podcast_id: activePodParam,
      listened_secs: secsToSend,
      is_start: !startReported,
      is_completed: completedReported
    });
    startReported = true;
    if (isBeacon && navigator.sendBeacon) {
      navigator.sendBeacon('/api/v1/playback', body);
    } else {
      fetch('/api/v1/playback', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: body,
        keepalive: true
      }).catch(() => {});
    }
  }

  setInterval(() => {
    if (!audio.paused && accumulatedSeconds >= 5) {
      sendTelemetry();
    }
  }, 15000);

  audio.addEventListener('timeupdate', () => {
    const now = Date.now();
    if (!audio.paused && lastTick) {
      const dt = (now - lastTick) / 1000;
      if (dt > 0 && dt < 4) {
        accumulatedSeconds += dt;
      }
    }
    lastTick = now;
    if (audio.duration && !completedReported && (audio.currentTime / audio.duration) >= 0.8) {
      completedReported = true;
      sendTelemetry();
    }
  });

  audio.addEventListener('pause', () => {
    lastTick = null;
    sendTelemetry();
  });

  audio.addEventListener('ended', () => {
    completedReported = true;
    sendTelemetry();
  });

  window.addEventListener('beforeunload', () => {
    sendTelemetry(true);
  });

  function $(s, r = document) { return r.querySelector(s); }
  function fmt(sec) { return Math.floor(sec/60) + ':' + String(Math.floor(sec%60)).padStart(2,'0'); }

  const ICONS = {
    volumeHigh: `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path><path d="M19.07 4.93a10 10 0 0 1 0 14.14"></path></svg>`,
    volumeLow: `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><path d="M15.54 8.46a5 5 0 0 1 0 7.07"></path></svg>`,
    volumeMute: `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:block"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"></polygon><line x1="23" y1="9" x2="17" y2="15"></line><line x1="17" y1="9" x2="23" y2="15"></line></svg>`
  };

  function ensurePlayerDOM() {
    if ($('.pub-player')) return;
    const el = document.createElement('div');
    el.className = 'pub-player';
    el.innerHTML = `<div class="pub-player-inner">
      <div class="pub-player-meta">
        <a class="pub-player-cover pub-player-link" id="kpCover" href="#" title="Ver notas del episodio" aria-label="Ver notas del episodio"></a>
        <div style="min-width:0"><a class="pub-player-title pub-player-link" id="kpTitle" href="#" title="Ver notas del episodio"></a><div class="pub-player-sub" id="kpSub"></div></div>
      </div>
      <div class="pub-player-controls">
        <div class="row" style="gap:16px;justify-content:center;margin-bottom:8px">
          <button id="kpBack" class="pub-player-btn-s">← 15</button>
          <button id="kpPlay" class="pub-player-btn-play">▶</button>
          <button id="kpFwd" class="pub-player-btn-s">30 →</button>
        </div>
        <div class="row" style="gap:10px;align-items:center">
          <span id="kpCur" class="tabular" style="font-size:11px;color:var(--pub-muted);min-width:36px;text-align:right">0:00</span>
          <div class="pub-scrubber" id="kpScrub"><div class="pub-scrubber-fill" id="kpFill"></div><div class="pub-scrubber-thumb" id="kpThumb"></div></div>
          <span id="kpDur" class="tabular" style="font-size:11px;color:var(--pub-muted);min-width:36px">0:00</span>
        </div>
      </div>
      <div class="pub-player-extras">
        <div class="row" style="gap:6px;align-items:center;margin-right:10px">
          <button id="kpVolBtn" class="pub-player-chip" style="padding: 5px 8px; min-width: 32px; display: inline-flex; align-items: center; justify-content: center" aria-label="Silenciar" title="Silenciar">${ICONS.volumeHigh}</button>
          <input type="range" id="kpVolume" class="pub-volume" min="0" max="1" step="0.05" value="1">
        </div>
        <select id="kpSpeed" class="pub-player-chip" style="appearance:none;padding-right:10px;text-align:center;outline:none">
          <option value="0.75">0.75×</option>
          <option value="1" selected>1×</option>
          <option value="1.25">1.25×</option>
          <option value="1.5">1.5×</option>
          <option value="2">2×</option>
        </select>
        <button id="kpClose" class="pub-player-chip">×</button>
      </div>
    </div>`;
    document.body.appendChild(el);

    $('#kpPlay').onclick = () => { if (audio.paused) audio.play(); else audio.pause(); };
    $('#kpBack').onclick = () => { audio.currentTime = Math.max(0, audio.currentTime - 15); };
    $('#kpFwd').onclick  = () => { audio.currentTime = Math.min(audio.duration||0, audio.currentTime + 30); };
    $('#kpSpeed').onchange = (e) => {
      state.speed = parseFloat(e.target.value);
      audio.playbackRate = state.speed;
    };
    $('#kpClose').onclick = () => { audio.pause(); el.remove(); };

    const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) ||
      (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

    const isVolumeSettable = (() => {
      if (isIOS) return false;
      try {
        const a = document.createElement('audio');
        a.volume = 0.5;
        return Math.abs(a.volume - 0.5) < 0.05;
      } catch (e) {
        return false;
      }
    })();

    let lastVolume = 1;
    const volBtn = $('#kpVolBtn');
    const volSlider = $('#kpVolume');

    if (!isVolumeSettable) {
      volSlider.style.display = 'none';
    }

    const updateVolumeUI = () => {
      const isMuted = audio.muted || (isVolumeSettable && audio.volume === 0);
      if (isMuted) {
        volBtn.innerHTML = ICONS.volumeMute;
        volBtn.title = 'Activar sonido';
        volBtn.setAttribute('aria-label', 'Activar sonido');
        if (isVolumeSettable) {
          volSlider.value = 0;
          volSlider.style.background = `linear-gradient(to right, var(--accent) 0%, var(--accent) 0%, color-mix(in srgb, var(--pub-text) 15%, transparent) 0%, color-mix(in srgb, var(--pub-text) 15%, transparent) 100%)`;
        }
      } else {
        const vol = isVolumeSettable ? audio.volume : 1;
        if (vol < 0.5) {
          volBtn.innerHTML = ICONS.volumeLow;
        } else {
          volBtn.innerHTML = ICONS.volumeHigh;
        }
        volBtn.title = 'Silenciar';
        volBtn.setAttribute('aria-label', 'Silenciar');
        if (isVolumeSettable) {
          volSlider.value = vol;
          const pct = vol * 100;
          volSlider.style.background = `linear-gradient(to right, var(--accent) 0%, var(--accent) ${pct}%, color-mix(in srgb, var(--pub-text) 15%, transparent) ${pct}%, color-mix(in srgb, var(--pub-text) 15%, transparent) 100%)`;
        }
      }
    };

    updateVolumeUI();

    volBtn.onclick = () => {
      if (audio.muted || (isVolumeSettable && audio.volume === 0)) {
        audio.muted = false;
        if (isVolumeSettable && audio.volume === 0) {
          audio.volume = lastVolume > 0 ? lastVolume : 1;
        }
      } else {
        if (isVolumeSettable) {
          lastVolume = audio.volume;
        }
        audio.muted = true;
      }
      updateVolumeUI();
    };

    if (isVolumeSettable) {
      volSlider.oninput = (e) => {
        const vol = parseFloat(e.target.value);
        if (vol > 0) {
          audio.muted = false;
          audio.volume = vol;
          lastVolume = vol;
        } else {
          audio.volume = 0;
          audio.muted = true;
        }
        updateVolumeUI();
      };
    }

    audio.onvolumechange = updateVolumeUI;
    
    let scrubDragging = false;
    const scrubEl = $('#kpScrub');
    const updateScrub = (e) => {
      const r = scrubEl.getBoundingClientRect();
      let t = (e.clientX - r.left) / r.width;
      t = Math.max(0, Math.min(1, t));
      if (audio.duration) audio.currentTime = t * audio.duration;
    };
    scrubEl.addEventListener('pointerdown', (e) => {
      scrubDragging = true;
      scrubEl.setPointerCapture(e.pointerId);
      updateScrub(e);
    });
    scrubEl.addEventListener('pointermove', (e) => {
      if (scrubDragging) updateScrub(e);
    });
    scrubEl.addEventListener('pointerup', (e) => {
      scrubDragging = false;
      try { scrubEl.releasePointerCapture(e.pointerId); } catch(err){}
    });
    scrubEl.addEventListener('pointercancel', () => { scrubDragging = false; });

    audio.onplay = () => { const el = $('#kpPlay'); if (el) el.textContent = '❚❚'; };
    audio.onpause = () => { const el = $('#kpPlay'); if (el) el.textContent = '▶'; };
    audio.ontimeupdate = () => {
      const pct = audio.duration ? (audio.currentTime / audio.duration) * 100 : 0;
      const fill = $('#kpFill'); if (fill) fill.style.width = pct + '%';
      const thumb = $('#kpThumb'); if (thumb) thumb.style.left = pct + '%';
      const cur = $('#kpCur'); if (cur) cur.textContent = fmt(audio.currentTime);
      const dur = $('#kpDur'); if (dur && audio.duration) dur.textContent = fmt(audio.duration);
    };
    audio.onended = () => {
      audio.pause();
      const player = $('.pub-player');
      if (player) {
        player.remove();
      }
      audio.src = '';
    };
  }

  function isSameTrack(src1, src2) {
    if (!src1 || !src2) return false;
    if (src1 === src2) return true;
    try {
      const u1 = new URL(src1, window.location.href);
      const u2 = new URL(src2, window.location.href);
      return u1.pathname === u2.pathname;
    } catch (e) {
      return src1.endsWith(src2) || src2.endsWith(src1);
    }
  }

  function playTrack(dataEl, seekTime = null) {
    ensurePlayerDOM();
    const targetSrc = dataEl.dataset.src;
    if (!targetSrc) return;

    const m = (targetSrc || '').match(/\/r\/([^\/]+)\/([^\/]+)/);
    const newEp = dataEl.dataset.epId || (m ? m[2] : null);
    const newPod = dataEl.dataset.podcastId || (m ? m[1] : null);
    if (activeEpParam && activeEpParam !== newEp) {
      sendTelemetry(true);
    }
    activeEpParam = newEp;
    activePodParam = newPod;

    const alreadyLoaded = isSameTrack(audio.src, targetSrc);

    if (!alreadyLoaded) {
      startReported = false;
      completedReported = false;
      accumulatedSeconds = 0;
      lastTick = null;
      audio.src = targetSrc;
      $('#kpTitle').textContent = dataEl.dataset.title || '';
      $('#kpSub').textContent = dataEl.dataset.podcast || '';
      const epUrl = dataEl.dataset.url || ((newPod && newEp) ? `/@${encodeURIComponent(newPod)}/${encodeURIComponent(newEp)}` : '#');
      const isEn = (document.documentElement.lang || '').toLowerCase().startsWith('en');
      const linkTip = isEn ? 'View episode notes' : 'Ver notas del episodio';
      $('#kpTitle').href = epUrl;
      $('#kpTitle').title = linkTip;
      const c = $('#kpCover');
      c.href = epUrl;
      c.title = linkTip;
      c.setAttribute('aria-label', linkTip);
      if (dataEl.dataset.cover) {
        c.style.backgroundImage = `url("${dataEl.dataset.cover}")`;
        c.style.backgroundSize = 'cover';
        c.style.backgroundPosition = 'center';
        c.textContent = '';
        c.style.display = 'block';
      } else {
        c.style.background = `linear-gradient(135deg, ${dataEl.dataset.color || '#ff5f7e'}, ${(dataEl.dataset.color || '#ff5f7e')}99)`;
        c.textContent = dataEl.dataset.initial || '·';
        c.style.color = '#fff'; c.style.fontWeight = '700'; c.style.fontSize = '14px';
        c.style.display = 'grid'; c.style.placeItems = 'center';
      }
      const color = dataEl.dataset.color || 'var(--accent)';
      $('#kpPlay').style.background = color;
      $('#kpPlay').style.color = '#fff';
      $('#kpClose').style.background = color;
      $('#kpClose').style.color = '#fff';
      $('#kpClose').style.borderColor = color;

      if (seekTime !== null && !isNaN(seekTime) && seekTime >= 0) {
        const applySeek = () => {
          try {
            audio.currentTime = seekTime;
          } catch(err) {}
          audio.play().catch(() => {});
        };
        if (audio.readyState >= 1) {
          applySeek();
        } else {
          audio.addEventListener('loadedmetadata', applySeek, { once: true });
        }
      }
      audio.play().catch(() => {});
    } else {
      if (seekTime !== null && !isNaN(seekTime) && seekTime >= 0) {
        try {
          audio.currentTime = seekTime;
        } catch(err) {}
        if (audio.paused) {
          audio.play().catch(() => {});
        }
      } else {
        if (audio.paused) {
          audio.play().catch(() => {});
        } else {
          audio.pause();
        }
      }
    }
  }

  // Cualquier <button data-kp-play data-src data-title data-podcast data-color data-initial> dispara el player.
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('[data-kp-play]');
    if (!btn) return;
    e.preventDefault();
    playTrack(btn);
  });

  // Capítulo click -> saltar tiempo
  document.addEventListener('click', (e) => {
    const chap = e.target.closest('[data-time]');
    if (!chap) return;
    const time = parseFloat(chap.dataset.time);
    if (isNaN(time)) return;

    // Buscar el botón o elemento con datos del episodio
    const epBtn = (chap.dataset.src ? chap : null)
               || chap.closest('.pub-ep-detail-grid, .pub-container, .pub-body, body')?.querySelector('[data-kp-play]');

    if (epBtn && epBtn.dataset.src) {
      playTrack(epBtn, time);
    } else if (audio.src) {
      try { audio.currentTime = time; } catch(err) {}
      if (audio.paused) {
        const vp = document.getElementById('kp-video-player');
        if (vp && !vp.paused) { try { vp.pause(); } catch (e) {} }
        audio.play().catch(() => {});
      }
    }
  });

  // Motor de navegación PJAX (SPA) para mantener el reproductor sonando
  document.addEventListener('click', async (e) => {
    const a = e.target.closest('a');
    if (!a || !a.href || a.origin !== location.origin || a.hasAttribute('download') || a.target) return;
    
    // Ignorar rutas del Studio (admin) o rutas de raw/feed
    if (a.pathname.startsWith('/admin') || a.pathname.startsWith('/r/') || a.pathname.endsWith('.xml')) return;

    // Si es cambio de idioma, sincronizar cookie client-side de inmediato
    const langMatch = a.search && a.search.match(/[?&]lang=(es|en)/i);
    if (langMatch) {
      document.cookie = `kp_lang=${langMatch[1].toLowerCase()}; path=/; max-age=31536000; SameSite=Lax`;
    }

    e.preventDefault();
    try {
      const res = await fetch(a.href);
      if (!res.ok) { location.href = a.href; return; }
      const html = await res.text();
      const doc = new DOMParser().parseFromString(html, 'text/html');
      
      const newBody = doc.querySelector('.pub-body');
      if (newBody) {
        document.querySelector('.pub-body').innerHTML = newBody.innerHTML;

        const newHeader = doc.querySelector('.pub-header');
        const curHeader = document.querySelector('.pub-header');
        if (newHeader && curHeader) {
          curHeader.innerHTML = newHeader.innerHTML;
        }

        const newMob = doc.querySelector('.pub-header-right-mobile');
        const curMob = document.querySelector('.pub-header-right-mobile');
        if (newMob && curMob) {
          curMob.innerHTML = newMob.innerHTML;
        }

        const newFoot = doc.querySelector('.pub-footer');
        const curFoot = document.querySelector('.pub-footer');
        if (newFoot && curFoot) {
          curFoot.innerHTML = newFoot.innerHTML;
        }

        // Re-vincular eventos de cerrar menú móvil
        document.querySelectorAll('.pub-header-right-mobile .pub-nav-link').forEach(link => {
          link.addEventListener('click', () => {
            const toggle = document.getElementById('pub-menu-toggle');
            if (toggle) toggle.checked = false;
          });
        });

        document.title = doc.title;
        if (doc.documentElement && doc.documentElement.lang) {
          document.documentElement.lang = doc.documentElement.lang;
        }

        const targetUrl = res.url || a.href;
        history.pushState({}, '', targetUrl);
        if (typeof window.kpInitVoicemail === 'function') {
          window.kpInitVoicemail();
        }
        if (typeof window.kpInitVideoPlayer === 'function') {
          window.kpInitVideoPlayer();
        }
        if (typeof window.kpInitClips === 'function') {
          window.kpInitClips();
        }
        initEpisodeHybridUI();
        const root = document.querySelector('.pub-root');
        if (root) root.scrollTop = 0;
        else window.scrollTo(0, 0);
      } else {
        location.href = a.href;
      }
    } catch (err) {
      location.href = a.href;
    }
  });

  window.addEventListener('popstate', () => {
    location.reload();
  });

  // ── Pestañas de episodio + Reproductor lateral + Transcripción (compatible con SPA) ──
  function activateEpTab(tabName) {
    document.querySelectorAll('.pub-ep-tab-btn').forEach((btn) => {
      const active = btn.getAttribute('data-ep-tab') === tabName;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    document.querySelectorAll('.pub-ep-tab-panel').forEach((panel) => {
      panel.classList.toggle('is-active', panel.getAttribute('data-ep-panel') === tabName);
    });
  }

  document.addEventListener('click', (e) => {
    const tabBtn = e.target.closest('.pub-ep-tab-btn');
    if (tabBtn) {
      activateEpTab(tabBtn.getAttribute('data-ep-tab'));
      return;
    }
    const switchLink = e.target.closest('[data-switch-ep-tab]');
    if (switchLink) {
      activateEpTab(switchLink.getAttribute('data-switch-ep-tab'));
    }
  });

  function fmtShort(s) {
    s = Math.max(0, Math.floor(s || 0));
    const h = Math.floor(s / 3600);
    const m = Math.floor((s % 3600) / 60);
    const sec = s % 60;
    if (h > 0) return h + ':' + String(m).padStart(2, '0') + ':' + String(sec).padStart(2, '0');
    return m + ':' + String(sec).padStart(2, '0');
  }

  function syncEpisodeHybridUI(st) {
    const sideBtn = document.getElementById('kpSidePlayBtn');
    const sideWave = document.getElementById('kpSideWave');
    const sideDur = document.getElementById('kpSideDurLabel');
    if (!sideBtn && !document.getElementById('kpTranscriptList')) return;

    const epAudioSrc = sideBtn ? (sideBtn.getAttribute('data-src') || '') : '';
    const accentColor = sideBtn ? (sideBtn.getAttribute('data-color') || 'var(--accent, #c81e3a)') : 'var(--accent, #c81e3a)';
    const epDurationSecs = sideDur ? (parseInt(sideDur.getAttribute('data-duration-secs') || '0', 10) || 0) : 0;
    const sameTrack = st && epAudioSrc ? window.kpIsSameTrack(epAudioSrc) : false;
    const isPlayingThis = !!(sameTrack && st && !st.paused);

    if (sideBtn) {
      const playIco = sideBtn.querySelector('.kp-side-play-ico');
      const pauseIco = sideBtn.querySelector('.kp-side-pause-ico');
      if (playIco && pauseIco) {
        playIco.style.display = isPlayingThis ? 'none' : 'inline-flex';
        pauseIco.style.display = isPlayingThis ? 'inline' : 'none';
      }
    }

    const totalDur = (sameTrack && st.duration > 0) ? st.duration : epDurationSecs;
    const curTime = sameTrack ? (st.currentTime || 0) : 0;
    const pct = (totalDur > 0) ? Math.max(0, Math.min(1, curTime / totalDur)) : 0;

    if (sideWave) {
      const sideBars = sideWave.querySelectorAll('.pub-ep-side-wave-bar');
      const activeCount = Math.round(pct * sideBars.length);
      sideBars.forEach((bar, idx) => {
        bar.style.background = idx < activeCount ? accentColor : '';
      });
      sideWave.setAttribute('aria-valuenow', String(Math.round(pct * 100)));
    }

    if (sideDur) {
      if (sameTrack && curTime > 0) {
        sideDur.textContent = fmtShort(curTime);
      } else {
        sideDur.textContent = sideDur.getAttribute('data-total-dur') || fmtShort(epDurationSecs);
      }
    }

    const cueItems = document.querySelectorAll('#kpTranscriptList .pub-ep-cue-item');
    if (cueItems.length > 0 && sameTrack) {
      let current = null;
      for (let i = 0; i < cueItems.length; i++) {
        const t = parseFloat(cueItems[i].getAttribute('data-time') || '0');
        if (t <= curTime) current = cueItems[i];
        else break;
      }
      cueItems.forEach((el) => {
        el.classList.toggle('is-current', el === current);
      });
    }
  }

  function initEpisodeHybridUI() {
    if (window.location.hash === '#kp-voicemail') {
      activateEpTab('community');
    } else if (window.location.hash === '#kp-transcript') {
      activateEpTab('transcript');
    }

    const sideBtn = document.getElementById('kpSidePlayBtn');
    const sideWave = document.getElementById('kpSideWave');
    const sideDur = document.getElementById('kpSideDurLabel');
    if (sideWave && sideBtn && !sideWave.dataset.kpBound) {
      sideWave.dataset.kpBound = '1';
      let waveDragging = false;
      const seekFromWave = (clientX) => {
        const r = sideWave.getBoundingClientRect();
        if (r.width <= 0) return;
        const ratio = Math.max(0, Math.min(1, (clientX - r.left) / r.width));
        const epAudioSrc = sideBtn.getAttribute('data-src') || '';
        const epDurationSecs = sideDur ? (parseInt(sideDur.getAttribute('data-duration-secs') || '0', 10) || 0) : 0;
        const st = window.kpGetPlayerState();
        const sameTrack = window.kpIsSameTrack(epAudioSrc);
        const dur = (sameTrack && st && st.duration > 0) ? st.duration : epDurationSecs;
        if (!sameTrack) sideBtn.click();
        if (dur > 0) window.kpSeekPlayer(ratio * dur);
      };
      sideWave.addEventListener('pointerdown', (e) => {
        waveDragging = true;
        sideWave.setPointerCapture(e.pointerId);
        seekFromWave(e.clientX);
      });
      sideWave.addEventListener('pointermove', (e) => {
        if (waveDragging) seekFromWave(e.clientX);
      });
      sideWave.addEventListener('pointerup', (e) => {
        waveDragging = false;
        try { sideWave.releasePointerCapture(e.pointerId); } catch (err) {}
      });
      sideWave.addEventListener('pointercancel', () => { waveDragging = false; });
    }

    syncEpisodeHybridUI(window.kpGetPlayerState());
  }

  window.addEventListener('kp:playerstate', (e) => {
    syncEpisodeHybridUI(e.detail);
  });

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initEpisodeHybridUI);
  } else {
    initEpisodeHybridUI();
  }
})();
