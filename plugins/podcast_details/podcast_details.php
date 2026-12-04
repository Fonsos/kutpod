<?php
// ============================================================================
// plugins/podcast_details/podcast_details.php — Estadísticas editoriales y técnicas por podcast
// ============================================================================

if (!defined('KUTPOD_PLUGIN_PODCAST_DETAILS')) {
  define('KUTPOD_PLUGIN_PODCAST_DETAILS', true);
}

/**
 * Formatea una duración en segundos como "103h 15m" o "07 min".
 */
function kp_pd_format_duration(int $secs, bool $compactMinutes = false): string {
  if ($secs <= 0) return '0 min';
  $hours = intdiv($secs, 3600);
  $mins = intdiv($secs % 3600, 60);
  if ($compactMinutes && $hours === 0) {
    return sprintf('%02d min', max(1, $mins));
  }
  if ($hours > 0) {
    return number_format($hours) . 'h ' . sprintf('%02dm', $mins);
  }
  return max(1, $mins) . ' min';
}

/**
 * Formatea bytes en KB / MB / GB.
 */
function kp_pd_format_bytes(int $bytes): string {
  if ($bytes <= 0) return '0 MB';
  if ($bytes >= 1073741824) return round($bytes / 1073741824, 2) . ' GB';
  if ($bytes >= 1048576) return round($bytes / 1048576, 1) . ' MB';
  return round($bytes / 1024, 0) . ' KB';
}

/**
 * Calcula todas las métricas estilo PodcastDetails para un podcast.
 */
function kp_podcast_details_compute(array $podcast, array $episodes): array {
  $epCount = count($episodes);
  $meta = !empty($podcast['meta_json']) ? (json_decode((string)$podcast['meta_json'], true) ?: []) : [];

  $totalDuration = 0;
  $durationCount = 0;
  $totalBytes = 0;
  $bytesCount = 0;
  $minBytes = null;
  $maxBytes = 0;

  $bitrates = [];
  $bitrateBuckets = ['<= 64 kbps' => 0, '96–128 kbps' => 0, '160–192 kbps' => 0, '256+ kbps' => 0];
  $mimeCounts = [];
  $typeCounts = ['full' => 0, 'trailer' => 0, 'bonus' => 0];
  $explicitCounts = ['clean' => 0, 'explicit' => 0];

  $weekdayCounts = array_fill(1, 7, 0); // 1=Lun .. 7=Dom
  $monthCounts = array_fill(1, 12, 0);  // 1=Ene .. 12=Dic
  $seasonStats = [];
  $dayHeatmap = [];
  $wordCounts = [];

  $firstTs = null;
  $lastTs = null;
  $timestamps = [];

  $chaptersCount = 0;
  $transcriptsCount = 0;
  $epCoversCount = 0;
  $numberedCount = 0;
  $personsCount = 0;
  $locationsCount = 0;

  static $stopWords = [
    'para','como','pero','este','esta','esto','estos','estas','sobre','entre','desde','hasta','donde','cuando','quien','cual',
    'unos','unas','unos','todo','toda','todos','todas','tiene','tienen','hacer','puede','pueden','estar','siendo','sido',
    'porque','aunque','mientras','entonces','despues','antes','ahora','siempre','nunca','tambien','solo','mas','menos','muy',
    'with','from','that','this','these','those','about','into','over','under','after','before','where','when','which','what',
    'your','their','there','here','have','has','had','will','would','could','should','just','more','most','some','such','than',
    'episodio','episode','capítulo','capitulo','podcast','programa','especial','parte','part'
  ];
  $stopSet = array_flip($stopWords);

  foreach ($episodes as $ep) {
    $dur = (int)($ep['duration_secs'] ?? 0);
    if ($dur > 0) {
      $totalDuration += $dur;
      $durationCount++;
    }

    $bytes = (int)($ep['audio_bytes'] ?? 0);
    if ($bytes > 0) {
      $totalBytes += $bytes;
      $bytesCount++;
      $minBytes = $minBytes === null ? $bytes : min($minBytes, $bytes);
      $maxBytes = max($maxBytes, $bytes);
    }

    if ($dur > 0 && $bytes > 0) {
      $kbps = (int)round(($bytes * 8) / $dur / 1000);
      if ($kbps > 0 && $kbps < 2000) {
        $bitrates[] = $kbps;
        if ($kbps <= 64) $bitrateBuckets['<= 64 kbps']++;
        elseif ($kbps <= 128) $bitrateBuckets['96–128 kbps']++;
        elseif ($kbps <= 192) $bitrateBuckets['160–192 kbps']++;
        else $bitrateBuckets['256+ kbps']++;
      }
    }

    $mime = strtolower(trim((string)($ep['audio_mime'] ?? '')));
    if ($mime === '' && !empty($ep['audio_url'])) {
      $ext = strtolower(pathinfo((string)parse_url((string)$ep['audio_url'], PHP_URL_PATH), PATHINFO_EXTENSION));
      $mime = match ($ext) {
        'mp3' => 'audio/mpeg',
        'm4a', 'mp4' => 'audio/mp4',
        'ogg', 'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        default => $ext ? "audio/$ext" : 'unknown',
      };
    }
    if ($mime !== '') {
      $mimeCounts[$mime] = ($mimeCounts[$mime] ?? 0) + 1;
    }

    $epType = $ep['ep_type'] ?? 'full';
    if (!isset($typeCounts[$epType])) $typeCounts[$epType] = 0;
    $typeCounts[$epType]++;

    $par = ($ep['parental'] ?? 'clean') === 'explicit' ? 'explicit' : 'clean';
    $explicitCounts[$par]++;

    $pubRaw = $ep['published_at'] ?: ($ep['created_at'] ?? '');
    if ($pubRaw) {
      $ts = strtotime((string)$pubRaw);
      if ($ts) {
        $timestamps[] = $ts;
        $firstTs = $firstTs === null ? $ts : min($firstTs, $ts);
        $lastTs = $lastTs === null ? $ts : max($lastTs, $ts);

        $dow = (int)date('N', $ts);
        $mon = (int)date('n', $ts);
        $weekdayCounts[$dow]++;
        $monthCounts[$mon]++;

        $dayKey = date('Y-m-d', $ts);
        $dayHeatmap[$dayKey] = ($dayHeatmap[$dayKey] ?? 0) + 1;
      }
    }

    $season = !empty($ep['season']) ? ('T' . (int)$ep['season']) : __('pd_no_season', 'Sin temporada');
    if (!isset($seasonStats[$season])) {
      $seasonStats[$season] = ['count' => 0, 'duration' => 0];
    }
    $seasonStats[$season]['count']++;
    $seasonStats[$season]['duration'] += $dur;

    if (!empty($ep['chapters_url'])) $chaptersCount++;
    if (!empty($ep['transcript_url'])) $transcriptsCount++;
    if (!empty($ep['cover']) && $ep['cover'] !== ($podcast['cover'] ?? '')) $epCoversCount++;
    if (!empty($ep['season']) || !empty($ep['number'])) $numberedCount++;
    if (!empty($ep['persons_json']) && $ep['persons_json'] !== '[]') $personsCount++;
    if (!empty($ep['location_name']) || !empty($ep['lat'])) $locationsCount++;

    // Nube de palabras del título
    $titleClean = mb_strtolower((string)($ep['title'] ?? ''), 'UTF-8');
    $tokens = preg_split('/[^\p{L}]+/u', $titleClean, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($tokens as $tok) {
      if (mb_strlen($tok, 'UTF-8') < 4) continue;
      if (isset($stopSet[$tok])) continue;
      $wordCounts[$tok] = ($wordCounts[$tok] ?? 0) + 1;
    }
  }

  arsort($wordCounts);
  $wordCloud = array_slice($wordCounts, 0, 32, true);
  arsort($mimeCounts);

  $avgDuration = $durationCount > 0 ? (int)round($totalDuration / $durationCount) : 0;
  $avgBytes = $bytesCount > 0 ? (int)round($totalBytes / $bytesCount) : 0;
  $avgBitrate = !empty($bitrates) ? (int)round(array_sum($bitrates) / count($bitrates)) : 0;

  $cadenceDays = 0;
  if ($firstTs && $lastTs && $epCount > 1) {
    $cadenceDays = max(1, (int)round((($lastTs - $firstTs) / 86400) / ($epCount - 1)));
  }

  $yearsActive = ($firstTs && $lastTs) ? max(1, (int)floor((($lastTs - $firstTs) / 86400) / 365.25)) : 0;
  $daysSinceLast = $lastTs ? (int)floor((time() - $lastTs) / 86400) : 9999;

  // Medallas estilo PodcastDetails
  $badges = [];
  if ($epCount >= 50) {
    $badges[] = ['icon' => 'mic', 'title' => __('pd_badge_powerhouse', 'Podcast Powerhouse'), 'desc' => $epCount . ' ' . __('pd_episodes_published', 'episodios publicados'), 'value' => (string)$epCount];
  }
  if ($yearsActive >= 1) {
    $badges[] = ['icon' => 'calendar', 'title' => __('pd_badge_artisan', 'Audio Artisan'), 'desc' => $yearsActive . ' ' . ($yearsActive === 1 ? __('pd_year', 'año') : __('pd_years', 'años')) . ' ' . __('pd_creating_audio', 'creando audio'), 'value' => $yearsActive . 'y'];
  }
  if (!empty($meta['funding_url']) || !empty($podcast['premium'])) {
    $badges[] = ['icon' => 'heart', 'title' => __('pd_badge_funding', 'Funding Fidelity'), 'desc' => __('pd_badge_funding_desc', 'Acepta apoyo o financiación de oyentes'), 'value' => '★'];
  }
  if ($chaptersCount > 0) {
    $badges[] = ['icon' => 'layers', 'title' => __('pd_badge_chapters', 'Chapter Champion'), 'desc' => __('pd_badge_chapters_desc', 'Usa capítulos en episodios'), 'value' => (string)$chaptersCount];
  }
  if ($epCoversCount > 0) {
    $badges[] = ['icon' => 'image', 'title' => __('pd_badge_covers', 'Cover Artist'), 'desc' => __('pd_badge_covers_desc', 'Usa portadas propias por episodio'), 'value' => (string)$epCoversCount];
  }
  if ($numberedCount > 0) {
    $badges[] = ['icon' => 'hash', 'title' => __('pd_badge_numbered', 'Numbered Narrative'), 'desc' => __('pd_badge_numbered_desc', 'Numeración estructurada de temporadas/episodios'), 'value' => '#'];
  }
  if ($transcriptsCount > 0) {
    $badges[] = ['icon' => 'file-text', 'title' => __('pd_badge_transcripts', 'Transcript Trailblazer'), 'desc' => __('pd_badge_transcripts_desc', 'Incluye transcripciones'), 'value' => (string)$transcriptsCount];
  }
  if ($locationsCount > 0) {
    $badges[] = ['icon' => 'globe', 'title' => __('pd_badge_location', 'Location Scout'), 'desc' => __('pd_badge_location_desc', 'Incluye geolocalización Podcasting 2.0'), 'value' => (string)$locationsCount];
  }

  $p20Features = [
    ['label' => 'podcast:guid',               'ok' => !empty($podcast['guid'])],
    ['label' => 'podcast:funding',            'ok' => !empty($meta['funding_url']) || !empty($podcast['premium'])],
    ['label' => 'podcast:chapters',           'ok' => $chaptersCount > 0,     'count' => $chaptersCount],
    ['label' => 'podcast:transcript',         'ok' => $transcriptsCount > 0,  'count' => $transcriptsCount],
    ['label' => 'podcast:person',             'ok' => $personsCount > 0,      'count' => $personsCount],
    ['label' => 'podcast:location',           'ok' => $locationsCount > 0,    'count' => $locationsCount],
    ['label' => 'podcast:season / episode',   'ok' => $numberedCount > 0,     'count' => $numberedCount],
    ['label' => 'podcast:license',            'ok' => !empty($podcast['license'])],
    ['label' => __('pd_p20_ep_art', 'Artwork por episodio'), 'ok' => $epCoversCount > 0, 'count' => $epCoversCount],
    ['label' => __('pd_p20_fedi', 'Fediverso (ActivityPub)'), 'ok' => !empty($podcast['federate'])],
  ];

  return [
    'ep_count'        => $epCount,
    'total_duration'  => $totalDuration,
    'avg_duration'    => $avgDuration,
    'cadence_days'    => $cadenceDays,
    'first_ts'        => $firstTs,
    'last_ts'         => $lastTs,
    'days_since_last' => $daysSinceLast,
    'years_active'    => $yearsActive,
    'total_bytes'     => $totalBytes,
    'avg_bytes'       => $avgBytes,
    'min_bytes'       => $minBytes ?? 0,
    'max_bytes'       => $maxBytes,
    'avg_bitrate'     => $avgBitrate,
    'bitrate_buckets' => $bitrateBuckets,
    'mime_counts'     => $mimeCounts,
    'type_counts'     => $typeCounts,
    'explicit_counts' => $explicitCounts,
    'weekday_counts'  => $weekdayCounts,
    'month_counts'    => $monthCounts,
    'season_stats'    => $seasonStats,
    'day_heatmap'     => $dayHeatmap,
    'word_cloud'      => $wordCloud,
    'badges'          => $badges,
    'p20_features'    => $p20Features,
  ];
}

/**
 * Renderiza el panel completo de la pestaña "Detalles" en Estadísticas.
 */
function kp_podcast_details_render_panel(array $podcasts, string $range, string $active_tab): void {
  $selectedId = isset($_GET['pod']) ? (int)$_GET['pod'] : 0;
  $selectedPodcast = null;
  foreach ($podcasts as $p) {
    if ((int)$p['id'] === $selectedId) {
      $selectedPodcast = $p;
      break;
    }
  }
  if (!$selectedPodcast && !empty($podcasts)) {
    $selectedPodcast = $podcasts[0];
  }

  $isActive = ($active_tab === 'details');
  echo '<div id="panel-details" class="stats-tab-panel ' . ($isActive ? 'active' : '') . '">';

  if (!$selectedPodcast) {
    echo '<div class="card card-lg" style="padding:48px;text-align:center"><div class="muted">' . __('pd_no_podcasts', 'No hay podcasts disponibles para analizar.') . '</div></div>';
    echo '</div>';
    return;
  }

  $episodes = kp_q(
    "SELECT id, slug, title, season, number, ep_type, parental, audio_url, audio_bytes, audio_mime, duration_secs, cover, location_name, lat, transcript_url, chapters_url, persons_json, status, published_at, created_at
       FROM episodes
      WHERE podcast_id = ? AND COALESCE(status, 'published') = 'published'
      ORDER BY COALESCE(published_at, created_at) DESC",
    [(int)$selectedPodcast['id']]
  );

  $pd = kp_podcast_details_compute($selectedPodcast, $episodes);
  $epCount = max(1, $pd['ep_count']);

  $weekdayNames = [
    1 => __('pd_day_mon', 'Lun'), 2 => __('pd_day_tue', 'Mar'), 3 => __('pd_day_wed', 'Mié'),
    4 => __('pd_day_thu', 'Jue'), 5 => __('pd_day_fri', 'Vie'), 6 => __('pd_day_sat', 'Sáb'),
    7 => __('pd_day_sun', 'Dom')
  ];
  $monthNames = [
    1 => __('pd_mon_1', 'Ene'), 2 => __('pd_mon_2', 'Feb'), 3 => __('pd_mon_3', 'Mar'),
    4 => __('pd_mon_4', 'Abr'), 5 => __('pd_mon_5', 'May'), 6 => __('pd_mon_6', 'Jun'),
    7 => __('pd_mon_7', 'Jul'), 8 => __('pd_mon_8', 'Ago'), 9 => __('pd_mon_9', 'Sep'),
    10 => __('pd_mon_10', 'Oct'), 11 => __('pd_mon_11', 'Nov'), 12 => __('pd_mon_12', 'Dic')
  ];

  $statusLabel = $pd['days_since_last'] <= 35
    ? __('pd_status_active', 'Activo')
    : ($pd['days_since_last'] <= 120 ? __('pd_status_regular', 'Pausado') : __('pd_status_inactive', 'Inactivo'));
  $statusColor = $pd['days_since_last'] <= 35 ? '#10b981' : ($pd['days_since_last'] <= 120 ? '#f59e0b' : 'var(--text-3)');

  ?>
  <style>
    .pd-hero { display:flex; gap:20px; align-items:flex-start; justify-content:space-between; flex-wrap:wrap; }
    .pd-hero-main { display:flex; gap:18px; align-items:flex-start; flex:1; min-width:260px; }
    .pd-cover { width:96px; height:96px; border-radius:14px; object-fit:cover; border:1px solid var(--border); flex-shrink:0; background:var(--surface-2); }
    .pd-badges { display:flex; flex-wrap:wrap; gap:8px; margin-top:14px; }
    .pd-badge-item { display:inline-flex; align-items:center; gap:7px; padding:6px 11px; border-radius:999px; background:var(--surface-2); border:1px solid var(--border); font-size:12px; font-weight:600; color:var(--text-1); }
    .pd-badge-val { font-size:11px; padding:1px 6px; border-radius:999px; background:rgba(124,92,255,0.18); color:var(--accent); }
    .pd-kpi-row { display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:14px; margin-top:20px; }
    .pd-kpi-box { background:var(--surface-2); border:1px solid var(--border); border-radius:12px; padding:14px 16px; display:flex; align-items:center; gap:12px; }
    .pd-kpi-pill { background:var(--accent); color:#fff; font-weight:800; font-size:15px; padding:6px 12px; border-radius:999px; white-space:nowrap; font-variant-numeric:tabular-nums; }
    .pd-heatmap { display:grid; grid-template-columns:repeat(53, minmax(0, 1fr)); gap:3px; margin-top:10px; }
    .pd-hm-col { display:grid; grid-template-rows:repeat(7, 11px); gap:3px; }
    .pd-hm-cell { border-radius:2px; background:var(--surface-2); border:1px solid rgba(255,255,255,0.03); }
    .pd-hm-l1 { background:rgba(124,92,255,0.38); }
    .pd-hm-l2 { background:rgba(124,92,255,0.68); }
    .pd-hm-l3 { background:var(--accent); }
    .pd-wordcloud { display:flex; flex-wrap:wrap; gap:8px 12px; align-items:baseline; line-height:1.35; padding:8px 0; }
    .pd-word { display:inline-block; color:var(--text-1); font-weight:700; transition:color .15s; }
    .pd-word:hover { color:var(--accent); }
    .pd-p20-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(210px, 1fr)); gap:10px; }
    .pd-p20-item { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:10px 12px; border-radius:10px; border:1px solid var(--border); background:var(--surface-2); font-size:12.5px; }
    .pd-p20-item.off { opacity:.55; }
    @media (max-width:768px) { .pd-heatmap { overflow-x:auto; grid-template-columns:repeat(53, 10px); } }
  </style>

  <!-- Selector de podcast + Hero -->
  <div class="card card-lg" style="padding:24px;margin-bottom:20px">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--border)">
      <div>
        <div class="card-title" style="margin:0"><?= __('pd_panel_title', 'Detalles del Podcast') ?></div>
        <div class="help" style="margin-top:4px"><?= __('pd_panel_sub', 'Radiografía editorial, calendario de publicación, calidad de audio y Podcasting 2.0') ?></div>
      </div>
      <div class="row" style="gap:8px;align-items:center">
        <label for="pd-podcast-select" class="muted" style="font-size:12.5px"><?= __('pd_select_podcast', 'Podcast:') ?></label>
        <select id="pd-podcast-select" class="input" style="min-width:220px;max-width:320px;height:36px" onchange="window.location.href='/admin/analytics?range=<?= e($range) ?>&tab=details&pod=' + encodeURIComponent(this.value)">
          <?php foreach ($podcasts as $p): ?>
            <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === (int)$selectedPodcast['id'] ? 'selected' : '' ?>><?= e($p['title']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div class="pd-hero">
      <div class="pd-hero-main">
        <?php if (!empty($selectedPodcast['cover'])): ?>
          <img class="pd-cover" src="<?= e($selectedPodcast['cover']) ?>" alt="<?= e($selectedPodcast['title']) ?>">
        <?php endif; ?>
        <div style="min-width:0;flex:1">
          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <h2 style="margin:0;font-size:22px;font-weight:800"><?= e($selectedPodcast['title']) ?></h2>
            <span style="font-size:11.5px;font-weight:700;padding:3px 9px;border-radius:999px;border:1px solid <?= $statusColor ?>;color:<?= $statusColor ?>"><?= e($statusLabel) ?></span>
          </div>
          <?php if (!empty($selectedPodcast['author']) || !empty($selectedPodcast['category']) || !empty($selectedPodcast['language'])): ?>
            <div class="muted" style="font-size:13px;margin-top:4px">
              <?= e($selectedPodcast['author'] ?: '—') ?>
              <?php if (!empty($selectedPodcast['category'])): ?> · <?= e($selectedPodcast['category']) ?><?php endif; ?>
              <?php if (!empty($selectedPodcast['language'])): ?> · <?= strtoupper(e($selectedPodcast['language'])) ?><?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if ($pd['first_ts'] && $pd['last_ts']): ?>
            <div class="muted" style="font-size:12.5px;margin-top:6px">
              <?= __('pd_first_ep', 'Primer episodio:') ?> <strong><?= e(date('d/m/Y', $pd['first_ts'])) ?></strong>
              · <?= __('pd_last_ep', 'Último:') ?> <strong><?= e(date('d/m/Y', $pd['last_ts'])) ?></strong>
            </div>
          <?php endif; ?>
          <?php if (!empty($pd['badges'])): ?>
            <div class="pd-badges">
              <?php foreach ($pd['badges'] as $b): ?>
                <span class="pd-badge-item" title="<?= e($b['desc']) ?>">
                  <?= icon($b['icon'], 14) ?>
                  <span><?= e($b['title']) ?></span>
                  <span class="pd-badge-val"><?= e($b['value']) ?></span>
                </span>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="pd-kpi-row">
      <div class="pd-kpi-box">
        <span class="pd-kpi-pill"><?= number_format($pd['ep_count']) ?></span>
        <span style="font-size:13px;font-weight:600"><?= __('pd_kpi_episodes', 'episodios') ?></span>
      </div>
      <div class="pd-kpi-box">
        <span class="pd-kpi-pill"><?= e(kp_pd_format_duration($pd['avg_duration'], true)) ?></span>
        <span style="font-size:13px;font-weight:600"><?= __('pd_kpi_avg_dur', 'duración media') ?></span>
      </div>
      <div class="pd-kpi-box">
        <span class="pd-kpi-pill"><?= e(kp_pd_format_duration($pd['total_duration'])) ?></span>
        <span style="font-size:13px;font-weight:600"><?= __('pd_kpi_total_dur', 'duración total') ?></span>
      </div>
      <div class="pd-kpi-box">
        <span class="pd-kpi-pill"><?= $pd['cadence_days'] > 0 ? ($pd['cadence_days'] . 'd') : '—' ?></span>
        <span style="font-size:13px;font-weight:600"><?= __('pd_kpi_cadence', 'cada publicación') ?></span>
      </div>
    </div>
  </div>

  <!-- Calendario (Heatmap 52 semanas) -->
  <div class="card card-lg" style="padding:24px;margin-bottom:20px">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px">
      <div>
        <div class="card-title"><?= __('pd_calendar_title', 'Calendario de publicación') ?></div>
        <div class="help" style="margin-top:4px"><?= __('pd_calendar_sub', 'Actividad de los últimos 12 meses (52 semanas)') ?></div>
      </div>
    </div>
    <div class="pd-heatmap" aria-label="Activity heatmap">
      <?php
        $endMonday = strtotime('monday this week');
        $startDay = strtotime('-52 weeks', $endMonday);
        for ($w = 0; $w < 53; $w++) {
          echo '<div class="pd-hm-col">';
          for ($d = 0; $d < 7; $d++) {
            $cellTs = strtotime("+$w weeks +$d days", $startDay);
            $key = date('Y-m-d', $cellTs);
            $cnt = $pd['day_heatmap'][$key] ?? 0;
            $cls = $cnt >= 3 ? 'pd-hm-l3' : ($cnt === 2 ? 'pd-hm-l2' : ($cnt === 1 ? 'pd-hm-l1' : ''));
            $tip = $key . ($cnt > 0 ? " · $cnt ep." : '');
            echo '<div class="pd-hm-cell ' . $cls . '" title="' . e($tip) . '"></div>';
          }
          echo '</div>';
        }
      ?>
    </div>
  </div>

  <!-- Día de la semana + Mes + Temporadas -->
  <div class="stats-two-col" style="margin-bottom:20px">
    <div class="stats-col">
      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_weekday_title', 'Día de la semana') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_weekday_sub', 'Distribución de publicaciones por día') ?></div>
        <div class="col" style="gap:10px">
          <?php foreach ($pd['weekday_counts'] as $dow => $cnt):
            echo kp_stat_bar_row($weekdayNames[$dow], (int)$cnt, $epCount);
          endforeach; ?>
        </div>
      </div>

      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_seasons_title', 'Temporadas') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_seasons_sub', 'Episodios y duración acumulada por temporada') ?></div>
        <div class="col" style="gap:10px">
          <?php foreach (array_slice($pd['season_stats'], 0, 10, true) as $sName => $sInfo):
            echo kp_stat_bar_row((string)$sName, (int)$sInfo['count'], $epCount, ['sub' => kp_pd_format_duration((int)$sInfo['duration'])]);
          endforeach; ?>
        </div>
      </div>
    </div>

    <div class="stats-col">
      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_month_title', 'Mes del año') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_month_sub', 'Estacionalidad histórica por mes') ?></div>
        <div class="col" style="gap:10px">
          <?php foreach ($pd['month_counts'] as $m => $cnt):
            echo kp_stat_bar_row($monthNames[$m], (int)$cnt, $epCount);
          endforeach; ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Nube de palabras + Tipos & Explícito -->
  <div class="stats-two-col" style="margin-bottom:20px">
    <div class="stats-col">
      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_wordcloud_title', 'Nube de palabras en títulos') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_wordcloud_sub', 'Términos más repetidos en los títulos de episodios') ?></div>
        <?php if (empty($pd['word_cloud'])): ?>
          <div class="muted" style="padding:18px 0"><?= __('pd_no_words', 'Sin suficientes palabras para analizar.') ?></div>
        <?php else:
          $maxW = max($pd['word_cloud']);
          $minW = min($pd['word_cloud']);
          $span = max(1, $maxW - $minW);
        ?>
          <div class="pd-wordcloud">
            <?php foreach ($pd['word_cloud'] as $word => $cnt):
              $scale = ($cnt - $minW) / $span;
              $px = (int)round(13 + $scale * 17);
              $opacity = round(0.65 + $scale * 0.35, 2);
            ?>
              <span class="pd-word" style="font-size:<?= $px ?>px;opacity:<?= $opacity ?>" title="<?= e($word . ': ' . $cnt) ?>"><?= e($word) ?></span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="stats-col">
      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_types_title', 'Tipos y clasificación') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_types_sub', 'Formato editorial y etiqueta explícita') ?></div>
        <div class="col" style="gap:10px;margin-bottom:18px">
          <?php
            $typeLabels = ['full' => __('pd_type_full', 'Completo (Full)'), 'trailer' => __('pd_type_trailer', 'Tráiler'), 'bonus' => __('pd_type_bonus', 'Extra (Bonus)')];
            foreach ($pd['type_counts'] as $t => $cnt) {
              if ($cnt > 0 || $t === 'full') echo kp_stat_bar_row($typeLabels[$t] ?? ucfirst($t), (int)$cnt, $epCount);
            }
          ?>
        </div>
        <div style="border-top:1px solid var(--border);padding-top:14px" class="col" style="gap:10px">
          <?php
            echo kp_stat_bar_row(__('pd_explicit_clean', 'Apto para todos (Clean)'), (int)$pd['explicit_counts']['clean'], $epCount);
            echo kp_stat_bar_row(__('pd_explicit_yes', 'Explícito'), (int)$pd['explicit_counts']['explicit'], $epCount);
          ?>
        </div>
      </div>
    </div>
  </div>

  <!-- Audio: Tamaño, Calidad y Tipo -->
  <div class="stats-two-col" style="margin-bottom:20px">
    <div class="stats-col">
      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_audio_size_title', 'Tamaño del audio') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_audio_size_sub', 'Peso total y promedio de los archivos multimedia') ?></div>
        <div class="stat-grid" style="grid-template-columns:repeat(2, minmax(0, 1fr));gap:12px">
          <?= stat_card(__('pd_size_total', 'Total acumulado'), kp_pd_format_bytes($pd['total_bytes']), '') ?>
          <?= stat_card(__('pd_size_avg', 'Promedio / episodio'), kp_pd_format_bytes($pd['avg_bytes']), '') ?>
          <?= stat_card(__('pd_size_min', 'Más ligero'), kp_pd_format_bytes($pd['min_bytes']), '') ?>
          <?= stat_card(__('pd_size_max', 'Más pesado'), kp_pd_format_bytes($pd['max_bytes']), '') ?>
        </div>
      </div>
    </div>

    <div class="stats-col">
      <div class="card card-lg" style="padding:24px">
        <div class="card-title"><?= __('pd_audio_quality_title', 'Calidad y formato de audio') ?></div>
        <div class="help" style="margin-top:4px;margin-bottom:14px">
          <?= __('pd_audio_quality_sub', 'Bitrate estimado promedio:') ?> <strong><?= $pd['avg_bitrate'] > 0 ? ($pd['avg_bitrate'] . ' kbps') : '—' ?></strong>
        </div>
        <div class="col" style="gap:10px;margin-bottom:16px">
          <?php
            $qTotal = max(1, array_sum($pd['bitrate_buckets']));
            foreach ($pd['bitrate_buckets'] as $bLabel => $cnt) {
              if ($cnt > 0) echo kp_stat_bar_row($bLabel, (int)$cnt, $qTotal);
            }
          ?>
        </div>
        <?php if (!empty($pd['mime_counts'])): ?>
          <div style="border-top:1px solid var(--border);padding-top:14px" class="col">
            <?php foreach ($pd['mime_counts'] as $mime => $cnt):
              echo kp_stat_bar_row($mime, (int)$cnt, $epCount);
            endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Funciones Podcasting 2.0 -->
  <div class="card card-lg" style="padding:24px">
    <div class="card-title"><?= __('pd_p20_title', 'Funciones Podcasting 2.0') ?></div>
    <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_p20_sub', 'Etiquetas y capacidades modernas detectadas en el feed y episodios') ?></div>
    <div class="pd-p20-grid">
      <?php foreach ($pd['p20_features'] as $f): ?>
        <div class="pd-p20-item <?= $f['ok'] ? '' : 'off' ?>">
          <span style="font-weight:600"><?= e($f['label']) ?></span>
          <?php if ($f['ok']): ?>
            <span style="color:#10b981;font-weight:700"><?= isset($f['count']) ? ('✓ ' . (int)$f['count']) : '✓' ?></span>
          <?php else: ?>
            <span class="muted">—</span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php
  echo '</div>';
}
