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
 * Redondea un bitrate estimado en kbps al estándar MP3/AAC más cercano.
 */
function kp_pd_snap_bitrate(int $kbps): string {
  static $standards = [32, 48, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320];
  $best = $standards[0];
  $bestDiff = PHP_INT_MAX;
  foreach ($standards as $std) {
    $diff = abs($kbps - $std);
    if ($diff < $bestDiff) {
      $bestDiff = $diff;
      $best = $std;
    }
  }
  return $best . ' Kbps';
}

/**
 * Clasifica el tamaño de un archivo de audio en cubetas estilo PodcastDetails.
 */
function kp_pd_size_bucket(int $bytes): string {
  $mb = $bytes / 1048576;
  if ($mb <= 3.5) return '3 MB';
  if ($mb <= 7.5) return '5 MB';
  if ($mb <= 12.5) return '10 MB';
  if ($mb <= 17.5) return '15 MB';
  if ($mb <= 25) return '20 MB';
  if ($mb <= 35) return '30 MB';
  return '40 MB+';
}

/**
 * Calcula todas las métricas estilo PodcastDetails para un podcast.
 */
function kp_podcast_details_compute(array $podcast, array $episodes): array {
  $epCount = count($episodes);
  $meta = !empty($podcast['meta_json']) ? (json_decode((string)$podcast['meta_json'], true) ?: []) : [];
  $broadcastLinks = !empty($podcast['broadcast_links']) ? (json_decode((string)$podcast['broadcast_links'], true) ?: []) : [];

  $hasFunding = !empty($meta['funding_url']) || !empty($podcast['premium']);
  foreach ($broadcastLinks as $plat) {
    if (!empty($plat['visible']) && !empty($plat['link']) && ($plat['type'] ?? '') === 'funding') {
      $hasFunding = true;
      break;
    }
  }

  $totalDuration = 0;
  $durationCount = 0;

  $sizeBuckets = [];
  $qualityBuckets = [];
  $mimeCounts = [];
  $hostingCounts = [];
  $prefixCounts = [];
  $typeCounts = ['full' => 0, 'trailer' => 0, 'bonus' => 0];
  $explicitCounts = ['clean' => 0, 'explicit' => 0];

  $weekdayCounts = array_fill(1, 7, 0); // 1=Lun .. 7=Dom
  $monthCounts = array_fill(1, 12, 0);  // 1=Ene .. 12=Dic
  $seasonStats = [];
  $yearCounts = [];
  $dayHeatmap = [];
  $dayEpisodes = [];
  $wordCounts = [];
  $castMap = [];

  if (!empty($podcast['publisher'])) {
    $pubName = trim((string)$podcast['publisher']);
    $k = mb_strtolower($pubName, 'UTF-8');
    $castMap[$k] = ['name' => $pubName, 'role' => 'publisher', 'avatar' => '', 'url' => '', 'count' => 0, 'channel' => true];
  }
  if (!empty($podcast['author'])) {
    $authName = trim((string)$podcast['author']);
    $k = mb_strtolower($authName, 'UTF-8');
    if (!isset($castMap[$k])) {
      $castMap[$k] = ['name' => $authName, 'role' => 'host', 'avatar' => '', 'url' => '', 'count' => 0, 'channel' => true];
    }
  }

  $firstTs = null;
  $lastTs = null;

  $chaptersCount = 0;
  $transcriptsCount = 0;
  $epCoversCount = 0;
  $numberedCount = 0;
  $personsCount = 0;
  $locationsCount = 0;

  static $stopWords = [
    'para','como','pero','este','esta','esto','estos','estas','sobre','entre','desde','hasta','donde','cuando','quien','cual',
    'unos','unas','todo','toda','todos','todas','tiene','tienen','hacer','puede','pueden','estar','siendo','sido',
    'porque','aunque','mientras','entonces','despues','antes','ahora','siempre','nunca','tambien','solo','mas','menos','muy',
    'with','from','that','this','these','those','about','into','over','under','after','before','where','when','which','what',
    'your','their','there','here','have','has','had','will','would','could','should','just','more','most','some','such','than',
    'episodio','episode','capítulo','capitulo','podcast','programa','especial','parte','part'
  ];
  $stopSet = array_flip($stopWords);

  $siteHost = parse_url((string)(function_exists('base_url') ? base_url() : ''), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost');

  foreach ($episodes as $ep) {
    $dur = (int)($ep['duration_secs'] ?? 0);
    if ($dur > 0) {
      $totalDuration += $dur;
      $durationCount++;
    }

    $bytes = (int)($ep['audio_bytes'] ?? 0);
    if ($bytes > 0) {
      $sb = kp_pd_size_bucket($bytes);
      $sizeBuckets[$sb] = ($sizeBuckets[$sb] ?? 0) + 1;
    }

    if ($dur > 0 && $bytes > 0) {
      $kbps = (int)round(($bytes * 8) / $dur / 1000);
      if ($kbps > 0 && $kbps < 2000) {
        $qLabel = kp_pd_snap_bitrate($kbps);
        $qualityBuckets[$qLabel] = ($qualityBuckets[$qLabel] ?? 0) + 1;
      }
    }

    $mime = strtolower(trim((string)($ep['audio_mime'] ?? '')));
    $audioUrl = (string)($ep['audio_url'] ?? '');
    if ($mime === '' && $audioUrl !== '') {
      $ext = strtolower(pathinfo((string)parse_url($audioUrl, PHP_URL_PATH), PATHINFO_EXTENSION));
      $mime = match ($ext) {
        'mp3' => 'audio/mpeg',
        'm4a', 'mp4' => 'audio/mp4',
        'ogg', 'opus' => 'audio/ogg',
        'wav' => 'audio/wav',
        default => $ext ? "audio/$ext" : '',
      };
    }
    if ($mime !== '') {
      $shortMime = match (true) {
        str_contains($mime, 'mpeg') || str_contains($mime, 'mp3') => 'MPEG',
        str_contains($mime, 'mp4') || str_contains($mime, 'm4a') || str_contains($mime, 'aac') => 'MP4 / AAC',
        str_contains($mime, 'ogg') || str_contains($mime, 'opus') => 'OGG',
        str_contains($mime, 'wav') => 'WAV',
        default => strtoupper(preg_replace('#^(audio|video)/#', '', $mime)),
      };
      $mimeCounts[$shortMime] = ($mimeCounts[$shortMime] ?? 0) + 1;
    }

    if ($audioUrl !== '') {
      $host = parse_url($audioUrl, PHP_URL_HOST) ?: $siteHost;
      $hostingCounts[$host] = ($hostingCounts[$host] ?? 0) + 1;

      if (str_contains($audioUrl, 'op3.dev') || str_contains($audioUrl, '/r/')) {
        $prefixCounts['OP3'] = ($prefixCounts['OP3'] ?? 0) + 1;
      } elseif (str_contains($audioUrl, 'podtrac.com')) {
        $prefixCounts['Podtrac'] = ($prefixCounts['Podtrac'] ?? 0) + 1;
      } elseif (str_contains($audioUrl, 'chtbl.com')) {
        $prefixCounts['Chartable'] = ($prefixCounts['Chartable'] ?? 0) + 1;
      } else {
        $prefixCounts['OP3 (Feed)'] = ($prefixCounts['OP3 (Feed)'] ?? 0) + 1;
      }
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
        $firstTs = $firstTs === null ? $ts : min($firstTs, $ts);
        $lastTs = $lastTs === null ? $ts : max($lastTs, $ts);

        $yr = (int)date('Y', $ts);
        $yearCounts[$yr] = ($yearCounts[$yr] ?? 0) + 1;

        $dow = (int)date('N', $ts);
        $mon = (int)date('n', $ts);
        $weekdayCounts[$dow]++;
        $monthCounts[$mon]++;

        $dayKey = date('Y-m-d', $ts);
        $dayHeatmap[$dayKey] = ($dayHeatmap[$dayKey] ?? 0) + 1;
        $dayEpisodes[$dayKey][] = (string)($ep['title'] ?? '');
      }
    }

    if (!empty($ep['season'])) {
      $seasonKey = (int)$ep['season'];
      if (!isset($seasonStats[$seasonKey])) {
        $seasonStats[$seasonKey] = ['label' => __('pd_season_num', 'Temporada') . ' #' . $seasonKey, 'count' => 0, 'duration' => 0];
      }
      $seasonStats[$seasonKey]['count']++;
      $seasonStats[$seasonKey]['duration'] += $dur;
    }

    if (!empty($ep['chapters_url'])) $chaptersCount++;
    if (!empty($ep['transcript_url'])) $transcriptsCount++;
    if (!empty($ep['cover']) && $ep['cover'] !== ($podcast['cover'] ?? '')) $epCoversCount++;
    if (!empty($ep['season']) || !empty($ep['number'])) $numberedCount++;
    if (!empty($ep['persons_json']) && $ep['persons_json'] !== '[]') {
      $personsCount++;
      $epPersons = json_decode((string)$ep['persons_json'], true);
      if (is_array($epPersons)) {
        $seenEp = [];
        foreach ($epPersons as $pj) {
          $pName = trim((string)($pj['name'] ?? ''));
          if ($pName === '') continue;
          $pk = mb_strtolower($pName, 'UTF-8');
          if (isset($seenEp[$pk])) continue;
          $seenEp[$pk] = true;
          if (!isset($castMap[$pk])) {
            $castMap[$pk] = [
              'name' => $pName,
              'role' => trim((string)($pj['role'] ?? 'guest')),
              'avatar' => trim((string)($pj['avatar'] ?? '')),
              'url' => trim((string)($pj['url'] ?? '')),
              'count' => 0,
              'channel' => false,
            ];
          } else {
            if ($castMap[$pk]['avatar'] === '' && !empty($pj['avatar'])) $castMap[$pk]['avatar'] = trim((string)$pj['avatar']);
            if ($castMap[$pk]['url'] === '' && !empty($pj['url'])) $castMap[$pk]['url'] = trim((string)$pj['url']);
          }
          $castMap[$pk]['count']++;
        }
      }
    } elseif (!empty($ep['guest'])) {
      $gName = trim((string)$ep['guest']);
      if ($gName !== '') {
        $personsCount++;
        $gk = mb_strtolower($gName, 'UTF-8');
        if (!isset($castMap[$gk])) {
          $castMap[$gk] = ['name' => $gName, 'role' => 'guest', 'avatar' => '', 'url' => '', 'count' => 0, 'channel' => false];
        }
        $castMap[$gk]['count']++;
      }
    }
    if (!empty($ep['location_name']) || !empty($ep['lat'])) $locationsCount++;

    $titleClean = mb_strtolower((string)($ep['title'] ?? ''), 'UTF-8');
    $tokens = preg_split('/[^\p{L}]+/u', $titleClean, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($tokens as $tok) {
      if (mb_strlen($tok, 'UTF-8') < 4) continue;
      if (isset($stopSet[$tok])) continue;
      $wordCounts[$tok] = ($wordCounts[$tok] ?? 0) + 1;
    }
  }

  ksort($seasonStats);
  krsort($yearCounts);
  arsort($wordCounts);
  $wordCloud = array_slice($wordCounts, 0, 32, true);
  arsort($mimeCounts);
  arsort($hostingCounts);
  arsort($prefixCounts);

  // Ordenar cubetas de tamaño y calidad en orden lógico
  $sizeOrder = ['3 MB' => 1, '5 MB' => 2, '10 MB' => 3, '15 MB' => 4, '20 MB' => 5, '30 MB' => 6, '40 MB+' => 7];
  uksort($sizeBuckets, fn($a, $b) => ($sizeOrder[$a] ?? 99) <=> ($sizeOrder[$b] ?? 99));
  uksort($qualityBuckets, fn($a, $b) => (int)$a <=> (int)$b);

  $avgDuration = $durationCount > 0 ? (int)round($totalDuration / $durationCount) : 0;

  $cadenceDays = 0;
  if ($firstTs && $lastTs && $epCount > 1) {
    $cadenceDays = max(1, (int)round((($lastTs - $firstTs) / 86400) / ($epCount - 1)));
  }

  $yearsActive = ($firstTs && $lastTs) ? max(1, (int)floor((($lastTs - $firstTs) / 86400) / 365.25)) : 0;
  $daysSinceLast = $lastTs ? (int)floor((time() - $lastTs) / 86400) : 9999;

  // Medallas con iconos válidos en icon() de KutPod
  $badges = [];
  if ($epCount >= 50) {
    $badges[] = ['icon' => 'mic', 'title' => __('pd_badge_powerhouse', 'Podcast Powerhouse'), 'desc' => $epCount . ' ' . __('pd_episodes_published', 'episodios publicados'), 'value' => (string)$epCount];
  }
  if ($yearsActive >= 1) {
    $badges[] = ['icon' => 'award', 'title' => __('pd_badge_artisan', 'Audio Artisan'), 'desc' => $yearsActive . ' ' . ($yearsActive === 1 ? __('pd_year', 'año') : __('pd_years', 'años')) . ' ' . __('pd_creating_audio', 'creando audio'), 'value' => $yearsActive . 'y'];
  }
  if ($hasFunding) {
    $badges[] = ['icon' => 'star', 'title' => __('pd_badge_funding', 'Funding Fidelity'), 'desc' => __('pd_badge_funding_desc', 'Acepta apoyo o financiación de oyentes'), 'value' => '★'];
  }
  if ($chaptersCount > 0) {
    $badges[] = ['icon' => 'layers', 'title' => __('pd_badge_chapters', 'Chapter Champion'), 'desc' => __('pd_badge_chapters_desc', 'Usa capítulos en episodios'), 'value' => (string)$chaptersCount];
  }
  if ($epCoversCount > 0) {
    $badges[] = ['icon' => 'image', 'title' => __('pd_badge_covers', 'Cover Artist'), 'desc' => __('pd_badge_covers_desc', 'Usa portadas propias por episodio'), 'value' => (string)$epCoversCount];
  }
  if ($numberedCount > 0) {
    $badges[] = ['icon' => 'archive', 'title' => __('pd_badge_numbered', 'Numbered Narrative'), 'desc' => __('pd_badge_numbered_desc', 'Numeración estructurada de temporadas/episodios'), 'value' => '#'];
  }
  if ($transcriptsCount > 0) {
    $badges[] = ['icon' => 'file', 'title' => __('pd_badge_transcripts', 'Transcript Trailblazer'), 'desc' => __('pd_badge_transcripts_desc', 'Incluye transcripciones'), 'value' => (string)$transcriptsCount];
  }
  if ($locationsCount > 0 || !empty($podcast['location_name'])) {
    $badges[] = ['icon' => 'mapPin', 'title' => __('pd_badge_location', 'Location Scout'), 'desc' => __('pd_badge_location_desc', 'Incluye geolocalización Podcasting 2.0'), 'value' => $locationsCount > 0 ? (string)$locationsCount : '✓'];
  }

  $hasGuid = !empty($podcast['guid']);
  $hasLocation = ($locationsCount > 0) || !empty($podcast['location_name']) || !empty($podcast['lat']);
  $p20Features = [
    ['label' => 'podcast:guid',               'ok' => $hasGuid, 'detail' => $hasGuid ? substr((string)$podcast['guid'], 0, 8) . '…' : null],
    ['label' => 'podcast:funding',            'ok' => $hasFunding],
    ['label' => 'podcast:chapters',           'ok' => $chaptersCount > 0,     'count' => $chaptersCount],
    ['label' => 'podcast:transcript',         'ok' => $transcriptsCount > 0,  'count' => $transcriptsCount],
    ['label' => 'podcast:person',             'ok' => $personsCount > 0,      'count' => $personsCount],
    ['label' => 'podcast:location',           'ok' => $hasLocation,           'count' => $locationsCount ?: null],
    ['label' => 'podcast:season / episode',   'ok' => $numberedCount > 0,     'count' => $numberedCount],
    ['label' => 'podcast:license',            'ok' => !empty($podcast['license']), 'detail' => !empty($podcast['license']) ? (string)$podcast['license'] : null],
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
    'size_buckets'    => $sizeBuckets,
    'quality_buckets' => $qualityBuckets,
    'mime_counts'     => $mimeCounts,
    'hosting_counts'  => $hostingCounts,
    'prefix_counts'   => $prefixCounts,
    'type_counts'     => $typeCounts,
    'explicit_counts' => $explicitCounts,
    'weekday_counts'  => $weekdayCounts,
    'month_counts'    => $monthCounts,
    'season_stats'    => $seasonStats,
    'year_counts'     => $yearCounts,
    'day_heatmap'     => $dayHeatmap,
    'day_episodes'    => $dayEpisodes,
    'word_cloud'      => $wordCloud,
    'cast'            => array_values($castMap),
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

  // Cargar fila completa del podcast (analytics.php solo selecciona id, slug, title)
  try {
    $fullPod = kp_one("SELECT * FROM podcasts WHERE id = ?", [(int)$selectedPodcast['id']]);
    if ($fullPod) {
      $selectedPodcast = $fullPod;
    }
  } catch (Throwable $e) {}

  try {
    $allEpisodes = kp_q(
      "SELECT * FROM episodes WHERE podcast_id = ? ORDER BY id DESC",
      [(int)$selectedPodcast['id']]
    );
    $episodes = array_values(array_filter($allEpisodes, function ($ep) {
      return ($ep['status'] ?? 'published') === 'published';
    }));
  } catch (Throwable $e) {
    $episodes = [];
  }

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

  $availableYears = !empty($pd['year_counts']) ? array_keys($pd['year_counts']) : [(int)date('Y')];
  $maxYearCount = !empty($pd['year_counts']) ? max($pd['year_counts']) : 1;
  $maxWeekday = !empty($pd['weekday_counts']) ? max($pd['weekday_counts']) : 1;
  $maxMonth = !empty($pd['month_counts']) ? max($pd['month_counts']) : 1;
  $maxSeason = !empty($pd['season_stats']) ? max(array_column($pd['season_stats'], 'count')) : 1;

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
    .pd-years-strip { display:flex; flex-wrap:wrap; gap:8px; margin-top:12px; margin-bottom:14px; }
    .pd-year-btn { display:inline-flex; align-items:center; gap:6px; padding:6px 12px; border-radius:999px; border:1px solid var(--border); background:var(--surface-2); color:var(--text-2); font-size:12.5px; font-weight:600; cursor:pointer; transition:all .15s; }
    .pd-year-btn:hover { border-color:var(--accent); color:var(--text-1); }
    .pd-year-btn.active { background:var(--accent); border-color:var(--accent); color:#fff; }
    .pd-year-btn .pd-ycnt { font-size:11px; opacity:.85; }
    .pd-cal-row { display:flex; align-items:stretch; gap:8px; }
    .pd-cal-days { display:grid; grid-template-rows:repeat(7, 11px); gap:3px; font-size:9.5px; line-height:11px; font-weight:700; color:var(--text-3); text-align:right; width:12px; flex-shrink:0; user-select:none; }
    .pd-heatmap { flex:1; display:grid; grid-template-columns:repeat(53, minmax(0, 1fr)); gap:3px; min-width:0; }
    .pd-hm-col { display:grid; grid-template-rows:repeat(7, 11px); gap:3px; }
    .pd-hm-cell { border-radius:2px; background:var(--surface-2); border:1px solid rgba(255,255,255,0.03); cursor:default; }
    .pd-hm-cell.has-ep { cursor:pointer; }
    .pd-hm-l1 { background:rgba(124,92,255,0.45); }
    .pd-hm-l2 { background:rgba(124,92,255,0.72); }
    .pd-hm-l3 { background:var(--accent); }
    .pd-cal-tooltip { position:fixed; z-index:9999; pointer-events:none; background:#14161f; color:#fff; border:1px solid rgba(255,255,255,0.18); border-radius:8px; padding:7px 11px; font-size:12px; font-weight:600; box-shadow:0 10px 28px rgba(0,0,0,0.45); max-width:340px; line-height:1.35; display:none; }
    .pd-metrics-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(175px, 1fr)); gap:22px 18px; align-items:start; }
    .pd-pill-list { display:flex; flex-direction:column; gap:7px; margin-top:10px; }
    .pd-pill-row { display:flex; align-items:center; gap:9px; font-size:13px; }
    .pd-pill { min-width:52px; text-align:center; padding:3px 9px; border-radius:999px; font-size:11.5px; font-weight:700; color:#fff; background:rgba(124,92,255,0.45); font-variant-numeric:tabular-nums; flex-shrink:0; }
    .pd-pill.top { background:var(--accent); }
    .pd-wordcloud { display:flex; flex-wrap:wrap; gap:8px 12px; align-items:baseline; line-height:1.35; padding:8px 0; }
    .pd-word { display:inline-block; color:var(--text-1); font-weight:700; transition:color .15s; }
    .pd-word:hover { color:var(--accent); }
    .pd-p20-grid { display:grid; grid-template-columns:repeat(auto-fill, minmax(210px, 1fr)); gap:10px; }
    .pd-p20-item { display:flex; align-items:center; justify-content:space-between; gap:8px; padding:10px 12px; border-radius:10px; border:1px solid var(--border); background:var(--surface-2); font-size:12.5px; }
    .pd-p20-item.off { opacity:.55; }
    .pd-cast-grid { display:flex; flex-wrap:wrap; gap:26px 32px; align-items:flex-end; padding-top:6px; }
    .pd-cast-item { display:flex; flex-direction:column; align-items:center; gap:8px; text-align:center; min-width:84px; }
    .pd-cast-avatar { border-radius:50%; border:2px solid var(--accent); object-fit:cover; background:var(--surface-2); display:flex; align-items:center; justify-content:center; overflow:hidden; color:var(--text-3); }
    .pd-cast-name { font-size:13.5px; font-weight:700; color:var(--text-1); }
    @media (max-width:768px) { .pd-cal-row { overflow-x:auto; } .pd-heatmap { min-width:580px; } }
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

  <!-- Calendario único con pestañas por año, días de la semana y tooltip -->
  <div class="card card-lg" style="padding:24px;margin-bottom:20px">
    <div>
      <div class="card-title"><?= __('pd_calendar_title', 'Calendario de publicación') ?></div>
      <div class="help" style="margin-top:4px"><?= __('pd_calendar_years_sub', 'Selecciona un año para comparar la frecuencia de publicación') ?></div>
    </div>

    <div class="pd-years-strip" id="pd-year-tabs">
      <?php foreach ($availableYears as $idx => $yr):
        $yc = (int)($pd['year_counts'][$yr] ?? 0);
      ?>
        <button type="button" class="pd-year-btn <?= $idx === 0 ? 'active' : '' ?>" data-pd-year="<?= (int)$yr ?>">
          <span><?= (int)$yr ?></span>
          <span class="pd-ycnt">(<?= $yc ?>)</span>
        </button>
      <?php endforeach; ?>
    </div>

    <?php
      $dayInitials = (function_exists('kp_detect_lang') && kp_detect_lang() === 'en')
        ? ['M','T','W','T','F','S','S']
        : ['L','M','X','J','V','S','D'];
      foreach ($availableYears as $idx => $yr):
        $jan1 = strtotime("$yr-01-01");
        $dowJan1 = (int)date('N', $jan1);
        $startMonday = strtotime('-' . ($dowJan1 - 1) . ' days', $jan1);
    ?>
      <div class="pd-heatmap-wrap" data-pd-heatmap-year="<?= (int)$yr ?>" style="<?= $idx === 0 ? '' : 'display:none;' ?>">
        <div class="pd-cal-row">
          <div class="pd-cal-days" aria-hidden="true">
            <?php foreach ($dayInitials as $di): ?>
              <span><?= $di ?></span>
            <?php endforeach; ?>
          </div>
          <div class="pd-heatmap" aria-label="Activity heatmap <?= (int)$yr ?>">
            <?php
              for ($w = 0; $w < 53; $w++) {
                echo '<div class="pd-hm-col">';
                for ($d = 0; $d < 7; $d++) {
                  $cellTs = strtotime("+$w weeks +$d days", $startMonday);
                  $cellYear = (int)date('Y', $cellTs);
                  if ($cellYear !== (int)$yr) {
                    echo '<div class="pd-hm-cell" style="opacity:0.18"></div>';
                    continue;
                  }
                  $key = date('Y-m-d', $cellTs);
                  $cnt = $pd['day_heatmap'][$key] ?? 0;
                  $cls = $cnt >= 3 ? 'pd-hm-l3 has-ep' : ($cnt === 2 ? 'pd-hm-l2 has-ep' : ($cnt === 1 ? 'pd-hm-l1 has-ep' : ''));
                  $dateFmt = date('M j, Y', $cellTs);
                  $epTitles = $pd['day_episodes'][$key] ?? [];
                  $tip = !empty($epTitles)
                    ? (implode(' · ', $epTitles) . " ($dateFmt)")
                    : $dateFmt;
                  echo '<div class="pd-hm-cell ' . $cls . '" data-pd-tip="' . e($tip) . '"></div>';
                }
                echo '</div>';
              }
            ?>
          </div>
        </div>
      </div>
    <?php endforeach; ?>

    <?php if (count($pd['year_counts']) > 1): ?>
      <div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border);display:flex;flex-wrap:wrap;gap:10px 18px">
        <?php foreach ($pd['year_counts'] as $yr => $yc): ?>
          <div class="pd-pill-row">
            <span class="pd-pill <?= $yc === $maxYearCount ? 'top' : '' ?>"><?= (int)$yr ?></span>
            <span><?= (int)$yc ?> <?= __('pd_kpi_episodes', 'episodios') ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
  <div id="pd-cal-tooltip" class="pd-cal-tooltip" role="tooltip"></div>

  <!-- Día, Mes, Temporadas, Tipos, Explícito, Tamaño, Calidad, Formato, Hosting y Prefijos (grid fluido) -->
  <div class="card card-lg" style="padding:24px;margin-bottom:20px">
    <div class="pd-metrics-grid">
      <div>
        <div class="card-title"><?= __('pd_weekday_title', 'Día de la semana') ?></div>
        <div class="pd-pill-list">
          <?php foreach ($pd['weekday_counts'] as $dow => $cnt): ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= ($cnt > 0 && $cnt === $maxWeekday) ? 'top' : '' ?>"><?= e($weekdayNames[$dow]) ?></span>
              <span><?= number_format((int)$cnt) ?> <?= __('pd_kpi_episodes', 'episodios') ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div>
        <div class="card-title"><?= __('pd_month_title', 'Mes del año') ?></div>
        <div class="pd-pill-list">
          <?php foreach ($pd['month_counts'] as $m => $cnt): ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= ($cnt > 0 && $cnt === $maxMonth) ? 'top' : '' ?>"><?= e($monthNames[$m]) ?></span>
              <span><?= number_format((int)$cnt) ?> <?= __('pd_kpi_episodes', 'episodios') ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div>
        <div class="card-title"><?= __('pd_seasons_title', 'Temporadas') ?></div>
        <div class="pd-pill-list">
          <?php if (empty($pd['season_stats'])): ?>
            <div class="muted" style="font-size:13px"><?= __('pd_no_season', 'Sin temporadas configuradas') ?></div>
          <?php else: foreach ($pd['season_stats'] as $sInfo): ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= ($sInfo['count'] > 0 && $sInfo['count'] === $maxSeason) ? 'top' : '' ?>"><?= (int)$sInfo['count'] ?></span>
              <span><?= e($sInfo['label']) ?></span>
            </div>
          <?php endforeach; endif; ?>
        </div>
      </div>

      <div>
        <div class="card-title"><?= __('pd_types_only_title', 'Tipos') ?></div>
        <div class="pd-pill-list">
          <?php
            $typeLabels = ['full' => __('pd_type_full', 'Completo'), 'trailer' => __('pd_type_trailer', 'Tráiler'), 'bonus' => __('pd_type_bonus', 'Extra')];
            $maxType = max(1, max($pd['type_counts']));
            foreach ($pd['type_counts'] as $t => $cnt):
              if ($cnt <= 0 && $t !== 'full') continue;
              $pct = round(100 * $cnt / $epCount, 1);
          ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= $cnt === $maxType ? 'top' : '' ?>"><?= $pct ?>%</span>
              <span><?= e($typeLabels[$t] ?? ucfirst($t)) ?></span>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="card-title" style="margin-top:20px"><?= __('pd_audio_quality_only', 'Calidad de audio') ?></div>
        <div class="pd-pill-list">
          <?php
            $qTotal = max(1, array_sum($pd['quality_buckets']));
            $maxQ = !empty($pd['quality_buckets']) ? max($pd['quality_buckets']) : 0;
            foreach ($pd['quality_buckets'] as $qLabel => $cnt):
              $pct = round(100 * $cnt / $qTotal, 1);
          ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= $cnt === $maxQ ? 'top' : '' ?>"><?= $pct ?>%</span>
              <span><?= e($qLabel) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div>
        <div class="card-title"><?= __('pd_explicit_only_title', 'Explícito') ?></div>
        <div class="pd-pill-list">
          <?php
            $expLabels = ['clean' => __('pd_explicit_clean', 'Apto'), 'explicit' => __('pd_explicit_yes', 'Explícito')];
            $maxExp = max(1, max($pd['explicit_counts']));
            foreach ($pd['explicit_counts'] as $k => $cnt):
              $pct = round(100 * $cnt / $epCount, 1);
          ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= $cnt === $maxExp ? 'top' : '' ?>"><?= $pct ?>%</span>
              <span><?= e($expLabels[$k]) ?></span>
            </div>
          <?php endforeach; ?>
        </div>

        <div class="card-title" style="margin-top:20px"><?= __('pd_audio_type_only', 'Tipo de audio') ?></div>
        <div class="pd-pill-list">
          <?php
            $mTotal = max(1, array_sum($pd['mime_counts']));
            $maxM = !empty($pd['mime_counts']) ? max($pd['mime_counts']) : 0;
            foreach ($pd['mime_counts'] as $mime => $cnt):
              $pct = round(100 * $cnt / $mTotal, 1);
          ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= $cnt === $maxM ? 'top' : '' ?>"><?= $pct ?>%</span>
              <span><?= e($mime) ?></span>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if (!empty($pd['prefix_counts'])): ?>
          <div class="card-title" style="margin-top:20px"><?= __('pd_prefixes_title', 'Prefijos') ?></div>
          <div class="pd-pill-list">
            <?php
              $pTotal = max(1, array_sum($pd['prefix_counts']));
              foreach ($pd['prefix_counts'] as $pref => $cnt):
                $pct = round(100 * $cnt / $pTotal, 1);
            ?>
              <div class="pd-pill-row">
                <span class="pd-pill top"><?= $pct ?>%</span>
                <span><?= e($pref) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div>
        <div class="card-title"><?= __('pd_audio_size_title', 'Tamaño del audio') ?></div>
        <div class="pd-pill-list">
          <?php
            $sTotal = max(1, array_sum($pd['size_buckets']));
            $maxS = !empty($pd['size_buckets']) ? max($pd['size_buckets']) : 0;
            foreach ($pd['size_buckets'] as $sb => $cnt):
              $pct = round(100 * $cnt / $sTotal, 1);
          ?>
            <div class="pd-pill-row">
              <span class="pd-pill <?= $cnt === $maxS ? 'top' : '' ?>"><?= $pct ?>%</span>
              <span><?= e($sb) ?></span>
            </div>
          <?php endforeach; ?>
        </div>

        <?php if (!empty($pd['hosting_counts'])): ?>
          <div class="card-title" style="margin-top:20px"><?= __('pd_hosting_title', 'Hosting') ?></div>
          <div class="pd-pill-list">
            <?php
              $hTotal = max(1, array_sum($pd['hosting_counts']));
              $maxH = max($pd['hosting_counts']);
              foreach (array_slice($pd['hosting_counts'], 0, 5, true) as $host => $cnt):
                $pct = round(100 * $cnt / $hTotal, 1);
            ?>
              <div class="pd-pill-row">
                <span class="pd-pill <?= $cnt === $maxH ? 'top' : '' ?>"><?= $pct ?>%</span>
                <span style="word-break:break-all"><?= e($host) ?></span>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <!-- Nube de palabras -->
  <div class="card card-lg" style="padding:24px;margin-bottom:20px">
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

  <?php if (!empty($pd['cast'])): ?>
  <!-- Cast / Personas participantes -->
  <div class="card card-lg" style="padding:24px;margin-bottom:20px">
    <div class="card-title"><?= __('pd_cast_title', 'Participantes (Cast)') ?></div>
    <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_cast_sub', 'Presentadores, editores, autores e invitados detectados en el podcast') ?></div>
    <div class="pd-cast-grid">
      <?php foreach ($pd['cast'] as $person):
        $isChannelOnly = !empty($person['channel']) && (int)$person['count'] === 0;
        $pct = $isChannelOnly ? 100 : max(1, (int)round(100 * (int)$person['count'] / $epCount));
        $badgeText = $isChannelOnly ? 'Full' : ($pct . '%');
        $isTop = $pct >= 50 || $isChannelOnly;
        $avatarSize = $pct >= 80 ? 84 : ($pct >= 30 ? 72 : 58);
        $avatarSrc = $person['avatar'];
      ?>
        <div class="pd-cast-item" title="<?= e($person['name'] . ($person['role'] ? ' (' . $person['role'] . ')' : '')) ?>">
          <div class="pd-cast-avatar" style="width:<?= $avatarSize ?>px;height:<?= $avatarSize ?>px;">
            <?php if ($avatarSrc !== ''): ?>
              <img src="<?= e($avatarSrc) ?>" alt="<?= e($person['name']) ?>" style="width:100%;height:100%;object-fit:cover;">
            <?php else: ?>
              <svg width="<?= (int)round($avatarSize * 0.55) ?>" height="<?= (int)round($avatarSize * 0.55) ?>" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm0 2c-4.42 0-8 2.24-8 5v1h16v-1c0-2.76-3.58-5-8-5Z"/></svg>
            <?php endif; ?>
          </div>
          <div class="pd-cast-name"><?= e($person['name']) ?></div>
          <span class="pd-pill <?= $isTop ? 'top' : '' ?>"><?= e($badgeText) ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>

  <!-- Funciones Podcasting 2.0 -->
  <div class="card card-lg" style="padding:24px">
    <div class="card-title"><?= __('pd_p20_title', 'Funciones Podcasting 2.0') ?></div>
    <div class="help" style="margin-top:4px;margin-bottom:14px"><?= __('pd_p20_sub', 'Etiquetas y capacidades modernas detectadas en el feed y episodios') ?></div>
    <div class="pd-p20-grid">
      <?php foreach ($pd['p20_features'] as $f): ?>
        <div class="pd-p20-item <?= $f['ok'] ? '' : 'off' ?>">
          <span style="font-weight:600"><?= e($f['label']) ?></span>
          <?php if ($f['ok']): ?>
            <span style="color:#10b981;font-weight:700">✓</span>
          <?php else: ?>
            <span class="muted">—</span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <script>
  (function() {
    const btns = document.querySelectorAll('[data-pd-year]');
    const wraps = document.querySelectorAll('[data-pd-heatmap-year]');
    btns.forEach(btn => {
      btn.addEventListener('click', () => {
        const y = btn.getAttribute('data-pd-year');
        btns.forEach(b => b.classList.toggle('active', b === btn));
        wraps.forEach(w => {
          w.style.display = (w.getAttribute('data-pd-heatmap-year') === y) ? '' : 'none';
        });
      });
    });

    const tip = document.getElementById('pd-cal-tooltip');
    const panel = document.getElementById('panel-details');
    if (!tip || !panel) return;
    if (tip.parentElement !== document.body) {
      document.body.appendChild(tip);
    }

    function positionTip(cell) {
      const r = cell.getBoundingClientRect();
      const pad = 10;
      const w = tip.offsetWidth || 200;
      const h = tip.offsetHeight || 32;
      let left = r.left + r.width / 2 - w / 2;
      if (left < pad) left = pad;
      if (left + w > window.innerWidth - pad) left = window.innerWidth - w - pad;
      let top = r.bottom + 8;
      if (top + h > window.innerHeight - pad) top = r.top - h - 8;
      tip.style.left = Math.round(left) + 'px';
      tip.style.top = Math.round(top) + 'px';
    }

    panel.addEventListener('mouseover', (e) => {
      const cell = e.target.closest('.pd-hm-cell[data-pd-tip]');
      if (!cell) return;
      tip.textContent = cell.getAttribute('data-pd-tip') || '';
      tip.style.display = 'block';
      positionTip(cell);
    });

    panel.addEventListener('mouseout', (e) => {
      if (e.target.closest('.pd-hm-cell[data-pd-tip]')) {
        tip.style.display = 'none';
      }
    });
  })();
  </script>
  <?php
  echo '</div>';
}
