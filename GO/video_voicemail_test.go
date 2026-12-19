package main

import (
	"bytes"
	"encoding/json"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
)

func TestVideoPodcastAndVoicemailPlugins(t *testing.T) {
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
		SessionSecret: "test-vm-secret",
	}
	app := NewApp(cfg, store)

	// Create podcast + episode
	_, _ = store.db.Exec(`INSERT INTO podcasts (slug, title, description, author, guid, status) VALUES ('demo', 'Demo Show', 'Desc', 'Host', 'guid-show-1', 'active')`)
	_, _ = store.db.Exec(`INSERT INTO episodes (podcast_id, guid, slug, title, notes_md, audio_url, audio_bytes, audio_mime, duration_secs, status, published_at) VALUES (1, 'guid-ep-1', 'ep-1', 'Episodio 1', 'Notas del ep', '/storage/media/ep1.mp3', 12345, 'audio/mpeg', 60, 'published', '2026-12-19 10:00:00')`)

	// 1. Default RSS stays audio-only (include_video_in_rss = false)
	if err := store.UpsertEpisodeMedia(&EpisodeMedia{
		EpisodeID:         1,
		VideoSourceURL:    "/storage/media/video/ep_1/master.mp4",
		HLSManifestURL:    "/storage/media/video/ep_1/hls/master.m3u8",
		VideoSizeBytes:    999999,
		AudioDuration:     60,
		IncludeVideoInRSS: false,
		Status:            "ready",
	}); err != nil {
		t.Fatalf("UpsertEpisodeMedia: %v", err)
	}

	rec := httptest.NewRecorder()
	app.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/feed/demo", nil))
	if rec.Code != 200 || !strings.Contains(rec.Body.String(), `type="audio/mpeg"`) {
		t.Fatalf("main RSS should keep audio/mpeg by default: %d %s", rec.Code, rec.Body.String())
	}

	// 2. Dedicated /feed/demo/video.xml emits video/mp4 + HLS alternateEnclosure
	rec = httptest.NewRecorder()
	app.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/feed/demo/video.xml", nil))
	if rec.Code != 200 || !strings.Contains(rec.Body.String(), `type="video/mp4"`) || !strings.Contains(rec.Body.String(), `application/x-mpegURL`) {
		t.Fatalf("video RSS unexpected: %d %s", rec.Code, rec.Body.String())
	}

	// 3. When include_video_in_rss = true, main RSS uses video/mp4 + HLS alternateEnclosure
	_ = store.UpsertEpisodeMedia(&EpisodeMedia{
		EpisodeID:         1,
		VideoSourceURL:    "/storage/media/video/ep_1/master.mp4",
		HLSManifestURL:    "/storage/media/video/ep_1/hls/master.m3u8",
		VideoSizeBytes:    999999,
		AudioDuration:     60,
		IncludeVideoInRSS: true,
		Status:            "ready",
	})
	rec = httptest.NewRecorder()
	app.ServeHTTP(rec, httptest.NewRequest(http.MethodGet, "/feed/demo", nil))
	if rec.Code != 200 || !strings.Contains(rec.Body.String(), `type="video/mp4"`) || !strings.Contains(rec.Body.String(), `application/x-mpegURL`) {
		t.Fatalf("main RSS with include_video_in_rss expected video/mp4 + HLS: %s", rec.Body.String())
	}

	// 4. Voicemail submit helper
	submitVM := func(author, parentID, dur string) *httptest.ResponseRecorder {
		var buf bytes.Buffer
		mw := multipart.NewWriter(&buf)
		_ = mw.WriteField("episode_id", "1")
		_ = mw.WriteField("author_name", author)
		_ = mw.WriteField("duration_secs", dur)
		if parentID != "" {
			_ = mw.WriteField("parent_id", parentID)
		}
		fw, _ := mw.CreateFormFile("audio", "msg.webm")
		_, _ = fw.Write([]byte("fake-webm-audio"))
		_ = mw.Close()
		req := httptest.NewRequest(http.MethodPost, "/voicemail/submit", &buf)
		req.Header.Set("Content-Type", mw.FormDataContentType())
		rr := httptest.NewRecorder()
		app.ServeHTTP(rr, req)
		return rr
	}

	// Reject >180s
	if rr := submitVM("Largo", "", "181"); rr.Code != http.StatusBadRequest {
		t.Fatalf("expected 400 for >180s voicemail, got %d", rr.Code)
	}

	// Root message
	rootRec := submitVM("Ana", "", "25")
	if rootRec.Code != http.StatusCreated {
		t.Fatalf("root voicemail expected 201, got %d: %s", rootRec.Code, rootRec.Body.String())
	}
	var rootResp map[string]any
	_ = json.Unmarshal(rootRec.Body.Bytes(), &rootResp)
	rootID := int64(rootResp["id"].(float64))

	// Reply message
	replyRec := submitVM("Luis", strconv.FormatInt(rootID, 10), "15")
	if replyRec.Code != http.StatusCreated {
		t.Fatalf("reply voicemail expected 201, got %d: %s", replyRec.Code, replyRec.Body.String())
	}

	// Tree should have 1 root with 1 reply
	tree, err := store.ListVoicemailTree(1)
	if err != nil || len(tree) != 1 || len(tree[0].Replies) != 1 {
		t.Fatalf("expected 1 root with 1 reply, got err=%v tree=%+v", err, tree)
	}
	rootFile := tree[0].AudioPath
	replyFile := tree[0].Replies[0].AudioPath

	// Cascading delete removes BOTH rows AND both files on disk
	deleted, err := store.DeleteVoicemailThread(rootID)
	if err != nil || deleted != 2 {
		t.Fatalf("expected cascading delete of 2 messages, got deleted=%d err=%v", deleted, err)
	}
	if _, err := os.Stat(rootFile); !os.IsNotExist(err) {
		t.Fatalf("expected root audio file removed: %s", rootFile)
	}
	if _, err := os.Stat(replyFile); !os.IsNotExist(err) {
		t.Fatalf("expected reply audio file removed: %s", replyFile)
	}
}
