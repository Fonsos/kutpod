package main

import (
	"context"
	"crypto/md5"
	"crypto/sha1"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"math"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

type EpisodeMedia struct {
	ID                int64   `json:"id"`
	EpisodeID         int64   `json:"episode_id"`
	AudioURL          string  `json:"audio_url"`
	AudioSizeBytes    int64   `json:"audio_size_bytes"`
	AudioDuration     int     `json:"audio_duration"`
	VideoSourceURL    string  `json:"video_source_url"`
	HLSManifestURL    string  `json:"hls_manifest_url"`
	Width             int     `json:"width"`
	Height            int     `json:"height"`
	FPS               float64 `json:"fps"`
	VCodec            string  `json:"vcodec"`
	ACodec            string  `json:"acodec"`
	VideoSizeBytes    int64   `json:"video_size_bytes"`
	HasVFR            bool    `json:"has_vfr"`
	IncludeVideoInRSS bool    `json:"include_video_in_rss"`
	Status            string  `json:"status"`
	ErrorLog          string  `json:"error_log"`
	UpdatedAt         string  `json:"updated_at"`
}

func (s *Store) PodcastHasReadyVideo(podcastID int64) bool {
	var one int
	err := s.db.QueryRow(s.rebind(`
		SELECT 1 FROM episode_media em
		INNER JOIN episodes e ON e.id = em.episode_id
		WHERE e.podcast_id = ? AND em.status = 'ready' AND COALESCE(em.video_source_url, '') != ''
		LIMIT 1`), podcastID).Scan(&one)
	return err == nil && one == 1
}

func (s *Store) GetEpisodeMedia(episodeID int64) (*EpisodeMedia, error) {
	var m EpisodeMedia
	var hasVFR, incRSS int
	err := s.db.QueryRow(s.rebind(`
		SELECT id, episode_id, COALESCE(audio_url,''), COALESCE(audio_size_bytes,0), COALESCE(audio_duration,0),
		       COALESCE(video_source_url,''), COALESCE(hls_manifest_url,''), COALESCE(width,0), COALESCE(height,0),
		       COALESCE(fps,0), COALESCE(vcodec,''), COALESCE(acodec,''), COALESCE(video_size_bytes,0),
		       COALESCE(has_vfr,0), COALESCE(include_video_in_rss,0), COALESCE(status,'pending'),
		       COALESCE(error_log,''), COALESCE(updated_at,'')
		FROM episode_media WHERE episode_id = ? LIMIT 1`), episodeID).Scan(
		&m.ID, &m.EpisodeID, &m.AudioURL, &m.AudioSizeBytes, &m.AudioDuration,
		&m.VideoSourceURL, &m.HLSManifestURL, &m.Width, &m.Height,
		&m.FPS, &m.VCodec, &m.ACodec, &m.VideoSizeBytes,
		&hasVFR, &incRSS, &m.Status, &m.ErrorLog, &m.UpdatedAt,
	)
	if err != nil {
		return nil, err
	}
	m.HasVFR = hasVFR == 1
	m.IncludeVideoInRSS = incRSS == 1
	return &m, nil
}

func (s *Store) UpsertEpisodeMedia(m *EpisodeMedia) error {
	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	hasVFR, incRSS := 0, 0
	if m.HasVFR {
		hasVFR = 1
	}
	if m.IncludeVideoInRSS {
		incRSS = 1
	}
	var existingID int64
	err := s.db.QueryRow(s.rebind(`SELECT id FROM episode_media WHERE episode_id = ? LIMIT 1`), m.EpisodeID).Scan(&existingID)
	if err == nil && existingID > 0 {
		_, err = s.db.Exec(s.rebind(`
			UPDATE episode_media SET
				audio_url=?, audio_size_bytes=?, audio_duration=?,
				video_source_url=?, hls_manifest_url=?, width=?, height=?, fps=?,
				vcodec=?, acodec=?, video_size_bytes=?, has_vfr=?, include_video_in_rss=?,
				status=?, error_log=?, updated_at=?
			WHERE episode_id=?`),
			m.AudioURL, m.AudioSizeBytes, m.AudioDuration,
			m.VideoSourceURL, m.HLSManifestURL, m.Width, m.Height, m.FPS,
			m.VCodec, m.ACodec, m.VideoSizeBytes, hasVFR, incRSS,
			m.Status, m.ErrorLog, now, m.EpisodeID,
		)
		return err
	}
	_, err = s.db.Exec(s.rebind(`
		INSERT INTO episode_media (
			episode_id, audio_url, audio_size_bytes, audio_duration,
			video_source_url, hls_manifest_url, width, height, fps,
			vcodec, acodec, video_size_bytes, has_vfr, include_video_in_rss,
			status, error_log, updated_at
		) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)`),
		m.EpisodeID, m.AudioURL, m.AudioSizeBytes, m.AudioDuration,
		m.VideoSourceURL, m.HLSManifestURL, m.Width, m.Height, m.FPS,
		m.VCodec, m.ACodec, m.VideoSizeBytes, hasVFR, incRSS,
		m.Status, m.ErrorLog, now,
	)
	return err
}

func (s *Store) EnqueueVideoJob(episodeID int64, inputPath string) (int64, error) {
	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	_ = s.UpsertEpisodeMedia(&EpisodeMedia{
		EpisodeID: episodeID,
		Status:    "pending",
	})
	if s.driver == "pgsql" {
		var id int64
		err := s.db.QueryRow(s.rebind(`INSERT INTO video_jobs (episode_id, input_path, status, created_at, updated_at) VALUES (?, ?, 'pending', ?, ?) RETURNING id`),
			episodeID, inputPath, now, now).Scan(&id)
		return id, err
	}
	res, err := s.db.Exec(s.rebind(`INSERT INTO video_jobs (episode_id, input_path, status, created_at, updated_at) VALUES (?, ?, 'pending', ?, ?)`),
		episodeID, inputPath, now, now)
	if err != nil {
		return 0, err
	}
	return res.LastInsertId()
}

type ffprobeResult struct {
	Width    int
	Height   int
	FPS      float64
	VCodec   string
	ACodec   string
	Duration int
	Size     int64
	HasVFR   bool
}

func parseFrameRate(raw string) float64 {
	parts := strings.SplitN(raw, "/", 2)
	if len(parts) == 2 {
		num, err1 := strconv.ParseFloat(parts[0], 64)
		den, err2 := strconv.ParseFloat(parts[1], 64)
		if err1 == nil && err2 == nil && den > 0 {
			return num / den
		}
	}
	v, _ := strconv.ParseFloat(raw, 64)
	return v
}

func probeMediaFile(path string) (ffprobeResult, error) {
	var res ffprobeResult
	if fi, err := os.Stat(path); err == nil {
		res.Size = fi.Size()
	}
	ffprobe, err := exec.LookPath("ffprobe")
	if err != nil {
		return res, fmt.Errorf("ffprobe no instalado en el sistema")
	}
	cmd := exec.Command(ffprobe, "-v", "quiet", "-print_format", "json", "-show_format", "-show_streams", path)
	out, err := cmd.Output()
	if err != nil {
		return res, fmt.Errorf("ffprobe falló: %w", err)
	}
	var parsed struct {
		Format struct {
			Duration string `json:"duration"`
			Size     string `json:"size"`
		} `json:"format"`
		Streams []struct {
			CodecType    string `json:"codec_type"`
			CodecName    string `json:"codec_name"`
			Width        int    `json:"width"`
			Height       int    `json:"height"`
			RFrameRate   string `json:"r_frame_rate"`
			AvgFrameRate string `json:"avg_frame_rate"`
		} `json:"streams"`
	}
	if err := json.Unmarshal(out, &parsed); err != nil {
		return res, err
	}
	if d, err := strconv.ParseFloat(parsed.Format.Duration, 64); err == nil {
		res.Duration = int(math.Round(d))
	}
	if sz, err := strconv.ParseInt(parsed.Format.Size, 10, 64); err == nil && sz > 0 {
		res.Size = sz
	}
	for _, st := range parsed.Streams {
		switch st.CodecType {
		case "video":
			if res.VCodec == "" {
				res.VCodec = st.CodecName
				res.Width = st.Width
				res.Height = st.Height
				rfr := parseFrameRate(st.RFrameRate)
				afr := parseFrameRate(st.AvgFrameRate)
				if afr > 0 {
					res.FPS = afr
				} else {
					res.FPS = rfr
				}
				if rfr > 0 && afr > 0 && math.Abs(rfr-afr) > 0.5 {
					res.HasVFR = true
				}
			}
		case "audio":
			if res.ACodec == "" {
				res.ACodec = st.CodecName
			}
		}
	}
	return res, nil
}

func (app *App) startVideoWorker(ctx context.Context) {
	go func() {
		ticker := time.NewTicker(15 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-ticker.C:
				app.processNextVideoJob(ctx)
			}
		}
	}()
}

func (app *App) processNextVideoJob(ctx context.Context) {
	var jobID, epID int64
	var inputPath string
	var attempts int
	err := app.store.db.QueryRow(`SELECT id, episode_id, input_path, attempts FROM video_jobs WHERE status = 'pending' ORDER BY id ASC LIMIT 1`).
		Scan(&jobID, &epID, &inputPath, &attempts)
	if err != nil {
		return
	}
	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	res, err := app.store.db.Exec(app.store.rebind(`UPDATE video_jobs SET status='processing', attempts=?, updated_at=? WHERE id=? AND status='pending'`),
		attempts+1, now, jobID)
	if err != nil {
		return
	}
	if aff, _ := res.RowsAffected(); aff == 0 {
		return
	}

	failJob := func(msg string) {
		ts := time.Now().UTC().Format("2006-01-02 15:04:05")
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE video_jobs SET status='failed', error_log=?, updated_at=? WHERE id=?`), msg, ts, jobID)
		m, _ := app.store.GetEpisodeMedia(epID)
		if m == nil {
			m = &EpisodeMedia{EpisodeID: epID}
		}
		m.Status = "failed"
		m.ErrorLog = msg
		_ = app.store.UpsertEpisodeMedia(m)
		log.Printf("[VideoWorker] job=%d ep=%d failed: %s", jobID, epID, msg)
	}

	if _, err := os.Stat(inputPath); err != nil {
		failJob("archivo de entrada no encontrado: " + err.Error())
		return
	}
	ffmpeg, err := exec.LookPath("ffmpeg")
	if err != nil {
		failJob("ffmpeg no está instalado en el servidor")
		return
	}

	probe, pErr := probeMediaFile(inputPath)
	warnings := ""
	if pErr != nil {
		warnings = pErr.Error()
	} else if probe.Width > 0 && probe.Height > 0 {
		minSide := probe.Width
		if probe.Height < minSide {
			minSide = probe.Height
		}
		if minSide < 1080 {
			warnings = fmt.Sprintf("Advertencia: resolución menor a 1080p (%dx%d)", probe.Width, probe.Height)
		}
	}

	outDir := filepath.Join(app.cfg.DataDir, "storage", "media", "video", fmt.Sprintf("ep_%d", epID))
	hlsDir := filepath.Join(outDir, "hls")
	if err := os.MkdirAll(hlsDir, 0o755); err != nil {
		failJob("no se pudo crear directorio de salida: " + err.Error())
		return
	}

	masterMP4 := filepath.Join(outDir, "master.mp4")
	audioOut := filepath.Join(outDir, "audio.m4a")
	hlsManifest := filepath.Join(hlsDir, "master.m3u8")

	// 1. Normalizar video maestro a MP4 (H.264 Main, yuv420p, CFR, AAC estéreo 48kHz, +faststart)
	cmdMP4 := exec.CommandContext(ctx, ffmpeg, "-y", "-i", inputPath,
		"-c:v", "libx264", "-profile:v", "high", "-pix_fmt", "yuv420p", "-preset", "veryfast", "-crf", "21",
		"-vsync", "cfr", "-r", "30",
		"-c:a", "aac", "-b:a", "192k", "-ar", "48000", "-ac", "2",
		"-movflags", "+faststart",
		masterMP4,
	)
	if out, err := cmdMP4.CombinedOutput(); err != nil {
		failJob("error normalizando MP4: " + string(out))
		return
	}

	// 2. Generar HLS adaptativo (2 variantes: 720p y 480p en .ts para máxima compatibilidad)
	v720 := filepath.Join(hlsDir, "720p.m3u8")
	v480 := filepath.Join(hlsDir, "480p.m3u8")
	cmd720 := exec.CommandContext(ctx, ffmpeg, "-y", "-i", masterMP4,
		"-vf", "scale=-2:720", "-c:v", "libx264", "-preset", "veryfast", "-b:v", "2800k",
		"-c:a", "aac", "-b:a", "128k", "-ar", "48000",
		"-hls_time", "6", "-hls_playlist_type", "vod",
		"-hls_segment_filename", filepath.Join(hlsDir, "720p_%03d.ts"),
		v720,
	)
	if out, err := cmd720.CombinedOutput(); err != nil {
		failJob("error generando HLS 720p: " + string(out))
		return
	}
	cmd480 := exec.CommandContext(ctx, ffmpeg, "-y", "-i", masterMP4,
		"-vf", "scale=-2:480", "-c:v", "libx264", "-preset", "veryfast", "-b:v", "1200k",
		"-c:a", "aac", "-b:a", "96k", "-ar", "48000",
		"-hls_time", "6", "-hls_playlist_type", "vod",
		"-hls_segment_filename", filepath.Join(hlsDir, "480p_%03d.ts"),
		v480,
	)
	if out, err := cmd480.CombinedOutput(); err != nil {
		failJob("error generando HLS 480p: " + string(out))
		return
	}
	masterPlaylist := "#EXTM3U\n#EXT-X-VERSION:3\n" +
		"#EXT-X-STREAM-INF:BANDWIDTH=2928000,RESOLUTION=1280x720\n720p.m3u8\n" +
		"#EXT-X-STREAM-INF:BANDWIDTH=1296000,RESOLUTION=854x480\n480p.m3u8\n"
	if err := os.WriteFile(hlsManifest, []byte(masterPlaylist), 0o644); err != nil {
		failJob("error escribiendo master.m3u8: " + err.Error())
		return
	}

	// 3. Extraer audio derivativo normalizado a -16 LUFS para feed RSS clásico
	cmdAudio := exec.CommandContext(ctx, ffmpeg, "-y", "-i", masterMP4,
		"-vn", "-af", "loudnorm=I=-16:TP=-1.5:LRA=11",
		"-c:a", "aac", "-b:a", "128k", "-ar", "48000", "-ac", "2",
		"-movflags", "+faststart",
		audioOut,
	)
	if out, err := cmdAudio.CombinedOutput(); err != nil {
		failJob("error extrayendo audio derivativo: " + string(out))
		return
	}

	finalProbe, _ := probeMediaFile(masterMP4)
	audioFI, _ := os.Stat(audioOut)
	var audioSize int64
	if audioFI != nil {
		audioSize = audioFI.Size()
	}
	videoFI, _ := os.Stat(masterMP4)
	var videoSize int64
	if videoFI != nil {
		videoSize = videoFI.Size()
	}

	existing, _ := app.store.GetEpisodeMedia(epID)
	incRSS := false
	if existing != nil {
		incRSS = existing.IncludeVideoInRSS
	}
	m := &EpisodeMedia{
		EpisodeID:         epID,
		AudioURL:          fmt.Sprintf("/storage/media/video/ep_%d/audio.m4a", epID),
		AudioSizeBytes:    audioSize,
		AudioDuration:     finalProbe.Duration,
		VideoSourceURL:    fmt.Sprintf("/storage/media/video/ep_%d/master.mp4", epID),
		HLSManifestURL:    fmt.Sprintf("/storage/media/video/ep_%d/hls/master.m3u8", epID),
		Width:             finalProbe.Width,
		Height:            finalProbe.Height,
		FPS:               finalProbe.FPS,
		VCodec:            finalProbe.VCodec,
		ACodec:            finalProbe.ACodec,
		VideoSizeBytes:    videoSize,
		HasVFR:            probe.HasVFR,
		IncludeVideoInRSS: incRSS,
		Status:            "ready",
		ErrorLog:          warnings,
	}
	_ = app.store.UpsertEpisodeMedia(m)
	// Si el episodio no tiene audio propio, usar el audio.m4a extraído para el reproductor y RSS clásico
	var curAudio string
	_ = app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(audio_url,'') FROM episodes WHERE id = ? LIMIT 1`), epID).Scan(&curAudio)
	if strings.TrimSpace(curAudio) == "" {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE episodes SET audio_url=?, audio_bytes=?, audio_mime='audio/mp4', duration_secs=? WHERE id=?`),
			m.AudioURL, m.AudioSizeBytes, m.AudioDuration, epID)
	}
	ts := time.Now().UTC().Format("2006-01-02 15:04:05")
	_, _ = app.store.db.Exec(app.store.rebind(`UPDATE video_jobs SET status='ready', error_log=?, updated_at=? WHERE id=?`), warnings, ts, jobID)
}

func (app *App) handleVideoFeed(w http.ResponseWriter, r *http.Request, slug string) {
	pod, err := app.store.GetPodcastBySlugOrID(slug)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	eps, err := app.store.ListEpisodes(pod.ID, true, "", "", 200)
	if err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
		return
	}
	base := strings.TrimRight(app.cfg.BaseURL, "/")
	if base == "" {
		base = "https://" + r.Host
	}

	var sb strings.Builder
	sb.WriteString(`<?xml version="1.0" encoding="UTF-8"?>` + "\n")
	sb.WriteString(`<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">` + "\n")
	sb.WriteString("  <channel>\n")
	sb.WriteString("    <title>" + xmlEsc(pod.Title+" (Video)") + "</title>\n")
	sb.WriteString("    <link>" + xmlEsc(base+"/@"+pod.Slug) + "</link>\n")
	sb.WriteString(`    <atom:link href="` + xmlEsc(base+"/feed/"+pod.Slug+"/video.xml") + `" rel="self" type="application/rss+xml"/>` + "\n")
	baseGUID := strings.TrimSpace(pod.GUID)
	if baseGUID == "" {
		baseGUID = pod.Slug
	}
	vSum := sha1.Sum([]byte(baseGUID + ":video"))
	vHex := hex.EncodeToString(vSum[:])
	vGUID := fmt.Sprintf("%s-%s-5%s-%x%s-%s", vHex[0:8], vHex[8:12], vHex[13:16], (vSum[8]>>4&0x3)|0x8, vHex[17:20], vHex[20:32])
	sb.WriteString("    <podcast:guid>" + xmlEsc(vGUID) + "</podcast:guid>\n")
	sb.WriteString("    <language>" + xmlEsc(pod.Language) + "</language>\n")
	sb.WriteString("    <description>" + xmlEsc(pod.Description) + "</description>\n")
	sb.WriteString("    <itunes:author>" + xmlEsc(pod.Author) + "</itunes:author>\n")
	if pod.Cover != "" {
		cov := pod.Cover
		if strings.HasPrefix(cov, "/") {
			cov = base + cov
		}
		sb.WriteString(`    <itunes:image href="` + xmlEsc(cov) + `"/>` + "\n")
		sb.WriteString("    <image>\n")
		sb.WriteString("      <url>" + xmlEsc(cov) + "</url>\n")
		sb.WriteString("      <title>" + xmlEsc(pod.Title+" (Video)") + "</title>\n")
		sb.WriteString("      <link>" + xmlEsc(base+"/@"+pod.Slug) + "</link>\n")
		sb.WriteString("    </image>\n")
	}
	sb.WriteString("    <podcast:medium>podcast</podcast:medium>\n")
	sb.WriteString("    <generator>KutPod Go Video</generator>\n")

	for _, ep := range eps {
		m, err := app.store.GetEpisodeMedia(ep.ID)
		if err != nil || m.Status != "ready" || m.VideoSourceURL == "" {
			continue
		}
		epURL := base + "/@" + pod.Slug + "/" + ep.Slug
		videoURL := m.VideoSourceURL
		if strings.HasPrefix(videoURL, "/") {
			videoURL = base + videoURL
		}
		pub := time.Now().UTC().Format(time.RFC1123Z)
		if t, err := time.Parse("2006-01-02 15:04:05", ep.PublishedAt); err == nil {
			pub = t.UTC().Format(time.RFC1123Z)
		} else if t, err := time.Parse(time.RFC3339, ep.PublishedAt); err == nil {
			pub = t.UTC().Format(time.RFC1123Z)
		}
		sb.WriteString("    <item>\n")
		sb.WriteString("      <title>" + xmlEsc(ep.Title) + "</title>\n")
		sb.WriteString("      <link>" + xmlEsc(epURL) + "</link>\n")
		sb.WriteString(`      <guid isPermaLink="false">` + xmlEsc(ep.GUID+"-video") + "</guid>\n")
		sb.WriteString("      <pubDate>" + pub + "</pubDate>\n")
		sb.WriteString("      <description><![CDATA[" + strings.ReplaceAll(ep.NotesMD, "]]>", "]]]]><![CDATA[>") + "]]></description>\n")
		sb.WriteString(fmt.Sprintf(`      <enclosure url="%s" length="%d" type="video/mp4"/>`+"\n", xmlEsc(videoURL), m.VideoSizeBytes))
		if m.HLSManifestURL != "" {
			hlsURL := m.HLSManifestURL
			if strings.HasPrefix(hlsURL, "/") {
				hlsURL = base + hlsURL
			}
			sb.WriteString(`      <podcast:alternateEnclosure type="application/x-mpegURL" length="0" title="HLS Video">` + "\n")
			sb.WriteString(`        <podcast:source uri="` + xmlEsc(hlsURL) + `"/>` + "\n")
			sb.WriteString("      </podcast:alternateEnclosure>\n")
		}
		if m.AudioDuration > 0 {
			sb.WriteString(fmt.Sprintf("      <itunes:duration>%d</itunes:duration>\n", m.AudioDuration))
		}
		sb.WriteString("    </item>\n")
	}

	sb.WriteString("  </channel>\n</rss>\n")
	body := sb.String()
	sum := md5.Sum([]byte(body))
	etag := `"` + hex.EncodeToString(sum[:]) + `"`
	w.Header().Set("Access-Control-Allow-Origin", "*")
	w.Header().Set("Cache-Control", "public, max-age=300")
	w.Header().Set("ETag", etag)
	w.Header().Set("Content-Type", "application/rss+xml; charset=utf-8")
	_, _ = w.Write([]byte(body))
}

func (app *App) handleVideoUpload(w http.ResponseWriter, r *http.Request, epID int64) {
	if app.store.CurrentAdminUser(r) == nil {
		http.Error(w, "No autorizado", http.StatusUnauthorized)
		return
	}
	if err := r.ParseMultipartForm(512 << 20); err != nil {
		http.Error(w, "Error leyendo subida: "+err.Error(), http.StatusBadRequest)
		return
	}
	file, hdr, err := r.FormFile("video")
	if err != nil {
		http.Error(w, "Falta campo video", http.StatusBadRequest)
		return
	}
	defer file.Close()

	ext := strings.ToLower(filepath.Ext(hdr.Filename))
	switch ext {
	case ".mp4", ".mov", ".mkv", ".webm", ".m4v":
	default:
		http.Error(w, "Formato de video no soportado", http.StatusBadRequest)
		return
	}
	uploadDir := filepath.Join(app.cfg.DataDir, "storage", "media", "video_uploads")
	if err := os.MkdirAll(uploadDir, 0o755); err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
		return
	}
	dest := filepath.Join(uploadDir, fmt.Sprintf("ep_%d_%d%s", epID, time.Now().Unix(), ext))
	out, err := os.Create(dest)
	if err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
		return
	}
	if _, err := io.Copy(out, file); err != nil {
		_ = out.Close()
		http.Error(w, err.Error(), http.StatusInternalServerError)
		return
	}
	_ = out.Close()

	jobID, err := app.store.EnqueueVideoJob(epID, dest)
	if err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
		return
	}
	writeJSON(w, http.StatusAccepted, map[string]any{
		"ok":         true,
		"job_id":     jobID,
		"episode_id": epID,
		"status":     "pending",
	})
}

func (app *App) handleExportVideoPackage(w http.ResponseWriter, r *http.Request, epID int64) {
	if app.store.CurrentAdminUser(r) == nil {
		http.Error(w, "No autorizado", http.StatusUnauthorized)
		return
	}
	var ep Episode
	err := app.store.db.QueryRow(app.store.rebind(`SELECT id, slug, title, COALESCE(notes_md,''), COALESCE(chapters_url,''), COALESCE(transcript_url,'') FROM episodes WHERE id = ? LIMIT 1`), epID).
		Scan(&ep.ID, &ep.Slug, &ep.Title, &ep.NotesMD, &ep.ChaptersURL, &ep.TranscriptURL)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	m, err := app.store.GetEpisodeMedia(epID)
	if err != nil || m.VideoSourceURL == "" {
		http.Error(w, "Este episodio no tiene video normalizado listo", http.StatusNotFound)
		return
	}
	if r.URL.Query().Get("download") == "mp4" {
		rel := strings.TrimPrefix(m.VideoSourceURL, "/")
		fp := filepath.Join(app.cfg.DataDir, filepath.Clean(rel))
		w.Header().Set("Content-Disposition", fmt.Sprintf(`attachment; filename="%s.mp4"`, ep.Slug))
		app.serveMediaWithRange(w, r, fp)
		return
	}
	base := strings.TrimRight(app.cfg.BaseURL, "/")
	writeJSON(w, http.StatusOK, map[string]any{
		"episode_id":     ep.ID,
		"title":          ep.Title,
		"description":    ep.NotesMD,
		"chapters_url":   ep.ChaptersURL,
		"transcript_url": ep.TranscriptURL,
		"mp4_url":        base + m.VideoSourceURL,
		"download_url":   base + fmt.Sprintf("/admin/episodes/%d/export-video?download=mp4", ep.ID),
		"hls_url":        base + m.HLSManifestURL,
		"width":          m.Width,
		"height":         m.Height,
		"fps":            m.FPS,
		"vcodec":         m.VCodec,
		"acodec":         m.ACodec,
	})
}
