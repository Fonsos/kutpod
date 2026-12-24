package main

import (
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestPodcastEpisodesHidesDraftsFromUnauthenticatedCallers(t *testing.T) {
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
	for _, q := range []string{
		`CREATE TABLE IF NOT EXISTS settings (k TEXT PRIMARY KEY, v TEXT)`,
		`CREATE TABLE IF NOT EXISTS editor_api_tokens (token TEXT PRIMARY KEY, user_id INTEGER, client TEXT, created_at INTEGER, last_used INTEGER, expires_at INTEGER)`,
		`INSERT INTO users (email, name, password_hash, role) VALUES ('admin@test.com', 'admin', 'hash', 'owner')`,
		`INSERT INTO sessions (token, user_id, expires_at) VALUES ('sess123', 1, '2099-01-01 00:00:00')`,
		`INSERT INTO podcasts (slug, title, description, guid, op3, status) VALUES ('tech', 'Tech Show', 'Desc', 'pod-guid-1', 1, 'published')`,
		`INSERT INTO episodes (podcast_id, guid, slug, title, notes_md, audio_url, status) VALUES (1, 'ep-pub', 'ep-public', 'Public Episode', 'public notes', '/media/pub.mp3', 'published')`,
		`INSERT INTO episodes (podcast_id, guid, slug, title, notes_md, audio_url, status) VALUES (1, 'ep-draft', 'ep-secret-draft', 'Unreleased Secret Episode', 'SECRET_DRAFT_NOTES_CANARY', '/media/secret_draft.mp3', 'draft')`,
	} {
		if _, err := store.db.Exec(q); err != nil {
			t.Fatalf("exec %q: %v", q, err)
		}
	}
	if err := store.SaveEditorToken("bearer123", 1, "kuteditor"); err != nil {
		t.Fatal(err)
	}

	app := NewApp(&Config{
		ListenAddr:    "127.0.0.1:0",
		DataDir:       tmpDir,
		DBPath:        dbPath,
		BaseURL:       "https://pod.example.com",
		SiteTitle:     "KutPod Test",
		SessionSecret: "test-secret",
	}, store)

	// Unauthenticated request must only return published episodes.
	recAnon := httptest.NewRecorder()
	app.ServeHTTP(recAnon, httptest.NewRequest(http.MethodGet, "/api/podcasts/tech/episodes", nil))
	if recAnon.Code != http.StatusOK {
		t.Fatalf("expected 200, got %d", recAnon.Code)
	}
	if strings.Contains(recAnon.Body.String(), "SECRET_DRAFT_NOTES_CANARY") || strings.Contains(recAnon.Body.String(), "secret_draft.mp3") {
		t.Fatalf("unauthenticated response leaked draft episode: %s", recAnon.Body.String())
	}
	if !strings.Contains(recAnon.Body.String(), "Public Episode") {
		t.Fatalf("unauthenticated response missing published episode: %s", recAnon.Body.String())
	}

	// Authenticated admin session still sees draft episodes.
	reqAuth := httptest.NewRequest(http.MethodGet, "/api/podcasts/tech/episodes", nil)
	reqAuth.AddCookie(&http.Cookie{Name: adminCookieName, Value: "sess123"})
	recAuth := httptest.NewRecorder()
	app.ServeHTTP(recAuth, reqAuth)
	if recAuth.Code != http.StatusOK || !strings.Contains(recAuth.Body.String(), "SECRET_DRAFT_NOTES_CANARY") {
		t.Fatalf("authenticated admin expected draft episode, got %d: %s", recAuth.Code, recAuth.Body.String())
	}

	// Authenticated Bearer token (KutEditor / KutFast) still sees draft episodes.
	reqBearer := httptest.NewRequest(http.MethodGet, "/api/podcasts/tech/episodes", nil)
	reqBearer.Header.Set("Authorization", "Bearer bearer123")
	recBearer := httptest.NewRecorder()
	app.ServeHTTP(recBearer, reqBearer)
	if recBearer.Code != http.StatusOK || !strings.Contains(recBearer.Body.String(), "SECRET_DRAFT_NOTES_CANARY") {
		t.Fatalf("authenticated bearer expected draft episode, got %d: %s", recBearer.Code, recBearer.Body.String())
	}
}
