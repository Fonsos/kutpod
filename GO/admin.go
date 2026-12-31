package main

import (
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"

	"golang.org/x/crypto/bcrypt"
)

func (app *App) renderAdmin(w http.ResponseWriter, tmplName, pageSlug, title string, user *User, data map[string]any) {
	if data == nil {
		data = map[string]any{}
	}
	settings := app.store.GetSettings()
	theme := settings["admin_theme"]
	if theme == "" {
		theme = "dark"
	}
	accent := settings["admin_accent"]
	if !strings.HasPrefix(accent, "#") || len(accent) != 7 {
		accent = "#ff5f7e"
	}
	data["Page"] = pageSlug
	data["Title"] = title
	data["User"] = user
	data["AdminTheme"] = theme
	data["AdminAccent"] = accent
	data["InstanceLogo"] = settings["instance_logo"]
	data["UnreadAlerts"] = app.store.UnreadAlertsCount()
	if user != nil && len(user.Name) > 0 {
		data["UserInitial"] = strings.ToUpper(user.Name[:1])
	} else {
		data["UserInitial"] = "K"
	}
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	if err := app.tmpl.ExecuteTemplate(w, tmplName, data); err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
	}
}

func (app *App) handleAdmin(w http.ResponseWriter, r *http.Request) {
	p := r.URL.Path
	if r.URL.Query().Get("action") == "logout" || p == "/admin/logout" {
		if c, err := r.Cookie(adminCookieName); err == nil {
			app.store.DeleteSession(c.Value)
		}
		clearAdminCookie(w)
		http.Redirect(w, r, "/admin/login", http.StatusSeeOther)
		return
	}

	if p == "/admin/login" || p == "/admin/login.php" {
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			login := strings.TrimSpace(r.FormValue("email"))
			if login == "" {
				login = strings.TrimSpace(r.FormValue("user"))
			}
			pass := r.FormValue("password")
			totp := strings.TrimSpace(r.FormValue("totp_code"))
			ip := clientIP(r)

			if app.limiter.IsLimited(ip) {
				app.renderAdmin(w, "admin_login.html", "login", "Entrar", nil, map[string]any{"Error": "Demasiados intentos. Espera 15 minutos."})
				return
			}
			u, err := app.store.FindUserByLogin(login)
			if err != nil || !verifyPassword(pass, u.PasswordHash) {
				app.limiter.RecordFailure(ip)
				app.renderAdmin(w, "admin_login.html", "login", "Entrar", nil, map[string]any{"Error": "Usuario o contraseña incorrectos"})
				return
			}
			if u.TOTPSecret != "" {
				if totp == "" {
					app.renderAdmin(w, "admin_login.html", "login", "Verificación 2FA", nil, map[string]any{
						"NeedTOTP": true, "Email": login, "Password": pass,
					})
					return
				}
				if !verifyTOTP(u.TOTPSecret, totp) {
					app.limiter.RecordFailure(ip)
					app.renderAdmin(w, "admin_login.html", "login", "Verificación 2FA", nil, map[string]any{
						"NeedTOTP": true, "Email": login, "Password": pass, "Error": "Código 2FA inválido",
					})
					return
				}
			}
			tok := randomHex(32)
			_ = app.store.CreateSession(tok, u.ID, ip, r.UserAgent())
			setAdminCookie(w, r, tok)
			http.Redirect(w, r, "/admin/", http.StatusSeeOther)
			return
		}
		app.renderAdmin(w, "admin_login.html", "login", "Entrar", nil, nil)
		return
	}

	if p == "/admin/forgot" || p == "/admin/forgot.php" || p == "/admin/reset" || p == "/admin/reset.php" || p == "/admin/recover" || p == "/admin/recover.php" {
		msg := ""
		if r.Method == http.MethodPost {
			msg = "Si el correo existe en la instancia, recibirás las instrucciones de recuperación."
		}
		app.renderAdmin(w, "admin_forgot.html", "forgot", "Recuperar contraseña", nil, map[string]any{"Message": msg})
		return
	}

	user := app.store.CurrentAdminUser(r)
	if user == nil {
		http.Redirect(w, r, "/admin/login", http.StatusSeeOther)
		return
	}

	page := strings.TrimPrefix(p, "/admin")
	page = strings.Trim(page, "/")
	if page == "" || page == "index.php" {
		page = r.URL.Query().Get("page")
		if page == "" {
			page = "overview"
		}
	}

	switch {
	case page == "overview":
		pods, _ := app.store.ListPodcasts()
		eps, _ := app.store.ListEpisodes(0, false, "", "", 12)
		var totalDL int64
		for _, pod := range pods {
			totalDL += pod.Downloads
		}
		app.renderAdmin(w, "admin_overview.html", "overview", "Resumen", user, map[string]any{
			"Podcasts": pods, "Episodes": eps, "TotalPodcasts": len(pods), "TotalDownloads": totalDL,
		})

	case page == "podcasts":
		pods, _ := app.store.ListPodcasts()
		app.renderAdmin(w, "admin_podcasts.html", "podcasts", "Podcasts", user, map[string]any{"Podcasts": pods})

	case strings.HasPrefix(page, "podcast"):
		slug := strings.Trim(strings.TrimPrefix(page, "podcast"), "/")
		if slug == "" {
			slug = r.URL.Query().Get("slug")
		}
		pod, err := app.store.GetPodcastBySlugOrID(slug)
		if err != nil {
			http.Redirect(w, r, "/admin/podcasts", http.StatusSeeOther)
			return
		}
		eps, _ := app.store.ListEpisodes(pod.ID, false, "", "", 200)
		app.renderAdmin(w, "admin_podcast.html", "podcast", pod.Title, user, map[string]any{
			"Podcast": pod, "Episodes": eps,
		})

	case page == "new-podcast":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			title := strings.TrimSpace(r.FormValue("title"))
			slug := makeSlug(r.FormValue("slug"))
			if r.FormValue("slug") == "" {
				slug = makeSlug(title)
			}
			_, err := app.store.db.Exec(`INSERT INTO podcasts (slug, title, description, author, owner_email, language, category, guid, op3, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, 'published')`,
				slug, title, r.FormValue("description"), r.FormValue("author"), r.FormValue("owner_email"), r.FormValue("language"), r.FormValue("category"), randomHex(16))
			if err == nil {
				http.Redirect(w, r, "/admin/podcast/"+slug, http.StatusSeeOther)
				return
			}
		}
		app.renderAdmin(w, "admin_new_podcast.html", "new-podcast", "Nuevo podcast", user, nil)

	case page == "new-episode":
		pods, _ := app.store.ListPodcasts()
		if r.Method == http.MethodPost {
			_ = r.ParseMultipartForm(512 << 20)
			podKey := r.FormValue("podcast_id")
			pod, err := app.store.GetPodcastBySlugOrID(podKey)
			if err == nil {
				title := strings.TrimSpace(r.FormValue("title"))
				slug := makeSlug(r.FormValue("custom_slug"))
				if slug == "" {
					slug = makeSlug(title)
				}
				epType := r.FormValue("ep_type")
				if epType != "trailer" && epType != "bonus" {
					epType = "full"
				}
				parental := r.FormValue("parental")
				if parental != "explicit" {
					parental = "clean"
				}
				var coverURL string
				if cf, chdr, cerr := r.FormFile("cover"); cerr == nil {
					defer cf.Close()
					cdir := filepath.Join(app.cfg.DataDir, "media", pod.Slug)
					_ = os.MkdirAll(cdir, 0o755)
					cname := "ep_" + slug + "_" + randomHex(4) + strings.ToLower(filepath.Ext(chdr.Filename))
					if cdst, oerr := os.Create(filepath.Join(cdir, cname)); oerr == nil {
						_, _ = io.Copy(cdst, cf)
						_ = cdst.Close()
						coverURL = "/media/" + pod.Slug + "/" + cname
					}
				}
				var audioURL, audioMIME string
				var audioBytes int64
				if f, hdr, err := r.FormFile("audio"); err == nil {
					defer f.Close()
					dir := filepath.Join(app.cfg.DataDir, "media", pod.Slug)
					_ = os.MkdirAll(dir, 0o755)
					fname := slug + "_" + randomHex(4) + filepath.Ext(hdr.Filename)
					fullPath := filepath.Join(dir, fname)
					if dst, err := os.Create(fullPath); err == nil {
						audioBytes, _ = io.Copy(dst, f)
						_ = dst.Close()
						if shouldEncodeWithFlame(fullPath) {
							mp3Name := slug + "_" + randomHex(4) + ".mp3"
							mp3Path := filepath.Join(dir, mp3Name)
							if encodeMP3WithFlame(fullPath, mp3Path) == nil {
								_ = os.Remove(fullPath)
								if st, stErr := os.Stat(mp3Path); stErr == nil {
									audioBytes = st.Size()
								}
								fname = mp3Name
							}
						}
						audioURL = "/media/" + pod.Slug + "/" + fname
						audioMIME = "audio/mpeg"
					}
				} else if rawURL := strings.TrimSpace(r.FormValue("audio_url")); strings.HasPrefix(rawURL, "https://") || strings.HasPrefix(rawURL, "http://") || strings.HasPrefix(rawURL, "/") {
					audioURL = rawURL
					audioMIME = "audio/mpeg"
				}
				season, _ := strconv.Atoi(r.FormValue("season"))
				number, _ := strconv.Atoi(r.FormValue("number"))
				dur, _ := strconv.Atoi(r.FormValue("duration_secs"))
				now := time.Now().UTC().Format("2006-01-02 15:04:05")
				pubAt := now
				if rawPub := strings.TrimSpace(r.FormValue("publish_at")); rawPub != "" {
					if t, terr := time.Parse("2006-01-02T15:04", rawPub); terr == nil {
						pubAt = t.UTC().Format("2006-01-02 15:04:05")
					}
				}
				var epID int64
				if app.store.driver == "pgsql" {
					_ = app.store.db.QueryRow(app.store.rebind(`INSERT INTO episodes (podcast_id, guid, slug, title, season, number, ep_type, parental, notes_md, audio_url, audio_bytes, audio_mime, duration_secs, cover, transcript_url, chapters_url, status, published_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id`),
						pod.ID, randomHex(16), slug, title, season, number, epType, parental, r.FormValue("notes_md"), audioURL, audioBytes, audioMIME, dur, coverURL, strings.TrimSpace(r.FormValue("transcript_url")), strings.TrimSpace(r.FormValue("chapters_url")), r.FormValue("status"), pubAt, user.ID).Scan(&epID)
				} else {
					res, _ := app.store.db.Exec(app.store.rebind(`INSERT INTO episodes (podcast_id, guid, slug, title, season, number, ep_type, parental, notes_md, audio_url, audio_bytes, audio_mime, duration_secs, cover, transcript_url, chapters_url, status, published_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)`),
						pod.ID, randomHex(16), slug, title, season, number, epType, parental, r.FormValue("notes_md"), audioURL, audioBytes, audioMIME, dur, coverURL, strings.TrimSpace(r.FormValue("transcript_url")), strings.TrimSpace(r.FormValue("chapters_url")), r.FormValue("status"), pubAt, user.ID)
					if res != nil {
						epID, _ = res.LastInsertId()
					}
				}
				if epID > 0 {
					if audioURL != "" && app.shouldTranscribeEpisode(pod.ID) {
						app.enqueueTranscriptJob("episode", epID, audioURL, pod.Language)
					}
					incVideoRSS := r.FormValue("include_video_in_rss") == "1"
					if vf, vhdr, verr := r.FormFile("video"); verr == nil {
						defer vf.Close()
						vext := strings.ToLower(filepath.Ext(vhdr.Filename))
						switch vext {
						case ".mp4", ".mov", ".mkv", ".webm", ".m4v":
							vdir := filepath.Join(app.cfg.DataDir, "storage", "media", "video_uploads")
							_ = os.MkdirAll(vdir, 0o755)
							vdest := filepath.Join(vdir, fmt.Sprintf("ep_%d_%d%s", epID, time.Now().Unix(), vext))
							if vout, oerr := os.Create(vdest); oerr == nil {
								_, _ = io.Copy(vout, vf)
								_ = vout.Close()
								_, _ = app.store.EnqueueVideoJob(epID, vdest)
							}
						}
					}
					if incVideoRSS {
						m, _ := app.store.GetEpisodeMedia(epID)
						if m == nil {
							m = &EpisodeMedia{EpisodeID: epID, Status: "pending"}
						}
						m.IncludeVideoInRSS = true
						_ = app.store.UpsertEpisodeMedia(m)
					}
				}
				http.Redirect(w, r, "/admin/podcast/"+pod.Slug, http.StatusSeeOther)
				return
			}
		}
		app.renderAdmin(w, "admin_new_episode.html", "new-episode", "Nuevo episodio", user, map[string]any{"Podcasts": pods})

	case page == "alerts":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			switch r.FormValue("action") {
			case "delete_one":
				_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM alerts WHERE id = ?`), r.FormValue("id"))
			case "clear_all":
				_, _ = app.store.db.Exec(`DELETE FROM alerts`)
			}
			http.Redirect(w, r, "/admin/alerts", http.StatusSeeOther)
			return
		}
		_, _ = app.store.db.Exec(`UPDATE alerts SET read_at = datetime('now') WHERE read_at IS NULL`)
		tab := strings.TrimSpace(r.URL.Query().Get("tab"))
		if tab == "" {
			tab = "all"
		}
		allAlerts := app.store.ListAlerts(200)
		counts := map[string]int{"all": len(allAlerts)}
		var filtered []Alert
		for _, a := range allAlerts {
			cat := a.Kind
			if cat != "voicemail" && cat != "fediverse" && cat != "downloads" && cat != "milestones" {
				cat = "system"
			}
			counts[cat]++
			if tab == "all" || cat == tab {
				filtered = append(filtered, a)
			}
		}
		app.renderAdmin(w, "admin_alerts.html", "alerts", "Alertas", user, map[string]any{
			"Alerts": filtered,
			"Tab":    tab,
			"Counts": counts,
		})

	case page == "import":
		var msg, errMsg string
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			feedURL := strings.TrimSpace(r.FormValue("feed_url"))
			slug, cnt, err := app.importRSSFeed(feedURL)
			if err != nil {
				errMsg = err.Error()
			} else {
				msg = fmt.Sprintf("Importados %d episodios en el podcast '%s'", cnt, slug)
			}
		}
		app.renderAdmin(w, "admin_import.html", "import", "Importar RSS", user, map[string]any{
			"Message": msg, "Error": errMsg,
		})

	case page == "queue":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			epID, _ := strconv.ParseInt(r.FormValue("episode_id"), 10, 64)
			var podID int64
			_ = app.store.db.QueryRow(`SELECT podcast_id FROM episodes WHERE id = ?`, epID).Scan(&podID)
			if ep, err := app.store.GetEpisode(podID, strconv.FormatInt(epID, 10)); err == nil {
				app.enqueueFFmpegJob(ep)
			}
			http.Redirect(w, r, "/admin/queue", http.StatusSeeOther)
			return
		}
		eps, _ := app.store.ListEpisodes(0, false, "", "", 100)
		ffmpegMu.Lock()
		jobsCopy := append([]FFmpegJob(nil), ffmpegJobs...)
		ffmpegMu.Unlock()
		app.renderAdmin(w, "admin_queue.html", "queue", "Cola FFmpeg", user, map[string]any{
			"Jobs": jobsCopy, "Episodes": eps,
		})

	case page == "premium":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			act := r.FormValue("action")
			if act == "settings" {
				for _, k := range []string{"stripe_public_key", "stripe_secret_key", "paypal_client_id", "paypal_secret"} {
					_ = app.store.SetSetting(k, r.FormValue(k))
				}
			} else if act == "add_sub" {
				podID, _ := strconv.ParseInt(r.FormValue("podcast_id"), 10, 64)
				_, _ = app.store.db.Exec(`INSERT INTO subscriptions (podcast_id, email, token, provider, status) VALUES (?, ?, ?, 'manual', 'active')`,
					podID, r.FormValue("email"), randomHex(16))
			} else if act == "revoke" {
				_, _ = app.store.db.Exec(`UPDATE subscriptions SET status = 'cancelled' WHERE id = ?`, r.FormValue("id"))
			}
			http.Redirect(w, r, "/admin/premium", http.StatusSeeOther)
			return
		}
		pods, _ := app.store.ListPodcasts()
		rows, _ := app.store.db.Query(`SELECT s.id, p.title, s.email, s.token, s.provider, s.status FROM subscriptions s JOIN podcasts p ON p.id = s.podcast_id ORDER BY s.id DESC LIMIT 100`)
		var subs []map[string]any
		if rows != nil {
			defer rows.Close()
			for rows.Next() {
				var id int64
				var pt, em, tok, prov, st string
				if rows.Scan(&id, &pt, &em, &tok, &prov, &st) == nil {
					subs = append(subs, map[string]any{"ID": id, "Podcast": pt, "Email": em, "Token": tok, "Provider": prov, "Status": st})
				}
			}
		}
		app.renderAdmin(w, "admin_premium.html", "premium", "Suscripciones Premium", user, map[string]any{
			"Podcasts": pods, "Subscriptions": subs, "Settings": app.store.GetSettings(),
		})

	case page == "analytics":
		var importMsg string
		if r.Method == http.MethodPost {
			if cnt, err := app.handleExternalCSVImport(r); err == nil {
				importMsg = fmt.Sprintf("Importadas %d filas de métricas externas", cnt)
			}
		}
		pods, _ := app.store.ListPodcasts()
		eps, _ := app.store.ListEpisodes(0, true, "", "", 100)
		var totalDL, totalEps, maxPodDL, maxEpDL int64
		for _, p := range pods {
			totalDL += p.Downloads
			totalEps += int64(p.EpisodeCount)
			if p.Downloads > maxPodDL {
				maxPodDL = p.Downloads
			}
		}
		for _, e := range eps {
			if e.Downloads > maxEpDL {
				maxEpDL = e.Downloads
			}
		}
		if maxPodDL < 1 {
			maxPodDL = 1
		}
		if maxEpDL < 1 {
			maxEpDL = 1
		}
		avgDL := int64(0)
		if totalEps > 0 {
			avgDL = totalDL / totalEps
		}
		app.renderAdmin(w, "admin_analytics.html", "analytics", "Estadísticas", user, map[string]any{
			"Podcasts": pods, "Episodes": eps, "ImportMsg": importMsg,
			"TotalDL": totalDL, "TotalEps": totalEps, "TotalPods": len(pods), "AvgDL": avgDL,
			"MaxPodDL": maxPodDL, "MaxEpDL": maxEpDL,
		})

	case page == "preferences":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			for _, k := range []string{"instance_name", "instance_tagline", "instance_domain", "instance_lang", "rss_limit", "public_theme", "public_accent", "admin_theme", "admin_accent", "admin_mastodon_url", "smtp_host", "smtp_port", "smtp_user", "smtp_pass", "from_email", "alert_email_to"} {
				if v, ok := r.Form[k]; ok && len(v) > 0 {
					_ = app.store.SetSetting(k, strings.TrimSpace(v[0]))
				}
			}
			selectedKinds := r.Form["alert_email_kinds"]
			if selectedKinds == nil {
				selectedKinds = []string{}
			}
			if b, err := json.Marshal(selectedKinds); err == nil {
				_ = app.store.SetSetting("alert_email_kinds", string(b))
			}
			if r.FormValue("transcript_voicemail_enabled") == "1" {
				_ = app.store.SetSetting("transcript_voicemail_enabled", "1")
			} else {
				_ = app.store.SetSetting("transcript_voicemail_enabled", "0")
			}
			if r.FormValue("transcript_episodes_enabled") == "1" {
				_ = app.store.SetSetting("transcript_episodes_enabled", "1")
			} else {
				_ = app.store.SetSetting("transcript_episodes_enabled", "0")
			}
			http.Redirect(w, r, "/admin/preferences?saved=1", http.StatusSeeOther)
			return
		}
		settings := app.store.GetSettings()
		kindMap := map[string]bool{}
		var parsedKinds []string
		if raw := settings["alert_email_kinds"]; raw != "" {
			_ = json.Unmarshal([]byte(raw), &parsedKinds)
			for _, k := range parsedKinds {
				kindMap[k] = true
			}
		}
		vmTr := settings["transcript_voicemail_enabled"] == "" || settings["transcript_voicemail_enabled"] == "1"
		epTr := settings["transcript_episodes_enabled"] == "" || settings["transcript_episodes_enabled"] == "1"
		app.renderAdmin(w, "admin_preferences.html", "preferences", "Preferencias", user, map[string]any{
			"Settings": settings, "Saved": r.URL.Query().Get("saved") == "1", "AlertKinds": kindMap,
			"TranscriptVoicemail": vmTr, "TranscriptEpisodes": epTr,
		})

	case strings.HasPrefix(page, "edit-user"):
		uid := strings.Trim(strings.TrimPrefix(page, "edit-user"), "/")
		if uid == "" {
			uid = r.URL.Query().Get("id")
		}
		uidNum, _ := strconv.ParseInt(uid, 10, 64)
		var editU User
		if err := app.store.db.QueryRow(app.store.rebind(`SELECT id, email, name, role FROM users WHERE id = ? LIMIT 1`), uidNum).Scan(&editU.ID, &editU.Email, &editU.Name, &editU.Role); err != nil {
			http.Redirect(w, r, "/admin/users", http.StatusSeeOther)
			return
		}
		saved := false
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			name := strings.TrimSpace(r.FormValue("name"))
			email := strings.TrimSpace(r.FormValue("email"))
			role := strings.TrimSpace(r.FormValue("role"))
			if role == "" {
				role = editU.Role
			}
			_, _ = app.store.db.Exec(app.store.rebind(`UPDATE users SET name = ?, email = ?, role = ? WHERE id = ?`), name, email, role, editU.ID)
			if np := r.FormValue("password"); np != "" {
				if hash, herr := bcrypt.GenerateFromPassword([]byte(np), bcrypt.DefaultCost); herr == nil {
					_, _ = app.store.db.Exec(app.store.rebind(`UPDATE users SET password_hash = ? WHERE id = ?`), string(hash), editU.ID)
				}
			}
			editU.Name, editU.Email, editU.Role = name, email, role
			saved = true
		}
		app.renderAdmin(w, "admin_edit_user.html", "users", "Editar usuario", user, map[string]any{"EditUser": editU, "Saved": saved})

	case page == "broadcast":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			_ = app.store.SetSetting("live_stream_url", strings.TrimSpace(r.FormValue("live_stream_url")))
			_ = app.store.SetSetting("live_title", strings.TrimSpace(r.FormValue("live_title")))
			if r.FormValue("live_active") == "1" {
				_ = app.store.SetSetting("live_active", "1")
			} else {
				_ = app.store.SetSetting("live_active", "0")
			}
			http.Redirect(w, r, "/admin/broadcast?saved=1", http.StatusSeeOther)
			return
		}
		app.renderAdmin(w, "admin_broadcast.html", "broadcast", "Broadcast", user, map[string]any{
			"Settings": app.store.GetSettings(), "Saved": r.URL.Query().Get("saved") == "1",
		})

	case page == "update":
		app.renderAdmin(w, "admin_update.html", "update", "Actualizaciones", user, nil)

	case page == "users":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			hash, _ := bcrypt.GenerateFromPassword([]byte(r.FormValue("password")), bcrypt.DefaultCost)
			_, _ = app.store.db.Exec(`INSERT INTO users (email, name, password_hash, role) VALUES (?, ?, ?, ?)`,
				r.FormValue("email"), r.FormValue("name"), string(hash), r.FormValue("role"))
			http.Redirect(w, r, "/admin/users", http.StatusSeeOther)
			return
		}
		app.renderAdmin(w, "admin_users.html", "users", "Usuarios", user, map[string]any{
			"Users": app.store.ListUsers(),
		})

	case page == "api":
		var createdToken string
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			act := r.FormValue("action")
			if act == "create" {
				rawTok := "kp_" + randomHex(24)
				pref := rawTok[:10]
				_, _ = app.store.db.Exec(`INSERT INTO api_tokens (user_id, label, token_hash, prefix, created_at) VALUES (?, ?, ?, ?, ?)`,
					user.ID, r.FormValue("label"), sha256Hex(rawTok), pref, time.Now().Unix())
				createdToken = rawTok
			} else if act == "delete" {
				_, _ = app.store.db.Exec(`DELETE FROM api_tokens WHERE id = ? AND user_id = ?`, r.FormValue("id"), user.ID)
			}
		}
		app.renderAdmin(w, "admin_api.html", "api", "API · Kut Editor", user, map[string]any{
			"Tokens": app.store.ListAPITokens(user.ID), "CreatedToken": createdToken,
		})

	case page == "voicemail":
		app.handleAdminVoicemail(w, r, user)
	case page == "clips":
		app.handleAdminClips(w, r, user)
		return

	case strings.HasPrefix(r.URL.Path, "/admin/episodes/") && strings.HasSuffix(r.URL.Path, "/upload-video"):
		raw := strings.TrimSuffix(strings.TrimPrefix(r.URL.Path, "/admin/episodes/"), "/upload-video")
		epID, _ := strconv.ParseInt(raw, 10, 64)
		app.handleVideoUpload(w, r, epID)
		return

	case strings.HasPrefix(r.URL.Path, "/admin/episodes/") && strings.HasSuffix(r.URL.Path, "/export-video"):
		raw := strings.TrimSuffix(strings.TrimPrefix(r.URL.Path, "/admin/episodes/"), "/export-video")
		epID, _ := strconv.ParseInt(raw, 10, 64)
		app.handleExportVideoPackage(w, r, epID)
		return

	case page == "plugins":
		if r.URL.Query().Get("action") == "settings" {
			pid := strings.TrimSpace(r.URL.Query().Get("plugin"))
			if r.Method == http.MethodPost {
				_ = r.ParseForm()
				msg, err := app.SavePluginSettings(pid, r.Form)
				if err != nil {
					http.Error(w, err.Error(), http.StatusBadRequest)
					return
				}
				w.Header().Set("Content-Type", "application/json; charset=utf-8")
				_ = json.NewEncoder(w).Encode(map[string]any{"ok": true, "plugin": pid, "message": msg})
				return
			}
		}
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			_ = app.SaveActivePlugins(r.Form["plugins[]"])
			http.Redirect(w, r, "/admin/plugins?saved=1", http.StatusSeeOther)
			return
		}
		app.renderAdmin(w, "admin_plugins.html", "plugins", "Plugins", user, map[string]any{
			"Plugins": app.ListAllPluginsWithParity(), "Saved": r.URL.Query().Get("saved") == "1",
			"Settings": app.store.GetSettings(),
		})

	case page == "fediverse":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			if r.FormValue("action") == "delete_follower" {
				_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM fediverse_followers WHERE id = ?`), r.FormValue("id"))
			}
			http.Redirect(w, r, "/admin/fediverse", http.StatusSeeOther)
			return
		}
		pods, _ := app.store.ListPodcasts()
		rows, _ := app.store.db.Query(`SELECT f.id, p.title, f.handle, f.followed_at FROM fediverse_followers f JOIN podcasts p ON p.id = f.podcast_id ORDER BY f.id DESC LIMIT 200`)
		var followers []map[string]any
		if rows != nil {
			defer rows.Close()
			for rows.Next() {
				var id int64
				var pt, handle, dt string
				if rows.Scan(&id, &pt, &handle, &dt) == nil {
					followers = append(followers, map[string]any{"ID": id, "Podcast": pt, "Handle": handle, "FollowedAt": dt})
				}
			}
		}
		var pendingQueue int
		_ = app.store.db.QueryRow(`SELECT COUNT(*) FROM ap_queue WHERE status = 'pending'`).Scan(&pendingQueue)
		app.renderAdmin(w, "admin_fediverse.html", "fediverse", "Fediverso", user, map[string]any{
			"Followers": followers, "FollowerCount": len(followers), "Podcasts": pods,
			"PendingQueue": pendingQueue, "Host": r.Host,
		})

	case page == "backups":
		bdir := filepath.Join(app.cfg.DataDir, "storage", "backups")
		_ = os.MkdirAll(bdir, 0o755)
		if dl := r.URL.Query().Get("download"); dl != "" {
			clean := filepath.Base(dl)
			fp := filepath.Join(bdir, clean)
			if fi, err := os.Stat(fp); err == nil && !fi.IsDir() {
				w.Header().Set("Content-Disposition", fmt.Sprintf(`attachment; filename="%s"`, clean))
				w.Header().Set("Content-Type", "application/octet-stream")
				http.ServeFile(w, r, fp)
				return
			}
		}
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			if r.FormValue("action") == "delete" {
				clean := filepath.Base(r.FormValue("file"))
				if clean != "" && clean != "." && clean != ".." {
					_ = os.Remove(filepath.Join(bdir, clean))
				}
				http.Redirect(w, r, "/admin/backups?deleted=1", http.StatusSeeOther)
				return
			}
			dst := filepath.Join(bdir, fmt.Sprintf("kutpod_%s.db", time.Now().Format("20060102_150405")))
			_, _ = app.store.db.Exec(`VACUUM INTO ?`, dst)
			http.Redirect(w, r, "/admin/backups?created=1", http.StatusSeeOther)
			return
		}
		entries, _ := os.ReadDir(bdir)
		var files []map[string]any
		var totalBytes int64
		for i := len(entries) - 1; i >= 0; i-- {
			if entries[i].IsDir() {
				continue
			}
			info, err := entries[i].Info()
			if err != nil {
				continue
			}
			totalBytes += info.Size()
			files = append(files, map[string]any{
				"Name":    entries[i].Name(),
				"SizeMB":  fmt.Sprintf("%.2f MB", float64(info.Size())/(1024*1024)),
				"ModTime": info.ModTime().Format("2006-01-02 15:04"),
			})
		}
		app.renderAdmin(w, "admin_backups.html", "backups", "Respaldos", user, map[string]any{
			"Backups": files, "BackupCount": len(files),
			"TotalSize": fmt.Sprintf("%.2f MB", float64(totalBytes)/(1024*1024)),
			"Created":   r.URL.Query().Get("created") == "1",
			"Deleted":   r.URL.Query().Get("deleted") == "1",
		})

	case strings.HasPrefix(page, "edit-podcast"):
		slug := strings.Trim(strings.TrimPrefix(page, "edit-podcast"), "/")
		if slug == "" {
			slug = r.URL.Query().Get("slug")
		}
		pod, err := app.store.GetPodcastBySlugOrID(slug)
		if err != nil {
			http.Redirect(w, r, "/admin/podcasts", http.StatusSeeOther)
			return
		}
		if r.Method == http.MethodPost {
			_ = r.ParseMultipartForm(64 << 20)
			if r.FormValue("action") == "delete" {
				_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM podcasts WHERE id = ?`), pod.ID)
				http.Redirect(w, r, "/admin/podcasts", http.StatusSeeOther)
				return
			}
			slugVal := makeSlug(r.FormValue("slug"))
			if slugVal == "" {
				slugVal = pod.Slug
			}
			coverURL := pod.Cover
			if cf, chdr, cerr := r.FormFile("cover"); cerr == nil {
				defer cf.Close()
				cdir := filepath.Join(app.cfg.DataDir, "media", slugVal)
				_ = os.MkdirAll(cdir, 0o755)
				cname := "cover_" + randomHex(4) + strings.ToLower(filepath.Ext(chdr.Filename))
				if cdst, oerr := os.Create(filepath.Join(cdir, cname)); oerr == nil {
					_, _ = io.Copy(cdst, cf)
					_ = cdst.Close()
					coverURL = "/media/" + slugVal + "/" + cname
				}
			}
			op3 := 0
			if r.FormValue("op3") == "1" {
				op3 = 1
			}
			autoTr := pod.AutoTranscript
			if app.store.GetSettings()["transcript_episodes_enabled"] == "" || app.store.GetSettings()["transcript_episodes_enabled"] == "1" {
				if r.FormValue("auto_transcript") == "1" {
					autoTr = 1
				} else {
					autoTr = 0
				}
			}
			hidden := 0
			if r.FormValue("hidden") == "1" {
				hidden = 1
			}
			complete := 0
			if r.FormValue("complete") == "1" {
				complete = 1
			}
			podType := r.FormValue("type")
			if podType != "serial" {
				podType = "episodic"
			}
			parental := r.FormValue("parental")
			if parental != "explicit" {
				parental = "clean"
			}
			status := r.FormValue("status")
			if status != "draft" {
				status = "published"
			}
			_, _ = app.store.db.Exec(app.store.rebind(`UPDATE podcasts SET slug = ?, title = ?, description = ?, cover = ?, color = ?, author = ?, owner_email = ?, language = ?, category = ?, subcategory = ?, type = ?, parental = ?, status = ?, op3 = ?, auto_transcript = ?, hidden = ?, complete = ?, updated_at = datetime('now') WHERE id = ?`),
				slugVal, r.FormValue("title"), r.FormValue("description"), coverURL, r.FormValue("color"), r.FormValue("author"), r.FormValue("owner_email"), r.FormValue("language"), r.FormValue("category"), r.FormValue("subcategory"), podType, parental, status, op3, autoTr, hidden, complete, pod.ID)
			http.Redirect(w, r, "/admin/podcast/"+slugVal, http.StatusSeeOther)
			return
		}
		epTrEnabled := app.store.GetSettings()["transcript_episodes_enabled"] == "" || app.store.GetSettings()["transcript_episodes_enabled"] == "1"
		app.renderAdmin(w, "admin_edit_podcast.html", "podcasts", "Editar "+pod.Title, user, map[string]any{"Podcast": pod, "TranscriptEpisodesEnabled": epTrEnabled})

	case strings.HasPrefix(page, "edit-episode"):
		epID := strings.Trim(strings.TrimPrefix(page, "edit-episode"), "/")
		if epID == "" {
			epID = r.URL.Query().Get("id")
		}
		var podID int64
		_ = app.store.db.QueryRow(app.store.rebind(`SELECT podcast_id FROM episodes WHERE id = ?`), epID).Scan(&podID)
		ep, err := app.store.GetEpisode(podID, epID)
		if err != nil {
			http.Redirect(w, r, "/admin/podcasts", http.StatusSeeOther)
			return
		}
		if r.Method == http.MethodPost {
			_ = r.ParseMultipartForm(512 << 20)
			if r.FormValue("action") == "delete" {
				_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM episodes WHERE id = ?`), ep.ID)
				http.Redirect(w, r, "/admin/podcast/"+ep.PodcastSlug, http.StatusSeeOther)
				return
			}
			if r.FormValue("delete_video") == "1" {
				_, _ = app.store.db.Exec(app.store.rebind(`DELETE FROM episode_media WHERE episode_id = ?`), ep.ID)
				http.Redirect(w, r, "/admin/edit-episode/"+strconv.FormatInt(ep.ID, 10), http.StatusSeeOther)
				return
			}
			title := strings.TrimSpace(r.FormValue("title"))
			slug := makeSlug(r.FormValue("custom_slug"))
			if slug == "" {
				slug = ep.Slug
			}
			epType := r.FormValue("ep_type")
			if epType != "trailer" && epType != "bonus" {
				epType = "full"
			}
			parental := r.FormValue("parental")
			if parental != "explicit" {
				parental = "clean"
			}
			coverURL := ep.Cover
			if cf, chdr, cerr := r.FormFile("cover"); cerr == nil {
				defer cf.Close()
				cdir := filepath.Join(app.cfg.DataDir, "media", ep.PodcastSlug)
				_ = os.MkdirAll(cdir, 0o755)
				cname := "ep_" + slug + "_" + randomHex(4) + strings.ToLower(filepath.Ext(chdr.Filename))
				if cdst, oerr := os.Create(filepath.Join(cdir, cname)); oerr == nil {
					_, _ = io.Copy(cdst, cf)
					_ = cdst.Close()
					coverURL = "/media/" + ep.PodcastSlug + "/" + cname
				}
			}
			audioURL := ep.AudioURL
			if f, hdr, ferr := r.FormFile("audio"); ferr == nil {
				defer f.Close()
				dir := filepath.Join(app.cfg.DataDir, "media", ep.PodcastSlug)
				_ = os.MkdirAll(dir, 0o755)
				fname := slug + "_" + randomHex(4) + filepath.Ext(hdr.Filename)
				if dst, oerr := os.Create(filepath.Join(dir, fname)); oerr == nil {
					_, _ = io.Copy(dst, f)
					_ = dst.Close()
					audioURL = "/media/" + ep.PodcastSlug + "/" + fname
				}
			} else if rawURL := strings.TrimSpace(r.FormValue("audio_url")); rawURL != "" {
				audioURL = rawURL
			}
			pubAt := ep.PublishedAt
			if rawPub := strings.TrimSpace(r.FormValue("publish_at")); rawPub != "" {
				if t, terr := time.Parse("2006-01-02T15:04", rawPub); terr == nil {
					pubAt = t.UTC().Format("2006-01-02 15:04:05")
				}
			}
			season, _ := strconv.Atoi(r.FormValue("season"))
			number, _ := strconv.Atoi(r.FormValue("number"))
			dur, _ := strconv.Atoi(r.FormValue("duration_secs"))
			_, _ = app.store.db.Exec(app.store.rebind(`UPDATE episodes SET title = ?, slug = ?, season = ?, number = ?, ep_type = ?, parental = ?, status = ?, published_at = ?, cover = ?, audio_url = ?, duration_secs = ?, transcript_url = ?, chapters_url = ?, notes_md = ?, updated_at = datetime('now') WHERE id = ?`),
				title, slug, season, number, epType, parental, r.FormValue("status"), pubAt, coverURL, audioURL, dur, strings.TrimSpace(r.FormValue("transcript_url")), strings.TrimSpace(r.FormValue("chapters_url")), r.FormValue("notes_md"), ep.ID)

			if vf, vhdr, verr := r.FormFile("video"); verr == nil {
				defer vf.Close()
				vext := strings.ToLower(filepath.Ext(vhdr.Filename))
				switch vext {
				case ".mp4", ".mov", ".mkv", ".webm", ".m4v":
					vdir := filepath.Join(app.cfg.DataDir, "storage", "media", "video_uploads")
					_ = os.MkdirAll(vdir, 0o755)
					vdest := filepath.Join(vdir, fmt.Sprintf("ep_%d_%d%s", ep.ID, time.Now().Unix(), vext))
					if vout, oerr := os.Create(vdest); oerr == nil {
						_, _ = io.Copy(vout, vf)
						_ = vout.Close()
						_, _ = app.store.EnqueueVideoJob(ep.ID, vdest)
					}
				}
			}
			incVideoRSS := r.FormValue("include_video_in_rss") == "1"
			if m, _ := app.store.GetEpisodeMedia(ep.ID); m != nil || incVideoRSS {
				if m == nil {
					m = &EpisodeMedia{EpisodeID: ep.ID, Status: "pending"}
				}
				m.IncludeVideoInRSS = incVideoRSS
				_ = app.store.UpsertEpisodeMedia(m)
			}
			http.Redirect(w, r, "/admin/podcast/"+ep.PodcastSlug, http.StatusSeeOther)
			return
		}
		mediaRow, _ := app.store.GetEpisodeMedia(ep.ID)
		pubInput := ""
		if len(ep.PublishedAt) >= 16 {
			pubInput = strings.Replace(ep.PublishedAt[:16], " ", "T", 1)
		}
		app.renderAdmin(w, "admin_edit_episode.html", "podcasts", "Editar episodio", user, map[string]any{
			"Episode": ep, "MediaRow": mediaRow, "PublishAtInput": pubInput,
		})

	case page == "pages":
		if r.Method == http.MethodPost {
			_ = r.ParseForm()
			if r.FormValue("action") == "delete" {
				_, _ = app.store.db.Exec(`DELETE FROM pages WHERE id = ?`, r.FormValue("id"))
			} else {
				slug := makeSlug(r.FormValue("title"))
				if s := strings.TrimSpace(r.FormValue("slug")); s != "" {
					slug = makeSlug(s)
				}
				_, _ = app.store.db.Exec(`INSERT INTO pages (slug, title, blocks_json, published) VALUES (?, ?, ?, 1) ON CONFLICT(slug) DO UPDATE SET title = excluded.title, blocks_json = excluded.blocks_json`,
					slug, r.FormValue("title"), r.FormValue("content"))
			}
			http.Redirect(w, r, "/admin/pages", http.StatusSeeOther)
			return
		}
		var pgs []map[string]any
		if rows, err := app.store.db.Query(`SELECT id, slug, title, published, updated_at FROM pages ORDER BY id DESC`); err == nil {
			defer rows.Close()
			for rows.Next() {
				var id, pub int64
				var sl, ti, upd string
				if rows.Scan(&id, &sl, &ti, &pub, &upd) == nil {
					pgs = append(pgs, map[string]any{"ID": id, "Slug": sl, "Title": ti, "Published": pub, "UpdatedAt": upd})
				}
			}
		}
		app.renderAdmin(w, "admin_pages.html", "pages", "Páginas", user, map[string]any{"Pages": pgs})

	case page == "search":
		q := strings.TrimSpace(r.URL.Query().Get("q"))
		eps, _ := app.store.ListEpisodes(0, false, q, "", 50)
		app.renderAdmin(w, "admin_search.html", "search", "Buscar: "+q, user, map[string]any{"Query": q, "Episodes": eps})

	default:
		http.Redirect(w, r, "/admin/", http.StatusSeeOther)
	}
}
