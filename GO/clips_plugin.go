package main

import (
	"fmt"
	"html"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

type EpisodeClip struct {
	ID           int64  `json:"id"`
	EpisodeID    int64  `json:"episode_id"`
	Title        string `json:"title"`
	StartSec     int    `json:"start_sec"`
	EndSec       int    `json:"end_sec"`
	DurationSecs int    `json:"duration_secs"`
	AudioURL     string `json:"audio_url"`
	CreatedAt    string `json:"created_at"`
}

func (s *Store) ListEpisodeClips(episodeID int64) []EpisodeClip {
	rows, err := s.db.Query(s.rebind(`
		SELECT id, episode_id, COALESCE(title,''), COALESCE(start_sec,0), COALESCE(end_sec,0), COALESCE(duration_secs,0), COALESCE(audio_url,''), COALESCE(created_at,'')
		FROM episode_clips WHERE episode_id = ? ORDER BY id DESC`), episodeID)
	if err != nil {
		return nil
	}
	defer rows.Close()
	var out []EpisodeClip
	for rows.Next() {
		var c EpisodeClip
		if rows.Scan(&c.ID, &c.EpisodeID, &c.Title, &c.StartSec, &c.EndSec, &c.DurationSecs, &c.AudioURL, &c.CreatedAt) == nil {
			out = append(out, c)
		}
	}
	return out
}

func (app *App) handleClipsList(w http.ResponseWriter, r *http.Request) {
	epID, _ := strconv.ParseInt(r.URL.Query().Get("episode_id"), 10, 64)
	if epID <= 0 {
		writeJSON(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "Missing episode_id"})
		return
	}
	clips := app.store.ListEpisodeClips(epID)
	if clips == nil {
		clips = []EpisodeClip{}
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "clips": clips})
}

func (app *App) handleClipsCreate(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"ok": false, "error": "Method not allowed"})
		return
	}
	_ = r.ParseMultipartForm(4 << 20)
	_ = r.ParseForm()
	epID, _ := strconv.ParseInt(r.FormValue("episode_id"), 10, 64)
	startSec, _ := strconv.Atoi(r.FormValue("start_sec"))
	endSec, _ := strconv.Atoi(r.FormValue("end_sec"))
	title := strings.TrimSpace(r.FormValue("title"))
	if len(title) > 100 {
		title = title[:100]
	}
	if startSec < 0 {
		startSec = 0
	}
	dur := endSec - startSec
	if epID <= 0 || dur <= 0 || dur > 90 {
		writeJSON(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "La duración del clip debe estar entre 1 y 90 segundos"})
		return
	}

	var epTitle, epAudio string
	err := app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(title,''), COALESCE(audio_url,'') FROM episodes WHERE id = ? LIMIT 1`), epID).Scan(&epTitle, &epAudio)
	if err != nil {
		writeJSON(w, http.StatusNotFound, map[string]any{"ok": false, "error": "Episodio no encontrado"})
		return
	}

	candidates := []string{
		epAudio,
		fmt.Sprintf("/storage/media/video/ep_%d/audio.m4a", epID),
		fmt.Sprintf("/storage/media/video/ep_%d/master.mp4", epID),
	}
	srcFile := ""
	for _, c := range candidates {
		c = strings.TrimSpace(c)
		if c == "" {
			continue
		}
		p := c
		if strings.HasPrefix(p, "/media/") || strings.HasPrefix(p, "/storage/") {
			p = filepath.Join(app.cfg.DataDir, strings.TrimPrefix(p, "/"))
		}
		if fi, serr := os.Stat(p); serr == nil && !fi.IsDir() {
			srcFile = p
			break
		}
	}
	if srcFile == "" {
		writeJSON(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "No se encontró archivo local para recortar"})
		return
	}

	ffmpeg, err := exec.LookPath("ffmpeg")
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": "FFmpeg no instalado"})
		return
	}

	clipsDir := filepath.Join(app.cfg.DataDir, "storage", "media", "clips")
	_ = os.MkdirAll(clipsDir, 0o755)
	dest := filepath.Join(clipsDir, fmt.Sprintf("clip_%d_%d.mp3", epID, time.Now().UnixNano()))

	cmd := exec.CommandContext(r.Context(), ffmpeg, "-y",
		"-ss", strconv.Itoa(startSec),
		"-t", strconv.Itoa(dur),
		"-i", srcFile,
		"-vn", "-c:a", "libmp3lame", "-b:a", "128k",
		dest,
	)
	if out, cerr := cmd.CombinedOutput(); cerr != nil {
		_ = os.Remove(dest)
		writeJSON(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": "Error FFmpeg: " + string(out)})
		return
	}

	if title == "" {
		title = fmt.Sprintf("%s (%02d:%02d–%02d:%02d)", epTitle, startSec/60, startSec%60, endSec/60, endSec%60)
	}
	now := time.Now().UTC().Format("2006-01-02T15:04:05Z")
	var id int64
	if app.store.driver == "pgsql" {
		err = app.store.db.QueryRow(app.store.rebind(`
			INSERT INTO episode_clips (episode_id, title, start_sec, end_sec, duration_secs, audio_url, audio_path, created_at)
			VALUES (?, ?, ?, ?, ?, '', ?, ?) RETURNING id`), epID, title, startSec, endSec, dur, dest, now).Scan(&id)
	} else {
		res, ierr := app.store.db.Exec(app.store.rebind(`
			INSERT INTO episode_clips (episode_id, title, start_sec, end_sec, duration_secs, audio_url, audio_path, created_at)
			VALUES (?, ?, ?, ?, ?, '', ?, ?)`), epID, title, startSec, endSec, dur, dest, now)
		err = ierr
		if res != nil {
			id, _ = res.LastInsertId()
		}
	}
	if err != nil {
		_ = os.Remove(dest)
		writeJSON(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": err.Error()})
		return
	}
	audioURL := fmt.Sprintf("/clip/%d/audio.mp3", id)
	_, _ = app.store.db.Exec(app.store.rebind(`UPDATE episode_clips SET audio_url = ? WHERE id = ?`), audioURL, id)
	writeJSON(w, http.StatusCreated, map[string]any{
		"ok": true, "id": id, "title": title, "audio_url": audioURL, "share_url": fmt.Sprintf("/clip/%d", id), "duration_secs": dur,
	})
}

func (app *App) handleClipsDelete(w http.ResponseWriter, r *http.Request) {
	if app.store.CurrentAdminUser(r) == nil {
		writeJSON(w, http.StatusUnauthorized, map[string]any{"ok": false, "error": "Unauthorized"})
		return
	}
	_ = r.ParseMultipartForm(1 << 20)
	_ = r.ParseForm()
	id, _ := strconv.ParseInt(r.FormValue("id"), 10, 64)
	if id <= 0 {
		writeJSON(w, http.StatusBadRequest, map[string]any{"ok": false, "error": "Invalid id"})
		return
	}
	var path string
	_ = app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(audio_path,'') FROM episode_clips WHERE id = ? LIMIT 1`), id).Scan(&path)
	if path != "" {
		_ = os.Remove(path)
	}
	_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM episode_clips WHERE id = ?`), id)
	writeJSON(w, http.StatusOK, map[string]any{"ok": true})
}

func (app *App) handleClipAudio(w http.ResponseWriter, r *http.Request, id int64) {
	var path string
	if err := app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(audio_path,'') FROM episode_clips WHERE id = ? LIMIT 1`), id).Scan(&path); err != nil || path == "" {
		http.NotFound(w, r)
		return
	}
	baseDir := filepath.Clean(filepath.Join(app.cfg.DataDir, "storage", "media", "clips"))
	clean := filepath.Clean(path)
	if !strings.HasPrefix(clean, baseDir+string(filepath.Separator)) {
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}
	w.Header().Set("Content-Disposition", fmt.Sprintf(`inline; filename="clip_%d.mp3"`, id))
	app.serveMediaWithRange(w, r, clean)
}

func (app *App) handleClipPage(w http.ResponseWriter, r *http.Request, id int64) {
	var title, audioURL, epSlug, epTitle, epCover, podSlug, podTitle, podCover string
	var dur int
	err := app.store.db.QueryRow(app.store.rebind(`
		SELECT COALESCE(c.title,''), COALESCE(c.audio_url,''), COALESCE(c.duration_secs,0),
		       e.slug, e.title, COALESCE(e.cover,''), p.slug, p.title, COALESCE(p.cover,'')
		FROM episode_clips c
		JOIN episodes e ON e.id = c.episode_id
		JOIN podcasts p ON p.id = e.podcast_id
		WHERE c.id = ? LIMIT 1`), id).Scan(&title, &audioURL, &dur, &epSlug, &epTitle, &epCover, &podSlug, &podTitle, &podCover)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	cover := epCover
	if cover == "" {
		cover = podCover
	}
	epHref := "/@" + podSlug + "/" + epSlug
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	_, _ = fmt.Fprintf(w, `<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>%s · %s</title>
<meta property="og:title" content="%s">
<meta property="og:description" content="%s · %s (%ds)">
<meta property="og:image" content="%s">
<meta property="og:audio" content="%s">
</head><body style="margin:0;padding:40px 16px;font-family:system-ui;background:#0f172a;color:#f8fafc">
<div style="max-width:600px;margin:0 auto;background:#1e293b;border-radius:16px;padding:24px;border:1px solid rgba(148,163,184,0.2)">
<div style="font-size:12px;color:#94a3b8;text-transform:uppercase">%s · Clip (%ds)</div>
<h1 style="margin:6px 0 4px;font-size:20px">%s</h1>
<div style="font-size:13px;color:#cbd5e1;margin-bottom:16px">%s</div>
<audio controls autoplay src="%s" style="width:100%%;margin-bottom:16px"></audio>
<div style="display:flex;gap:10px;flex-wrap:wrap">
<a href="%s" style="padding:8px 14px;border-radius:8px;background:#ea580c;color:#fff;text-decoration:none;font-size:13px;font-weight:600">Escuchar episodio completo</a>
<a href="%s" download style="padding:8px 14px;border-radius:8px;border:1px solid #475569;color:#f8fafc;text-decoration:none;font-size:13px">Descargar MP3</a>
</div></div></body></html>`,
		html.EscapeString(title), html.EscapeString(podTitle),
		html.EscapeString(title), html.EscapeString(podTitle), html.EscapeString(epTitle), dur,
		html.EscapeString(cover), html.EscapeString(audioURL),
		html.EscapeString(podTitle), dur, html.EscapeString(title), html.EscapeString(epTitle),
		html.EscapeString(audioURL), html.EscapeString(epHref), html.EscapeString(audioURL))
}
