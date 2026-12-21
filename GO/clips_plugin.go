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
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "clips": clips, "is_admin": app.store.CurrentAdminUser(r) != nil})
}

func (app *App) handleClipsCreate(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		writeJSON(w, http.StatusMethodNotAllowed, map[string]any{"ok": false, "error": "Method not allowed"})
		return
	}
	if app.store.CurrentAdminUser(r) == nil {
		writeJSON(w, http.StatusForbidden, map[string]any{"ok": false, "error": "Permiso denegado. Debes iniciar sesión para crear clips."})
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

	if flame := findFlameBin(); flame != "" {
		tmpWav := dest + ".tmp.wav"
		wavCmd := exec.CommandContext(r.Context(), ffmpeg, "-y",
			"-ss", strconv.Itoa(startSec),
			"-t", strconv.Itoa(dur),
			"-i", srcFile,
			"-vn", "-ar", "48000", "-ac", "2", "-c:a", "pcm_s16le",
			tmpWav,
		)
		if out, cerr := wavCmd.CombinedOutput(); cerr != nil {
			_ = os.Remove(tmpWav)
			writeJSON(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": "Error FFmpeg WAV: " + string(out)})
			return
		}
		flCmd := exec.CommandContext(r.Context(), flame, "-b", "96", "-q", "2", tmpWav, dest)
		out, cerr := flCmd.CombinedOutput()
		_ = os.Remove(tmpWav)
		if cerr != nil {
			_ = os.Remove(dest)
			writeJSON(w, http.StatusInternalServerError, map[string]any{"ok": false, "error": "Error FLAME: " + string(out)})
			return
		}
	} else {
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
	var title, audioURL, epSlug, epTitle, epCover, podSlug, podTitle, podCover, podColor string
	var dur int
	err := app.store.db.QueryRow(app.store.rebind(`
		SELECT COALESCE(c.title,''), COALESCE(c.audio_url,''), COALESCE(c.duration_secs,0),
		       e.slug, e.title, COALESCE(e.cover,''), p.slug, p.title, COALESCE(p.cover,''), COALESCE(p.color,'#ff5f7e')
		FROM episode_clips c
		JOIN episodes e ON e.id = c.episode_id
		JOIN podcasts p ON p.id = e.podcast_id
		WHERE c.id = ? LIMIT 1`), id).Scan(&title, &audioURL, &dur, &epSlug, &epTitle, &epCover, &podSlug, &podTitle, &podCover, &podColor)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	cover := epCover
	if cover == "" {
		cover = podCover
	}
	if podColor == "" {
		podColor = "#ff5f7e"
	}
	epHref := "/@" + podSlug + "/" + epSlug
	durFmt := fmt.Sprintf("%d:%02d", dur/60, dur%60)
	isEmbed := r.URL.Query().Get("embed") == "1"
	if isEmbed {
		w.Header().Del("X-Frame-Options")
		w.Header().Set("Content-Security-Policy", "frame-ancestors *")
	}
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	_, _ = fmt.Fprintf(w, `<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>%s · %s</title>
<meta property="og:title" content="%s">
<meta property="og:description" content="%s · %s (%ds)">
<meta property="og:image" content="%s">
<meta property="og:audio" content="%s">
<style>
:root{--accent:%s;--bg:#0f172a;--text:#f8fafc;--muted:#94a3b8;--border:rgba(148,163,184,0.2)}
*{box-sizing:border-box}body{margin:0;padding:%s;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:%s;color:var(--text)}
.card{max-width:680px;margin:0 auto;background:#1e293b;border:1px solid var(--border);border-radius:16px;padding:16px 18px}
.row{display:flex;align-items:center;gap:16px}.cov{width:92px;height:92px;border-radius:12px;object-fit:cover;flex-shrink:0}
.eyebrow{font-size:11px;font-weight:700;text-transform:uppercase;color:var(--accent)}.ttl{font-size:16px;font-weight:700;margin:2px 0}.sub{font-size:12.5px;color:var(--muted)}
.bar{display:flex;align-items:center;gap:12px;margin-top:10px}
.play{width:40px;height:40px;border-radius:50%%;border:0;background:var(--accent);color:#fff;cursor:pointer;flex-shrink:0}
.scrub{flex:1;height:6px;border-radius:999px;background:rgba(148,163,184,0.28);cursor:pointer;overflow:hidden}.fill{height:100%%;width:0%%;background:var(--accent)}
.tm{font-family:monospace;font-size:12px;color:var(--muted);white-space:nowrap}
</style></head><body>
<div class="card"><div class="row">%s<div style="flex:1;min-width:0"><div class="eyebrow">%s · CLIP</div><div class="ttl">%s</div><div class="sub">%s</div>
<div class="bar"><button type="button" class="play" id="b">▶</button><div class="scrub" id="sc"><div class="fill" id="fl"></div></div><span class="tm" id="tm">0:00 / %s</span></div>
</div></div>%s</div>
<audio id="a" preload="metadata" src="%s"></audio>
<script>(function(){var a=document.getElementById('a'),b=document.getElementById('b'),sc=document.getElementById('sc'),fl=document.getElementById('fl'),tm=document.getElementById('tm'),D=%d;function f(s){s=Math.max(0,Math.floor(s||0));return Math.floor(s/60)+':'+String(s%%60).padStart(2,'0');}b.onclick=function(){if(a.paused)a.play();else a.pause();};a.onplay=function(){b.textContent='❚❚';};a.onpause=a.onended=function(){b.textContent='▶';};a.ontimeupdate=function(){var d=a.duration||D||1,c=a.currentTime||0;fl.style.width=Math.min(100,(c/d)*100)+'%%';tm.textContent=f(c)+' / '+f(d);};sc.onclick=function(e){var r=sc.getBoundingClientRect(),d=a.duration||D||0;if(d>0)a.currentTime=Math.max(0,Math.min(1,(e.clientX-r.left)/r.width))*d;};})();</script>
</body></html>`,
		html.EscapeString(title), html.EscapeString(podTitle),
		html.EscapeString(title), html.EscapeString(podTitle), html.EscapeString(epTitle), dur,
		html.EscapeString(cover), html.EscapeString(audioURL),
		html.EscapeString(podColor),
		func() string { if isEmbed { return "0" }; return "32px 16px" }(),
		func() string { if isEmbed { return "transparent" }; return "#0f172a" }(),
		func() string { if cover == "" { return "" }; return `<img class="cov" src="` + html.EscapeString(cover) + `" alt="">` }(),
		html.EscapeString(podTitle), html.EscapeString(title), html.EscapeString(epTitle), html.EscapeString(durFmt),
		func() string {
			if isEmbed { return "" }
			return fmt.Sprintf(`<div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:14px;padding-top:12px;border-top:1px solid var(--border)"><a href="%s" style="padding:8px 14px;border-radius:8px;background:var(--accent);color:#fff;text-decoration:none;font-size:13px;font-weight:600">Escuchar episodio completo</a><a href="%s" download style="padding:8px 14px;border-radius:8px;border:1px solid var(--border);color:#f8fafc;text-decoration:none;font-size:13px">Descargar MP3</a></div>`, html.EscapeString(epHref), html.EscapeString(audioURL))
		}(),
		html.EscapeString(audioURL), dur)
}

func (app *App) handleAdminClips(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method == http.MethodPost {
		_ = r.ParseForm()
		act := r.FormValue("clip_action")
		id, _ := strconv.ParseInt(r.FormValue("id"), 10, 64)
		if id > 0 && act == "delete" {
			var p string
			_ = app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(audio_path,'') FROM episode_clips WHERE id = ? LIMIT 1`), id).Scan(&p)
			if p != "" {
				_ = os.Remove(p)
			}
			_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM episode_clips WHERE id = ?`), id)
			http.Redirect(w, r, "/admin/clips?deleted=1", http.StatusSeeOther)
			return
		}
		if id > 0 && act == "edit" {
			t := strings.TrimSpace(r.FormValue("title"))
			if len(t) > 100 {
				t = t[:100]
			}
			if t != "" {
				_, _ = app.store.db.Exec(app.store.rebind(`UPDATE episode_clips SET title = ? WHERE id = ?`), t, id)
			}
			http.Redirect(w, r, "/admin/clips?saved=1", http.StatusSeeOther)
			return
		}
	}
	rows, _ := app.store.db.Query(`SELECT c.id, c.episode_id, COALESCE(c.title,''), c.start_sec, c.end_sec, c.duration_secs, COALESCE(c.audio_url,''), COALESCE(e.title,'') FROM episode_clips c LEFT JOIN episodes e ON e.id = c.episode_id ORDER BY c.id DESC`)
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	var b strings.Builder
	b.WriteString(`<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Clips — Admin</title><link rel="stylesheet" href="/assets/styles.css"></head><body style="padding:2rem;background:#0b0f19;color:#f1f5f9;font-family:system-ui"><div style="max-width:980px;margin:0 auto"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.5rem"><h1>Clips de Audio</h1><a href="/admin" style="color:#818cf8">← Volver al panel</a></div>`)
	b.WriteString(`<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid #1e293b;text-align:left"><th>ID</th><th>Episodio</th><th>Título</th><th>Rango</th><th>Audio</th><th></th></tr></thead><tbody>`)
	if rows != nil {
		defer rows.Close()
		for rows.Next() {
			var id, epID int64
			var s, e, dur int
			var title, aURL, epTitle string
			if rows.Scan(&id, &epID, &title, &s, &e, &dur, &aURL, &epTitle) == nil {
				b.WriteString(fmt.Sprintf(`<tr style="border-bottom:1px solid #1e293b"><td style="padding:8px">#%d</td><td style="padding:8px">%s</td><td style="padding:8px"><form method="POST" style="display:flex;gap:6px;margin:0"><input type="hidden" name="clip_action" value="edit"><input type="hidden" name="id" value="%d"><input name="title" value="%s" style="padding:4px 8px;border-radius:6px;border:1px solid #334155;background:#0f172a;color:#f8fafc"><button type="submit" style="padding:4px 8px;border-radius:6px;border:1px solid #334155;background:#1e293b;color:#fff;cursor:pointer">Guardar</button></form></td><td style="padding:8px">%02d:%02d–%02d:%02d (%ds)</td><td style="padding:8px"><audio controls preload="none" src="%s" style="height:32px"></audio></td><td style="padding:8px"><a href="/clip/%d" target="_blank" style="color:#818cf8;margin-right:8px">Ver</a><form method="POST" style="display:inline;margin:0"><input type="hidden" name="clip_action" value="delete"><input type="hidden" name="id" value="%d"><button type="submit" style="background:#991b1b;color:#fff;border:0;border-radius:6px;padding:4px 8px;cursor:pointer">Eliminar</button></form></td></tr>`,
					id, html.EscapeString(epTitle), id, html.EscapeString(title), s/60, s%60, e/60, e%60, dur, html.EscapeString(aURL), id, id))
			}
		}
	}
	b.WriteString(`</tbody></table></div></body></html>`)
	_, _ = w.Write([]byte(b.String()))
}
