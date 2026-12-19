(function () {
  'use strict';

  function initVideoPlayer() {
    const v = document.getElementById('kp-video-player');
    const b = document.getElementById('kp-toggle-mode');
    if (!v || v.dataset.vpBound === '1') return;
    v.dataset.vpBound = '1';

    const hlsUrl = v.getAttribute('data-hls') || '';
    const mp4Url = v.getAttribute('data-mp4') || '';

    // Usar MP4 directo por defecto para máxima compatibilidad, o HLS nativo / hls.js si está disponible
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
    } else if (mp4Url) {
      v.src = mp4Url;
    }

    // Pausar el reproductor persistente de audio cuando empieza el video
    v.addEventListener('play', function () {
      if (typeof window.kpPausePlayer === 'function') {
        try { window.kpPausePlayer(); } catch (e) {}
      }
    });

    // Botón "Cambiar a solo audio" / "Mostrar video"
    if (b) {
      b.addEventListener('click', function () {
        const isHidden = v.style.display === 'none';
        if (!isHidden) {
          // Pasando a modo solo audio
          const wasPlaying = !v.paused;
          try { v.pause(); } catch (e) {}
          v.style.display = 'none';
          b.textContent = 'Mostrar video';
          if (wasPlaying) {
            const playBtn = document.querySelector('[data-kp-play]');
            if (playBtn) playBtn.click();
          }
        } else {
          // Volviendo a modo video
          if (typeof window.kpPausePlayer === 'function') {
            try { window.kpPausePlayer(); } catch (e) {}
          }
          v.style.display = 'block';
          b.textContent = 'Cambiar a solo audio';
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
