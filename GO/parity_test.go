package main

import (
	"bytes"
	"crypto"
	"crypto/hmac"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"encoding/base64"
	"encoding/hex"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"
)

func TestKutPodParityFeatures(t *testing.T) {
	tmpDir := t.TempDir()
	_ = os.MkdirAll(filepath.Join(tmpDir, "storage", "media"), 0o755)
	_ = os.MkdirAll(filepath.Join(tmpDir, "storage", "pages"), 0o755)
	audioPayload := bytes.Repeat([]byte("A"), 2048)
	_ = os.WriteFile(filepath.Join(tmpDir, "storage", "media", "ep1.mp3"), audioPayload, 0o644)
	_ = os.WriteFile(filepath.Join(tmpDir, "storage", "pages", "aboutme.json"), []byte(`{"title":"Acerca de","content":"<p>Podcast info</p>"}`), 0o644)

	cfg := &Config{
		ListenAddr:    "127.0.0.1:0",
		DataDir:       tmpDir,
		DBDriver:      "sqlite",
		DBPath:        filepath.Join(tmpDir, "kutpod.db"),
		BaseURL:       "https://pod.example.com",
		SiteTitle:     "KutPod Test",
		SessionSecret: "test-secret",
	}
	store, err := OpenStoreWithConfig(cfg)
	if err != nil {
		t.Fatal(err)
	}
	defer store.Close()

	_, _ = store.db.Exec(`INSERT INTO podcasts (slug, title, description, author, owner_email, language, category, subcategory, guid, op3, status) VALUES ('tech', 'Tech Show', 'Desc', 'Elav', 'elav@example.com', 'es', 'Technology', 'Tech News', 'pod-guid-1', 1, 'published')`)
	_, _ = store.db.Exec(`INSERT INTO episodes (podcast_id, guid, slug, title, season, number, ep_type, parental, notes_md, audio_url, audio_bytes, audio_mime, duration_secs, transcript_url, chapters_url, status, published_at) VALUES (1, 'ep-guid-1', 'ep-1', 'Episodio 1', 2, 5, 'full', 'clean', 'Notas del episodio', '/storage/media/ep1.mp3', 2048, 'audio/mpeg', 120, 'https://pod.example.com/t.vtt', 'https://pod.example.com/c.json', 'published', '2026-12-01 10:00:00')`)
	_ = store.SetSetting("premium_stripe_webhook_secret", "whsec_test_123")
	_ = store.SetSetting("premium_paypal_webhook_id", "WH-PP-1")
	_ = store.SetSetting("active_plugins", `["fediverse"]`)

	app := NewApp(cfg, store)

	// 1. HTTP Range bytes=0-1023 -> 206 Partial Content + Content-Length: 1024 + Accept-Ranges: bytes
	req := httptest.NewRequest(http.MethodGet, "/storage/media/ep1.mp3", nil)
	req.Header.Set("Range", "bytes=0-1023")
	rec := httptest.NewRecorder()
	app.ServeHTTP(rec, req)
	if rec.Code != http.StatusPartialContent || rec.Header().Get("Accept-Ranges") != "bytes" || rec.Header().Get("Content-Length") != "1024" || rec.Body.Len() != 1024 {
		t.Fatalf("Range 0-1023 failed: code=%d accept-ranges=%q cl=%q len=%d", rec.Code, rec.Header().Get("Accept-Ranges"), rec.Header().Get("Content-Length"), rec.Body.Len())
	}

	// 2. Path traversal blocked with 403
	recTrav := httptest.NewRecorder()
	app.ServeHTTP(recTrav, httptest.NewRequest(http.MethodGet, "/media/../../etc/passwd", nil))
	if recTrav.Code != http.StatusForbidden {
		t.Fatalf("path traversal expected 403, got %d", recTrav.Code)
	}

	// 3. rebind() preserves ? inside SQL string literals
	pgStore := &Store{driver: "pgsql"}
	rebound := pgStore.rebind(`SELECT * FROM episodes WHERE title = 'what?' AND slug = ?`)
	if rebound != `SELECT * FROM episodes WHERE title = 'what?' AND slug = $1` {
		t.Fatalf("rebind altered string literal: %s", rebound)
	}

	// 4. RSS Golden Test (Podcasting 2.0)
	recFeed := httptest.NewRecorder()
	app.ServeHTTP(recFeed, httptest.NewRequest(http.MethodGet, "/feed/tech.xml", nil))
	feedXML := recFeed.Body.String()
	for _, must := range []string{
		`xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd"`,
		`xmlns:podcast="https://podcastindex.org/namespace/1.0"`,
		`xmlns:atom="http://www.w3.org/2005/Atom"`,
		`xmlns:content="http://purl.org/rss/1.0/modules/content/"`,
		`<podcast:guid>pod-guid-1</podcast:guid>`,
		`<podcast:medium>podcast</podcast:medium>`,
		`<itunes:category text="Tech News"/>`,
		`<guid isPermaLink="false">ep-guid-1</guid>`,
		`<pubDate>Tue, 01 Dec 2026 10:00:00 +0000</pubDate>`,
		`url="https://op3.dev/e/pod.example.com/storage/media/ep1.mp3" length="2048" type="audio/mpeg"`,
		`<itunes:duration>120</itunes:duration>`,
		`<itunes:season>2</itunes:season>`,
		`<podcast:season>2</podcast:season>`,
		`<itunes:episode>5</itunes:episode>`,
		`<podcast:episode>5</podcast:episode>`,
		`<podcast:transcript url="https://pod.example.com/t.vtt"`,
		`<podcast:chapters url="https://pod.example.com/c.json"`,
	} {
		if !strings.Contains(feedXML, must) {
			t.Fatalf("RSS golden check missing %q\nXML:\n%s", must, feedXML)
		}
	}

	// 5. Stripe webhook: valid fresh signature, duplicate idempotency, bad signature, expired timestamp
	raw := []byte(`{"id":"evt_123","type":"checkout.session.completed","data":{"object":{"customer_email":"sub@example.com","metadata":{"podcast_id":"1"}}}}`)
	nowTs := fmt.Sprintf("%d", time.Now().Unix())
	mac := hmac.New(sha256.New, []byte("whsec_test_123"))
	mac.Write([]byte(nowTs + "."))
	mac.Write(raw)
	sig := hex.EncodeToString(mac.Sum(nil))

	reqW := httptest.NewRequest(http.MethodPost, "/premium/webhook/stripe", bytes.NewReader(raw))
	reqW.Header.Set("Stripe-Signature", "t="+nowTs+",v1="+sig)
	recW := httptest.NewRecorder()
	app.ServeHTTP(recW, reqW)
	if recW.Code != 200 {
		t.Fatalf("stripe webhook failed: %d %s", recW.Code, recW.Body.String())
	}

	reqW2 := httptest.NewRequest(http.MethodPost, "/premium/webhook/stripe", bytes.NewReader(raw))
	reqW2.Header.Set("Stripe-Signature", "t="+nowTs+",v1="+sig)
	recW2 := httptest.NewRecorder()
	app.ServeHTTP(recW2, reqW2)
	if recW2.Code != 200 || !strings.Contains(recW2.Body.String(), `"duplicate":true`) {
		t.Fatalf("stripe idempotency failed: %d %s", recW2.Code, recW2.Body.String())
	}

	// Expired timestamp (>5 min)
	oldTs := fmt.Sprintf("%d", time.Now().Add(-10*time.Minute).Unix())
	macOld := hmac.New(sha256.New, []byte("whsec_test_123"))
	macOld.Write([]byte(oldTs + "."))
	macOld.Write(raw)
	reqOld := httptest.NewRequest(http.MethodPost, "/premium/webhook/stripe", bytes.NewReader(raw))
	reqOld.Header.Set("Stripe-Signature", "t="+oldTs+",v1="+hex.EncodeToString(macOld.Sum(nil)))
	recOld := httptest.NewRecorder()
	app.ServeHTTP(recOld, reqOld)
	if recOld.Code != 400 {
		t.Fatalf("expired stripe timestamp expected 400, got %d", recOld.Code)
	}

	// 6. PayPal webhook without signature headers rejected with 400
	reqPP := httptest.NewRequest(http.MethodPost, "/premium/webhook/paypal", bytes.NewReader([]byte(`{"id":"pp_1","event_type":"PAYMENT.SALE.COMPLETED"}`)))
	recPP := httptest.NewRecorder()
	app.ServeHTTP(recPP, reqPP)
	if recPP.Code != 400 {
		t.Fatalf("PayPal webhook missing headers expected 400, got %d", recPP.Code)
	}

	// 7. ActivityPub HTTP Signature: valid vs invalid
	priv, _ := rsa.GenerateKey(rand.Reader, 2048)
	pubDER, _ := x509.MarshalPKIXPublicKey(&priv.PublicKey)
	pubPEM := string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pubDER}))
	actorSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_ = json.NewEncoder(w).Encode(map[string]any{
			"id":        "https://remote.example/users/alice",
			"publicKey": map[string]any{"id": "https://remote.example/users/alice#main-key", "publicKeyPem": pubPEM},
		})
	}))
	defer actorSrv.Close()

	apBody := []byte(`{"type":"Follow","actor":"https://remote.example/users/alice"}`)
	sum := sha256.Sum256(apBody)
	digestHdr := "SHA-256=" + base64.StdEncoding.EncodeToString(sum[:])
	dateHdr := time.Now().UTC().Format(http.TimeFormat)
	signStr := fmt.Sprintf("(request-target): post /users/tech/inbox\nhost: pod.example.com\ndate: %s\ndigest: %s", dateHdr, digestHdr)
	hSign := sha256.Sum256([]byte(signStr))
	apSig, _ := rsa.SignPKCS1v15(rand.Reader, priv, crypto.SHA256, hSign[:])

	reqAP := httptest.NewRequest(http.MethodPost, "/users/tech/inbox", bytes.NewReader(apBody))
	reqAP.Host = "pod.example.com"
	reqAP.Header.Set("Date", dateHdr)
	reqAP.Header.Set("Digest", digestHdr)
	reqAP.Header.Set("Signature", fmt.Sprintf(`keyId="%s",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="%s"`,
		actorSrv.URL, base64.StdEncoding.EncodeToString(apSig)))
	recAP := httptest.NewRecorder()
	app.ServeHTTP(recAP, reqAP)
	if recAP.Code >= 400 {
		t.Fatalf("valid AP HTTP Signature failed: %d %s", recAP.Code, recAP.Body.String())
	}

	reqAPBad := httptest.NewRequest(http.MethodPost, "/users/tech/inbox", bytes.NewReader(apBody))
	reqAPBad.Host = "pod.example.com"
	reqAPBad.Header.Set("Date", dateHdr)
	reqAPBad.Header.Set("Digest", digestHdr)
	reqAPBad.Header.Set("Signature", fmt.Sprintf(`keyId="%s",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="aW52YWxpZA=="`, actorSrv.URL))
	recAPBad := httptest.NewRecorder()
	app.ServeHTTP(recAPBad, reqAPBad)
	if recAPBad.Code != http.StatusUnauthorized {
		t.Fatalf("invalid AP HTTP Signature expected 401, got %d", recAPBad.Code)
	}
}
