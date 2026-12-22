(function () {
  'use strict';

  function initVideoPlayer() {
    const v = document.getElementById('kp-video-player');
    const b = document.getElementById('kp-toggle-mode');
    if (!v || v.dataset.vpBound === '1') return;
    v.dataset.vpBound = '1';

    const hlsUrl = v.getAttribute('data-hls') || '';
    const mp4Url = v.getAttribute('data-mp4') || '';

    function attachHls() {
      if (hlsUrl && v.canPlayType('application/vnd.apple.mpegurl')) {
        v.src = hlsUrl;
      } else if (hlsUrl && window.Hls && typeof window.Hls.isSupported === 'function' && window.Hls.isSupported()) {
        try {
          const hls = new window.Hls();
          hls.loadSource(hlsUrl);
          hls.attachMedia(v);
        } catch (e) {
          if (mp4Url) v.src = mp4Url;
        }
      } else if (hlsUrl && !window.Hls) {
        const s = document.createElement('script');
        s.src = 'https://cdn.jsdelivr.net/npm/hls.js@1/dist/hls.min.js';
        s.async = true;
        s.onload = function () {
          if (window.Hls && window.Hls.isSupported()) {
            try {
              const hls = new window.Hls();
              hls.loadSource(hlsUrl);
              hls.attachMedia(v);
              return;
            } catch (e) {}
          }
          if (mp4Url && !v.src) v.src = mp4Url;
        };
        s.onerror = function () { if (mp4Url && !v.src) v.src = mp4Url; };
        document.head.appendChild(s);
      } else if (mp4Url) {
        v.src = mp4Url;
      }
    }
    attachHls();

    // Pausar el reproductor persistente de audio cuando empieza el video
    v.addEventListener('play', function () {
      if (typeof window.kpPausePlayer === 'function') {
        try { window.kpPausePlayer(); } catch (e) {}
      }
    });

    // Botón "Cambiar a solo audio" / "Mostrar video" con sincronización de posición
    if (b) {
      b.addEventListener('click', function () {
        const isHidden = v.style.display === 'none';
        if (!isHidden) {
          // Pasando a modo solo audio
          const wasPlaying = !v.paused;
          const pos = isFinite(v.currentTime) ? v.currentTime : 0;
          try { v.pause(); } catch (e) {}
          v.style.display = 'none';
          b.textContent = 'Mostrar video';
          if (wasPlaying) {
            const playBtn = document.querySelector('[data-kp-play]');
            if (playBtn) playBtn.click();
          }
          if (pos > 0 && typeof window.kpSeekPlayer === 'function') {
            window.kpSeekPlayer(pos);
          }
        } else {
          // Volviendo a modo video
          const pos = (typeof window.kpGetPlayerTime === 'function') ? window.kpGetPlayerTime() : 0;
          if (typeof window.kpPausePlayer === 'function') {
            try { window.kpPausePlayer(); } catch (e) {}
          }
          v.style.display = 'block';
          b.textContent = 'Cambiar a solo audio';
          if (pos > 0) {
            const applySeek = function () {
              try { v.currentTime = pos; } catch (e) {}
            };
            if (v.readyState >= 1) applySeek();
            else v.addEventListener('loadedmetadata', applySeek, { once: true });
          }
        }
      });
    }
  }

  window.kpInitVideoPlayer = initVideoPlayer;

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initVideoPlayer);
  } else {
    initVideoPlayer();
  }
})();
