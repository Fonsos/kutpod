package main

import (
	"bytes"
	"embed"
	"encoding/json"
	"fmt"
	"html/template"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/yuin/goldmark"
	"github.com/yuin/goldmark/extension"
	gmhtml "github.com/yuin/goldmark/renderer/html"
)

//go:embed web/templates/*.html
var tmplFS embed.FS

type App struct {
	cfg     *Config
	store   *Store
	limiter *RateLimiter
	tmpl    *template.Template
	md      goldmark.Markdown
	dlWG    sync.WaitGroup
	dlSem   chan struct{}
}

func NewApp(cfg *Config, store *Store) *App {
	dlSem := make(chan struct{}, 64)
	md := goldmark.New(
		goldmark.WithExtensions(extension.GFM, extension.Table),
		goldmark.WithRendererOptions(gmhtml.WithUnsafe()),
	)
	funcs := template.FuncMap{
		"safeHTML": func(s string) template.HTML { return template.HTML(s) },
		"renderMD": func(s string) template.HTML {
			var b bytes.Buffer
			if err := md.Convert([]byte(s), &b); err != nil {
				return template.HTML(s)
			}
			return template.HTML(b.String())
		},
		"fmtDur": func(secs int) string {
			if secs <= 0 {
				return ""
			}
			h := secs / 3600
			m := (secs % 3600) / 60
			s := secs % 60
			if h > 0 {
				return fmt.Sprintf("%d:%02d:%02d", h, m, s)
			}
			return fmt.Sprintf("%d:%02d", m, s)
		},
		"fmtBytes": func(b int64) string {
			if b <= 0 {
				return ""
			}
			if b >= 1024*1024 {
				return fmt.Sprintf("%.1f MB", float64(b)/(1024*1024))
			}
			if b >= 1024 {
				return fmt.Sprintf("%d KB", b/1024)
			}
			return fmt.Sprintf("%d B", b)
		},
		"lower": strings.ToLower,
	}
	tmpl := template.Must(template.New("").Funcs(funcs).ParseFS(tmplFS, "web/templates/*.html"))
	return &App{
		cfg:     cfg,
		store:   store,
		limiter: NewRateLimiter(),
		tmpl:    tmpl,
		md:      md,
		dlSem:   dlSem,
	}
}

func (app *App) WaitDownloads(timeout time.Duration) {
	done := make(chan struct{})
	go func() {
		app.dlWG.Wait()
		close(done)
	}()
	select {
	case <-done:
	case <-time.After(timeout):
	}
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.Header().Set("Access-Control-Allow-Origin", "*")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func apiError(w http.ResponseWriter, status int, code, msg string) {
	writeJSON(w, status, map[string]any{"error": code, "message": msg})
}

var reSlugClean = regexp.MustCompile(`[^a-z0-9]+`)

func makeSlug(s string) string {
	s = strings.ToLower(strings.TrimSpace(s))
	s = reSlugClean.ReplaceAllString(s, "-")
	s = strings.Trim(s, "-")
	if s == "" {
		return fmt.Sprintf("ep-%d", time.Now().Unix())
	}
	return s
}

func (app *App) renderPublic(w http.ResponseWriter, name string, data map[string]any) {
	if data == nil {
		data = map[string]any{}
	}
	settings := app.store.GetSettings()
	pubTheme := settings["public_theme"]
	if pubTheme == "" {
		pubTheme = "light"
	}
	pubAccent := settings["public_accent"]
	if !strings.HasPrefix(pubAccent, "#") || len(pubAccent) != 7 {
		pubAccent = "#ff5f7e"
	}
	siteTitle := settings["instance_name"]
	if siteTitle == "" {
		siteTitle = app.cfg.SiteTitle
	}
	data["SiteTitle"] = siteTitle
	data["Tagline"] = settings["instance_tagline"]
	data["InstanceLogo"] = settings["instance_logo"]
	data["PublicTheme"] = pubTheme
	data["PublicAccent"] = pubAccent
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	if err := app.tmpl.ExecuteTemplate(w, name, data); err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
	}
}

func (app *App) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	if r.Method == http.MethodOptions {
		w.Header().Set("Access-Control-Allow-Origin", "*")
		w.Header().Set("Access-Control-Allow-Methods", "GET, POST, OPTIONS")
		w.Header().Set("Access-Control-Allow-Headers", "Authorization, Content-Type")
		w.WriteHeader(http.StatusNoContent)
		return
	}

	p := r.URL.Path

	if strings.HasPrefix(p, "/media/") || strings.HasPrefix(p, "/storage/media/") || strings.HasPrefix(p, "/assets/") || strings.HasPrefix(p, "/public/assets/") {
		if strings.Contains(p, "..") || strings.Contains(p, "\\") {
			http.Error(w, "Forbidden", http.StatusForbidden)
			return
		}
		rel := strings.TrimPrefix(p, "/")
		baseDir := filepath.Clean(app.cfg.DataDir)
		fp := filepath.Join(baseDir, filepath.Clean(rel))
		if fp == baseDir || strings.HasPrefix(fp, baseDir+string(filepath.Separator)) {
			if _, err := os.Stat(fp); err == nil {
				app.serveMediaWithRange(w, r, fp)
				return
			}
		}
		http.NotFound(w, r)
		return
	}

	if strings.HasPrefix(p, "/protected_media/") {
		app.handleProtectedMedia(w, r)
		return
	}

	if p == "/.well-known/webfinger" {
		app.handleAPWebfinger(w, r)
		return
	}
	if p == "/.well-known/host-meta" {
		app.handleAPHostMeta(w, r)
		return
	}
	if p == "/.well-known/nodeinfo" {
		app.handleNodeInfoDiscovery(w, r)
		return
	}
	if p == "/nodeinfo/2.0" {
		app.handleNodeInfoDoc(w, "2.0")
		return
	}
	if p == "/nodeinfo/2.1" {
		app.handleNodeInfoDoc(w, "2.1")
		return
	}
	if p == "/premium/webhook/stripe" {
		app.handleStripeWebhook(w, r)
		return
	}
	if p == "/premium/webhook/paypal" {
		app.handlePayPalWebhook(w, r)
		return
	}
	if strings.HasPrefix(p, "/p/") {
		app.handlePublicPage(w, r, strings.TrimPrefix(p, "/p/"))
		return
	}
	if strings.HasPrefix(p, "/users/") {
		app.handleAPUsers(w, r)
		return
	}

	if strings.HasPrefix(p, "/api/") {
		app.handleAPI(w, r)
		return
	}

	if p == "/admin" || strings.HasPrefix(p, "/admin/") {
		app.handleAdmin(w, r)
		return
	}

	if strings.HasPrefix(p, "/feed/") {
		slug := strings.Trim(strings.TrimPrefix(p, "/feed/"), "/")
		if strings.HasSuffix(slug, "/video.xml") {
			app.handleVideoFeed(w, r, strings.TrimSuffix(slug, "/video.xml"))
			return
		}
		app.handleFeed(w, r, slug)
		return
	}

	if p == "/clips/list" {
		app.handleClipsList(w, r)
		return
	}
	if p == "/clips/create" {
		app.handleClipsCreate(w, r)
		return
	}
	if p == "/clips/delete" {
		app.handleClipsDelete(w, r)
		return
	}
	if strings.HasPrefix(p, "/clip/") {
		rest := strings.TrimPrefix(p, "/clip/")
		if strings.HasSuffix(rest, "/audio.mp3") {
			idStr := strings.TrimSuffix(rest, "/audio.mp3")
			if cid, err := strconv.ParseInt(idStr, 10, 64); err == nil && cid > 0 {
				app.handleClipAudio(w, r, cid)
				return
			}
		} else if cid, err := strconv.ParseInt(strings.Trim(rest, "/"), 10, 64); err == nil && cid > 0 {
			app.handleClipPage(w, r, cid)
			return
		}
	}

	if p == "/voicemail/submit" {
		app.handleVoicemailSubmit(w, r)
		return
	}
	if p == "/voicemail/list" {
		app.handleVoicemailList(w, r)
		return
	}
	if strings.HasPrefix(p, "/storage/voicemail/") {
		baseDir := filepath.Clean(filepath.Join(app.cfg.DataDir, "storage", "voicemail"))
		rel := filepath.Clean(strings.TrimPrefix(p, "/storage/voicemail/"))
		if strings.HasPrefix(rel, "..") || strings.Contains(rel, "\x00") {
			http.Error(w, "Forbidden", http.StatusForbidden)
			return
		}
		fp := filepath.Join(baseDir, rel)
		if strings.HasPrefix(fp, baseDir+string(filepath.Separator)) {
			app.serveMediaWithRange(w, r, fp)
			return
		}
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}

	if strings.HasPrefix(p, "/r/") {
		segs := strings.Split(strings.Trim(strings.TrimPrefix(p, "/r/"), "/"), "/")
		if len(segs) >= 2 {
			pod, err := app.store.GetPodcastBySlugOrID(segs[0])
			if err == nil {
				if ep, err := app.store.GetEpisode(pod.ID, segs[1]); err == nil {
					if app.dlSem != nil {
						select {
						case app.dlSem <- struct{}{}:
							app.dlWG.Add(1)
							go func(epID int64) {
								defer app.dlWG.Done()
								defer func() { <-app.dlSem }()
								_, _ = app.store.db.Exec(app.store.rebind(`UPDATE episodes SET downloads = downloads + 1 WHERE id = ?`), epID)
							}(ep.ID)
						default:
						}
					}
					w.Header().Set("Cache-Control", "no-store")
					http.Redirect(w, r, ep.AudioURL, http.StatusFound)
					return
				}
			}
		}
		http.NotFound(w, r)
		return
	}

	if p == "/robots.txt" {
		w.Header().Set("Content-Type", "text/plain; charset=utf-8")
		_, _ = w.Write([]byte("User-agent: *\nAllow: /\nSitemap: " + strings.TrimRight(app.cfg.BaseURL, "/") + "/sitemap.xml\n"))
		return
	}

	if p == "/sitemap.xml" {
		app.handleSitemap(w, r)
		return
	}

	// /@show/feed.xml or /@show/feed
	if strings.HasPrefix(p, "/@") {
		rest := strings.Trim(strings.TrimPrefix(p, "/@"), "/")
		segs := strings.Split(rest, "/")
		if len(segs) >= 2 && (segs[1] == "feed.xml" || segs[1] == "feed") {
			app.handleFeed(w, r, segs[0])
			return
		}
		pod, err := app.store.GetPodcastBySlugOrID(segs[0])
		if err != nil {
			http.NotFound(w, r)
			return
		}
		if len(segs) == 1 {
			eps, _ := app.store.ListEpisodes(pod.ID, true, "", "", 200)
			app.renderPublic(w, "show.html", map[string]any{"Podcast": pod, "Episodes": eps, "HasVideo": app.store.PodcastHasReadyVideo(pod.ID)})
			return
		}
		epSlug := segs[1]
		if epSlug == "episodes" && len(segs) >= 3 {
			epSlug = segs[2]
		}
		ep, err := app.store.GetEpisode(pod.ID, epSlug)
		if err != nil {
			http.NotFound(w, r)
			return
		}
		vm, _ := app.store.GetEpisodeMedia(ep.ID)
		chapters := app.loadEpisodeChapters(ep.ChaptersURL)
		cues := app.loadTranscriptCues(ep.TranscriptURL)
		var prevEp, nextEp *Episode
		if allEps, err := app.store.ListEpisodes(pod.ID, true, "", "", 200); err == nil {
			for idx := range allEps {
				if allEps[idx].ID == ep.ID {
					if idx+1 < len(allEps) {
						pCopy := allEps[idx+1]
						prevEp = &pCopy
					}
					if idx > 0 {
						nCopy := allEps[idx-1]
						nextEp = &nCopy
					}
					break
				}
			}
		}
		app.renderPublic(w, "episode.html", map[string]any{
			"Podcast":        pod,
			"Episode":        ep,
			"VideoMedia":     vm,
			"Chapters":       chapters,
			"TranscriptCues": cues,
			"HasTranscript":  ep.TranscriptURL != "",
			"PrevEp":         prevEp,
			"NextEp":         nextEp,
			"HasVoicemail":   app.IsPluginActive("voicemail"),
			"CanCreateClips": app.IsPluginActive("clips") && app.store.CurrentAdminUser(r) != nil,
		})
		return
	}

	if strings.HasPrefix(p, "/embed/") {
		rest := strings.Trim(strings.TrimPrefix(p, "/embed/"), "/")
		rest = strings.TrimPrefix(rest, "@")
		segs := strings.Split(rest, "/")
		if len(segs) >= 2 {
			if pod, err := app.store.GetPodcastBySlugOrID(segs[0]); err == nil {
				if ep, err := app.store.GetEpisode(pod.ID, segs[1]); err == nil {
					app.renderPublic(w, "embed.html", map[string]any{"Podcast": pod, "Episode": ep})
					return
				}
			}
		}
		http.NotFound(w, r)
		return
	}

	pods, _ := app.store.ListPodcasts()
	eps, _ := app.store.ListEpisodes(0, true, "", "", 24)
	var featPod *Podcast
	var featEp *Episode
	if len(eps) > 0 {
		featEp = &eps[0]
		for i := range pods {
			if pods[i].ID == featEp.PodcastID {
				featPod = &pods[i]
				break
			}
		}
	}
	app.renderPublic(w, "home.html", map[string]any{
		"Podcasts":        pods,
		"Episodes":        eps,
		"FeaturedEpisode": featEp,
		"FeaturedPodcast": featPod,
		"Route":           strings.Trim(p, "/"),
	})
}

func (app *App) handleSitemap(w http.ResponseWriter, r *http.Request) {
	base := strings.TrimRight(app.cfg.BaseURL, "/")
	pods, _ := app.store.ListPodcasts()
	eps, _ := app.store.ListEpisodes(0, true, "", "", 1000)
	var sb strings.Builder
	sb.WriteString(`<?xml version="1.0" encoding="UTF-8"?>` + "\n" + `<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">` + "\n")
	sb.WriteString("  <url><loc>" + xmlEsc(base+"/") + "</loc></url>\n")
	for _, p := range pods {
		sb.WriteString("  <url><loc>" + xmlEsc(base+"/@"+p.Slug) + "</loc></url>\n")
	}
	for _, e := range eps {
		sb.WriteString("  <url><loc>" + xmlEsc(base+"/@"+e.PodcastSlug+"/"+e.Slug) + "</loc></url>\n")
	}
	sb.WriteString("</urlset>\n")
	w.Header().Set("Content-Type", "application/xml; charset=utf-8")
	_, _ = w.Write([]byte(sb.String()))
}

func (app *App) handleAPI(w http.ResponseWriter, r *http.Request) {
	route := strings.TrimPrefix(r.URL.Path, "/api/")
	route = strings.Trim(route, "/")

	switch {
	case route == "health":
		writeJSON(w, http.StatusOK, map[string]any{"ok": true, "service": "kutpod"})

	case route == "auth/login" && r.Method == http.MethodPost:
		app.handleAuthLogin(w, r)

	case route == "me" && r.Method == http.MethodGet:
		u, err := app.store.VerifyBearer(r)
		if err != nil {
			apiError(w, http.StatusUnauthorized, "unauthorized", "Token inválido o expirado")
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"user": u})

	case route == "podcasts" && r.Method == http.MethodGet:
		pods, err := app.store.ListPodcasts()
		if err != nil {
			apiError(w, http.StatusInternalServerError, "db_error", err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"items": pods, "podcasts": pods})

	case route == "episodes" && r.Method == http.MethodGet:
		q := r.URL.Query().Get("q")
		tag := r.URL.Query().Get("tag")
		eps, err := app.store.ListEpisodes(0, true, q, tag, 200)
		if err != nil {
			apiError(w, http.StatusInternalServerError, "db_error", err.Error())
			return
		}
		writeJSON(w, http.StatusOK, map[string]any{"items": eps, "total": len(eps)})

	case strings.HasPrefix(route, "podcasts/") && strings.HasSuffix(route, "/episodes"):
		podKey := strings.TrimSuffix(strings.TrimPrefix(route, "podcasts/"), "/episodes")
		pod, err := app.store.GetPodcastBySlugOrID(podKey)
		if err != nil {
			apiError(w, http.StatusNotFound, "not_found", "Podcast no encontrado")
			return
		}
		if r.Method == http.MethodGet {
			publishedOnly := true
			if _, err := app.store.VerifyBearer(r); err == nil {
				publishedOnly = false
			} else if app.store.CurrentAdminUser(r) != nil {
				publishedOnly = false
			}
			eps, _ := app.store.ListEpisodes(pod.ID, publishedOnly, "", "", 200)
			writeJSON(w, http.StatusOK, map[string]any{"items": eps, "episodes": eps})
			return
		}
		if r.Method == http.MethodPost {
			app.handleCreateEpisode(w, r, pod)
			return
		}
		apiError(w, http.StatusMethodNotAllowed, "method_not_allowed", "Método no permitido")

	default:
		// Check podcasts/{id}/episodes/{ep_id}
		segs := strings.Split(route, "/")
		if len(segs) == 4 && segs[0] == "podcasts" && segs[2] == "episodes" && r.Method == http.MethodPost {
			if _, err := app.store.VerifyBearer(r); err != nil {
				apiError(w, http.StatusUnauthorized, "unauthorized", "Autenticación requerida")
				return
			}
			pod, err := app.store.GetPodcastBySlugOrID(segs[1])
			if err != nil {
				apiError(w, http.StatusNotFound, "not_found", "Podcast no encontrado")
				return
			}
			ep, err := app.store.GetEpisode(pod.ID, segs[3])
			if err != nil {
				apiError(w, http.StatusNotFound, "not_found", "Episodio no encontrado")
				return
			}
			_ = r.ParseMultipartForm(64 << 20)
			title := strings.TrimSpace(r.FormValue("title"))
			if title == "" {
				title = ep.Title
			}
			notes := r.FormValue("notes_md")
			if notes == "" {
				notes = ep.NotesMD
			}
			status := r.FormValue("status")
			if status == "" {
				status = ep.Status
			}
			_, err = app.store.db.Exec(`UPDATE episodes SET title = ?, notes_md = ?, status = ?, updated_at = datetime('now') WHERE id = ?`, title, notes, status, ep.ID)
			if err != nil {
				apiError(w, http.StatusInternalServerError, "db_error", err.Error())
				return
			}
			writeJSON(w, http.StatusOK, map[string]any{"ok": true, "id": ep.ID})
			return
		}
		apiError(w, http.StatusNotFound, "not_found", "Ruta API no encontrada")
	}
}

func (app *App) handleAuthLogin(w http.ResponseWriter, r *http.Request) {
	ip := clientIP(r)
	if app.limiter.IsLimited(ip) {
		apiError(w, http.StatusTooManyRequests, "too_many_requests", "Demasiados intentos de acceso. Intenta de nuevo en 15 minutos.")
		return
	}
	var body struct {
		User     string `json:"user"`
		Password string `json:"password"`
		TOTPCode string `json:"totp_code"`
	}
	if err := json.NewDecoder(io.LimitReader(r.Body, 8192)).Decode(&body); err != nil || strings.TrimSpace(body.User) == "" || body.Password == "" {
		apiError(w, http.StatusBadRequest, "bad_request", "Faltan user o password")
		return
	}

	u, err := app.store.FindUserByLogin(strings.TrimSpace(body.User))
	valid := false
	if err == nil {
		if verifyPassword(body.Password, u.PasswordHash) {
			valid = true
		} else {
			var tokID int64
			if err := app.store.db.QueryRow(`SELECT id FROM api_tokens WHERE user_id = ? AND token_hash = ? LIMIT 1`, u.ID, sha256Hex(body.Password)).Scan(&tokID); err == nil {
				valid = true
			}
		}
	}
	if !valid {
		app.limiter.RecordFailure(ip)
		apiError(w, http.StatusUnauthorized, "invalid_credentials", "Usuario o contraseña incorrectos")
		return
	}

	if u.TOTPSecret != "" {
		code := strings.TrimSpace(body.TOTPCode)
		if code == "" {
			apiError(w, http.StatusUnauthorized, "totp_required", "Se requiere un código 2FA (totp_code) válido")
			return
		}
		if !verifyTOTP(u.TOTPSecret, code) {
			app.limiter.RecordFailure(ip)
			apiError(w, http.StatusUnauthorized, "totp_required", "Código 2FA (totp_code) incorrecto o expirado")
			return
		}
	}

	token := randomHex(32)
	ua := r.Header.Get("User-Agent")
	if len(ua) > 120 {
		ua = ua[:120]
	}
	_ = app.store.SaveEditorToken(token, u.ID, ua)
	writeJSON(w, http.StatusOK, map[string]any{
		"token": token,
		"user": map[string]any{
			"id":    u.ID,
			"user":  u.Name,
			"email": u.Email,
			"name":  u.Name,
			"role":  u.Role,
		},
	})
}

func (app *App) handleCreateEpisode(w http.ResponseWriter, r *http.Request, pod *Podcast) {
	u, err := app.store.VerifyBearer(r)
	if err != nil {
		apiError(w, http.StatusUnauthorized, "unauthorized", "Autenticación requerida")
		return
	}
	if err := r.ParseMultipartForm(512 << 20); err != nil {
		apiError(w, http.StatusBadRequest, "bad_request", "Error leyendo multipart: "+err.Error())
		return
	}
	title := strings.TrimSpace(r.FormValue("title"))
	if title == "" {
		apiError(w, http.StatusBadRequest, "bad_request", "Falta title")
		return
	}
	slug := makeSlug(title)
	guid := randomHex(16)
	notes := r.FormValue("notes_md")
	status := r.FormValue("status")
	if status == "" {
		status = "published"
	}
	season, _ := strconv.Atoi(r.FormValue("season"))
	number, _ := strconv.Atoi(r.FormValue("number"))
	dur, _ := strconv.Atoi(r.FormValue("duration_secs"))

	var audioURL, audioMIME string
	var audioBytes int64
	if f, hdr, err := r.FormFile("audio"); err == nil {
		defer f.Close()
		ext := filepath.Ext(hdr.Filename)
		if ext == "" {
			ext = ".mp3"
		}
		dir := filepath.Join(app.cfg.DataDir, "media", pod.Slug)
		_ = os.MkdirAll(dir, 0o755)
		fname := slug + "_" + randomHex(4) + ext
		dstPath := filepath.Join(dir, fname)
		if dst, err := os.Create(dstPath); err == nil {
			n, _ := io.Copy(dst, f)
			_ = dst.Close()
			audioBytes = n
			audioURL = "/media/" + pod.Slug + "/" + fname
			audioMIME = hdr.Header.Get("Content-Type")
			if audioMIME == "" {
				audioMIME = "audio/mpeg"
			}
		}
	}

	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	res, err := app.store.db.Exec(`
		INSERT INTO episodes (podcast_id, guid, slug, title, season, number, notes_md, audio_url, audio_bytes, audio_mime, duration_secs, status, published_at, created_by)
		VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`,
		pod.ID, guid, slug, title, season, number, notes, audioURL, audioBytes, audioMIME, dur, status, now, u.ID)
	if err != nil {
		apiError(w, http.StatusInternalServerError, "db_error", err.Error())
		return
	}
	epID, _ := res.LastInsertId()
	if epID > 0 && audioURL != "" && app.shouldTranscribeEpisode(pod.ID) {
		app.enqueueTranscriptJob("episode", epID, audioURL, pod.Language)
	}
	writeJSON(w, http.StatusCreated, map[string]any{
		"ok":         true,
		"id":         epID,
		"slug":       slug,
		"audio_url":  audioURL,
		"podcast_id": pod.ID,
	})
}


type EpisodeChapter struct {
	StartTime int    `json:"startTime"`
	TimeLabel string `json:"-"`
	Title     string `json:"title"`
	Img       string `json:"img"`
	URL       string `json:"url"`
}

type TranscriptCue struct {
	Start int
	Label string
	Text  string
}

func (app *App) resolveLocalAssetPath(relURL string) string {
	rel := strings.TrimSpace(relURL)
	if rel == "" || strings.HasPrefix(rel, "http://") || strings.HasPrefix(rel, "https://") {
		return ""
	}
	rel = strings.TrimPrefix(rel, "/")
	candidates := []string{
		filepath.Join(app.cfg.DataDir, rel),
		filepath.Join(app.cfg.DataDir, "storage", rel),
	}
	if strings.HasPrefix(rel, "media/") {
		candidates = append(candidates, filepath.Join(app.cfg.DataDir, "storage", "media", strings.TrimPrefix(rel, "media/")))
	}
	for _, c := range candidates {
		if info, err := os.Stat(c); err == nil && !info.IsDir() {
			return c
		}
	}
	return ""
}

func (app *App) loadEpisodeChapters(chaptersURL string) []EpisodeChapter {
	p := app.resolveLocalAssetPath(chaptersURL)
	if p == "" {
		return nil
	}
	raw, err := os.ReadFile(p)
	if err != nil {
		return nil
	}
	var payload struct {
		Chapters []EpisodeChapter `json:"chapters"`
	}
	if err := json.Unmarshal(raw, &payload); err != nil {
		return nil
	}
	for i := range payload.Chapters {
		sec := payload.Chapters[i].StartTime
		if sec < 0 {
			sec = 0
		}
		payload.Chapters[i].TimeLabel = fmt.Sprintf("%d:%02d", sec/60, sec%60)
	}
	return payload.Chapters
}

var vttTimeRe = regexp.MustCompile(`^(?:(\d{1,2}):)?(\d{1,2}):(\d{2})(?:[.,]\d+)?\s+-->`)

func parseCueSec(m []string) int {
	h, _ := strconv.Atoi(m[1])
	min, _ := strconv.Atoi(m[2])
	sec, _ := strconv.Atoi(m[3])
	return h*3600 + min*60 + sec
}

func (app *App) loadTranscriptCues(transcriptURL string) []TranscriptCue {
	p := app.resolveLocalAssetPath(transcriptURL)
	if p == "" {
		return nil
	}
	raw, err := os.ReadFile(p)
	if err != nil {
		return nil
	}
	lines := strings.Split(strings.ReplaceAll(string(raw), "\r\n", "\n"), "\n")
	var cues []TranscriptCue
	for i := 0; i < len(lines); i++ {
		line := strings.TrimSpace(lines[i])
		m := vttTimeRe.FindStringSubmatch(line)
		if m == nil {
			continue
		}
		sec := parseCueSec(m)
		var textParts []string
		for j := i + 1; j < len(lines); j++ {
			t := strings.TrimSpace(lines[j])
			if t == "" {
				i = j
				break
			}
			textParts = append(textParts, t)
			i = j
		}
		text := strings.TrimSpace(strings.Join(textParts, " "))
		if text != "" {
			lbl := fmt.Sprintf("%d:%02d", sec/60, sec%60)
			if sec >= 3600 {
				lbl = fmt.Sprintf("%d:%02d:%02d", sec/3600, (sec%3600)/60, sec%60)
			}
			cues = append(cues, TranscriptCue{Start: sec, Label: lbl, Text: text})
		}
	}
	return cues
}
