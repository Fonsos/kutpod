package main

import (
	"bytes"
	"encoding/json"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

type KutPodPlugin struct {
	ID          string `json:"id"`
	Name        string `json:"name"`
	Version     string `json:"version"`
	Description string `json:"description"`
	Author      string `json:"author"`
	Active      bool   `json:"-"`
}

func (app *App) ActivePluginIDs() []string {
	raw := app.store.GetSettings()["active_plugins"]
	var ids []string
	if raw != "" {
		_ = json.Unmarshal([]byte(raw), &ids)
	}
	return ids
}

func (app *App) IsPluginActive(id string) bool {
	for _, x := range app.ActivePluginIDs() {
		if x == id {
			return true
		}
	}
	return false
}

func (app *App) ListPlugins() []KutPodPlugin {
	dir := filepath.Join(app.cfg.DataDir, "plugins")
	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil
	}
	activeSet := map[string]bool{}
	for _, id := range app.ActivePluginIDs() {
		activeSet[id] = true
	}
	var out []KutPodPlugin
	for _, e := range entries {
		if !e.IsDir() {
			continue
		}
		p := KutPodPlugin{ID: e.Name(), Name: e.Name(), Active: activeSet[e.Name()]}
		if b, err := os.ReadFile(filepath.Join(dir, e.Name(), "plugin.json")); err == nil {
			_ = json.Unmarshal(b, &p)
			if p.ID == "" {
				p.ID = e.Name()
			}
			if p.Name == "" {
				p.Name = e.Name()
			}
		}
		p.Active = activeSet[e.Name()] || activeSet[p.ID]
		out = append(out, p)
	}
	return out
}

func (app *App) SaveActivePlugins(ids []string) error {
	if ids == nil {
		ids = []string{}
	}
	b, err := json.Marshal(ids)
	if err != nil {
		return err
	}
	return app.store.SetSetting("active_plugins", string(b))
}

func (app *App) NotifyKutBlogWebhook(pod *Podcast, ep *Episode) {
	if !app.IsPluginActive("KutBlog") && !app.IsPluginActive("kutblog") {
		return
	}
	settings := app.store.GetSettings()
	hookURL := strings.TrimSpace(settings["kutblog_webhook_url"])
	if hookURL == "" {
		return
	}
	payload, _ := json.Marshal(map[string]any{
		"event":        "episode.published",
		"podcast_slug": pod.Slug,
		"podcast":      pod.Title,
		"episode_slug": ep.Slug,
		"title":        ep.Title,
		"audio_url":    ep.AudioURL,
		"notes_md":     ep.NotesMD,
	})
	go func() {
		client := &http.Client{Timeout: 8 * time.Second}
		req, err := http.NewRequest(http.MethodPost, hookURL, bytes.NewReader(payload))
		if err != nil {
			return
		}
		req.Header.Set("Content-Type", "application/json")
		if sec := settings["kutblog_webhook_secret"]; sec != "" {
			req.Header.Set("X-KutPod-Secret", sec)
		}
		resp, err := client.Do(req)
		if err == nil {
			_, _ = io.Copy(io.Discard, resp.Body)
			_ = resp.Body.Close()
		}
	}()
}

func (app *App) handleProtectedMedia(w http.ResponseWriter, r *http.Request) {
	// Allows admin session or valid subscription/premium token (?token=...)
	tok := strings.TrimSpace(r.URL.Query().Get("token"))
	authorized := app.store.CurrentAdminUser(r) != nil
	if !authorized && tok != "" {
		var cnt int
		_ = app.store.db.QueryRow(app.store.rebind(`SELECT COUNT(*) FROM premium_tokens WHERE token = ? AND status = 'active'`), tok).Scan(&cnt)
		if cnt == 0 {
			_ = app.store.db.QueryRow(app.store.rebind(`SELECT COUNT(*) FROM subscriptions WHERE token = ? AND status = 'active'`), tok).Scan(&cnt)
		}
		if cnt > 0 {
			authorized = true
		}
	}
	if !authorized {
		http.Error(w, "Suscripción premium requerida", http.StatusForbidden)
		return
	}
	baseDir := filepath.Clean(filepath.Join(app.cfg.DataDir, "storage", "premium_media"))
	rel := strings.TrimPrefix(r.URL.Path, "/protected_media/")
	cleanRel := filepath.Clean(rel)
	if strings.HasPrefix(cleanRel, "..") || strings.Contains(rel, "\x00") {
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}
	fp := filepath.Join(baseDir, cleanRel)
	if !strings.HasPrefix(fp, baseDir+string(filepath.Separator)) {
		http.Error(w, "Forbidden", http.StatusForbidden)
		return
	}
	app.serveMediaWithRange(w, r, fp)
}
