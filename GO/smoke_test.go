package main

import (
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestKutPodAllRoutesAndAdmin(t *testing.T) {
	tmpDir := t.TempDir()
	dbPath := filepath.Join(tmpDir, "kutpod.db")
	store, err := OpenStore(dbPath)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()

	schemaBytes, err := os.ReadFile("../PHP/storage/schema.sql")
	if err != nil {
		t.Fatal(err)
	}
	if _, err := store.db.Exec(string(schemaBytes)); err != nil {
		t.Fatal(err)
	}
	_, _ = store.db.Exec(`CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)`)
	_, _ = store.db.Exec(`CREATE TABLE IF NOT EXISTS editor_api_tokens (token TEXT PRIMARY KEY, user_id INTEGER, client TEXT, created_at INTEGER, last_used INTEGER, expires_at INTEGER)`)
	_, _ = store.db.Exec(`CREATE TABLE IF NOT EXISTS ap_keys (podcast_id INTEGER PRIMARY KEY, public_key TEXT, private_key TEXT, created_at TEXT DEFAULT (datetime('now')))`)
	_, _ = store.db.Exec(`INSERT INTO settings (k, v) VALUES ('active_plugins', '["fediverse","premium","KutBlog"]')`)
	_, _ = store.db.Exec(`INSERT INTO users (email, name, password_hash, role) VALUES ('admin@test.com', 'admin', 'hash', 'owner')`)
	_, _ = store.db.Exec(`INSERT INTO sessions (token, user_id, expires_at) VALUES ('sess123', 1, '2099-01-01 00:00:00')`)
	_, _ = store.db.Exec(`INSERT INTO podcasts (slug, title, description, guid, op3, status) VALUES ('mipod', 'Mi Podcast', 'Desc', 'g1', 1, 'published')`)
	_, _ = store.db.Exec(`INSERT INTO episodes (podcast_id, guid, slug, title, notes_md, audio_url, status) VALUES (1, 'epg1', 'ep-1', 'Episodio 1', '# Hola', '/media/ep1.mp3', 'published')`)

	app := NewApp(&Config{
		ListenAddr: "127.0.0.1:0",
		DataDir:    tmpDir,
		DBPath:     dbPath,
		BaseURL:    "https://www.tupodcast.com",
		SiteTitle:  "TuPodcast",
	}, store)

	routes := []string{
		"/", "/shows", "/episodes", "/@mipod", "/@mipod/ep-1", "/@mipod/feed.xml",
		"/feed/mipod", "/embed/@mipod/ep-1", "/robots.txt", "/sitemap.xml",
		"/.well-known/webfinger?resource=acct:mipod@www.tupodcast.com",
		"/.well-known/host-meta", "/users/mipod", "/users/mipod/outbox", "/users/mipod/followers",
		"/api/health", "/api/podcasts", "/api/episodes",
		"/admin/login", "/admin/", "/admin/podcasts", "/admin/podcast/mipod",
		"/admin/new-podcast", "/admin/edit-podcast/mipod",
		"/admin/new-episode", "/admin/edit-episode/1",
		"/admin/import", "/admin/analytics", "/admin/fediverse",
		"/admin/premium", "/admin/queue", "/admin/backups",
		"/admin/preferences", "/admin/plugins", "/admin/users",
		"/admin/api", "/admin/alerts",
	}

	for _, path := range routes {
		req := httptest.NewRequest(http.MethodGet, path, nil)
		req.AddCookie(&http.Cookie{Name: adminCookieName, Value: "sess123"})
		rec := httptest.NewRecorder()
		app.ServeHTTP(rec, req)
		if rec.Code >= 400 {
			t.Fatalf("GET %s returned %d: %s", path, rec.Code, rec.Body.String())
		}
		if strings.TrimSpace(rec.Body.String()) == "" {
			t.Fatalf("GET %s returned empty body", path)
		}
	}
}
