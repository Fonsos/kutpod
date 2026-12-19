package main

import (
	"net/http"
	"net/http/httptest"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestKutPodAllNinePluginsParity(t *testing.T) {
	dir := t.TempDir()
	dbPath := filepath.Join(dir, "kutpod.db")
	store, err := OpenStore(dbPath)
	if err != nil {
		t.Fatalf("OpenStore: %v", err)
	}
	defer store.Close()

	cfg := &Config{
		ListenAddr:    "127.0.0.1:0",
		BaseURL:       "https://pod.example.com",
		DataDir:       dir,
		DBDriver:      "sqlite",
		DBPath:        dbPath,
		SessionSecret: "test-plugins-secret",
	}
	app := NewApp(cfg, store)

	// 1. Verify all 9 plugins are listed
	plugins := app.ListAllPluginsWithParity()
	if len(plugins) < 9 {
		t.Fatalf("expected at least 9 plugins, got %d", len(plugins))
	}
	expected := map[string]bool{
		"apple_reporter": false, "youtube_stats": false, "flarum": false,
		"external_metrics": false, "episode_sidebar": false, "podcast_details": false,
		"kutblog": false, "fediverse": false, "premium": false,
	}
	for _, p := range plugins {
		if _, ok := expected[strings.ToLower(p.ID)]; ok {
			expected[strings.ToLower(p.ID)] = true
		}
	}
	for k, found := range expected {
		if !found {
			t.Fatalf("missing plugin %q in ListAllPluginsWithParity", k)
		}
	}

	// 2. Save settings for all plugins
	if _, err := app.SavePluginSettings("apple_reporter", url.Values{"apple_reporter_vendor_id": {"V123"}, "apple_reporter_auto_sync": {"1"}}); err != nil {
		t.Fatalf("apple_reporter save: %v", err)
	}
	if _, err := app.SavePluginSettings("youtube_stats", url.Values{"youtube_stats_api_key": {"AIzaTest"}, "youtube_stats_interval_hours": {"12"}}); err != nil {
		t.Fatalf("youtube_stats save: %v", err)
	}
	if _, err := app.SavePluginSettings("episode_sidebar", url.Values{"episode_sidebar_html": {"<p>Side</p>"}, "episode_sidebar_enabled": {"1"}}); err != nil {
		t.Fatalf("episode_sidebar save: %v", err)
	}
	if _, err := app.SavePluginSettings("podcast_details", url.Values{"podcast_details_show_stats": {"1"}}); err != nil {
		t.Fatalf("podcast_details save: %v", err)
	}

	// 3. Flarum discussion publisher uses exact Authorization header
	var gotAuth, gotPath string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotAuth = r.Header.Get("Authorization")
		gotPath = r.URL.Path
		w.WriteHeader(http.StatusCreated)
	}))
	defer srv.Close()
	_ = app.SaveActivePlugins([]string{"flarum"})
	if _, err := app.SavePluginSettings("flarum", url.Values{"flarum_url": {srv.URL}, "flarum_api_key": {"fl_key_123"}, "flarum_user_id": {"7"}}); err != nil {
		t.Fatalf("flarum save: %v", err)
	}
	if err := app.NotifyFlarumEpisode(&Podcast{Slug: "show", Title: "Mi Show"}, &Episode{Slug: "ep1", Title: "Ep 1", NotesMD: "Notas"}); err != nil {
		t.Fatalf("NotifyFlarumEpisode: %v", err)
	}
	if gotPath != "/api/discussions" || gotAuth != "Token fl_key_123; userId=7" {
		t.Fatalf("unexpected Flarum request: path=%q auth=%q", gotPath, gotAuth)
	}

	// 4. Protected media checks premium_tokens, blocks traversal and supports Range
	pmDir := filepath.Join(dir, "storage", "premium_media")
	_ = os.MkdirAll(pmDir, 0o755)
	_ = os.WriteFile(filepath.Join(pmDir, "secret.mp3"), []byte(strings.Repeat("A", 2048)), 0o644)
	_, _ = store.db.Exec(`INSERT INTO premium_tokens (podcast_id, subscriber_email, token, provider, status, created_at) VALUES (1, 'a@b.com', 'tok_ok', 'stripe', 'active', '2026-12-18T00:00:00Z')`)

	// Unauthorized -> 403
	rec := httptest.NewRecorder()
	app.handleProtectedMedia(rec, httptest.NewRequest(http.MethodGet, "/protected_media/secret.mp3", nil))
	if rec.Code != http.StatusForbidden {
		t.Fatalf("expected 403 without token, got %d", rec.Code)
	}

	// Authorized with Range -> 206 + Content-Length: 1024
	req := httptest.NewRequest(http.MethodGet, "/protected_media/secret.mp3?token=tok_ok", nil)
	req.Header.Set("Range", "bytes=0-1023")
	rec = httptest.NewRecorder()
	app.handleProtectedMedia(rec, req)
	if rec.Code != http.StatusPartialContent || rec.Body.Len() != 1024 {
		t.Fatalf("expected 206 with 1024 bytes, got %d len=%d", rec.Code, rec.Body.Len())
	}

	// Traversal -> 403
	rec = httptest.NewRecorder()
	app.handleProtectedMedia(rec, httptest.NewRequest(http.MethodGet, "/protected_media/../../config.json?token=tok_ok", nil))
	if rec.Code != http.StatusForbidden {
		t.Fatalf("expected 403 on traversal, got %d", rec.Code)
	}
}
