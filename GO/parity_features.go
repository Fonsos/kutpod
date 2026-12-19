package main

import (
	"bytes"
	"context"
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
	"html"
	"io"
	"math"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"
)

// ── Background Workers (context.Context + Atomic Queue Claim) ─────────────────

var apQueueMu sync.Mutex

func (app *App) startBackgroundWorkers(ctx context.Context) {
	go func() {
		ticker := time.NewTicker(30 * time.Second)
		defer ticker.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-ticker.C:
				app.processAPQueueOnce(ctx)
			}
		}
	}()
}

func (app *App) processAPQueueOnce(ctx context.Context) {
	if !apQueueMu.TryLock() {
		return
	}
	defer apQueueMu.Unlock()

	rows, err := app.store.db.QueryContext(ctx, app.store.rebind(`SELECT id, podcast_id, inbox_uri, payload_json, attempts FROM ap_queue WHERE status = 'pending' AND attempts < 5 ORDER BY id ASC LIMIT 20`))
	if err != nil {
		return
	}
	type job struct {
		id, podID int64
		inbox     string
		payload   string
		attempts  int
	}
	var jobs []job
	for rows.Next() {
		var j job
		if rows.Scan(&j.id, &j.podID, &j.inbox, &j.payload, &j.attempts) == nil {
			jobs = append(jobs, j)
		}
	}
	rows.Close()

	for _, j := range jobs {
		if ctx.Err() != nil {
			return
		}
		res, err := app.store.db.ExecContext(ctx, app.store.rebind(`UPDATE ap_queue SET status = 'processing' WHERE id = ? AND status = 'pending'`), j.id)
		if err != nil {
			continue
		}
		if n, _ := res.RowsAffected(); n == 0 {
			continue
		}
		if err := app.signAndSendAP(ctx, j.podID, j.inbox, []byte(j.payload)); err == nil {
			_, _ = app.store.db.ExecContext(ctx, app.store.rebind(`UPDATE ap_queue SET status = 'sent' WHERE id = ?`), j.id)
		} else {
			status := "pending"
			if j.attempts+1 >= 5 {
				status = "failed"
			}
			_, _ = app.store.db.ExecContext(ctx, app.store.rebind(`UPDATE ap_queue SET attempts = attempts + 1, status = ? WHERE id = ?`), status, j.id)
		}
	}
}

// ── HTTP Range Audio Serving & /p/{slug} Pages ────────────────────────────────

func (app *App) serveMediaWithRange(w http.ResponseWriter, r *http.Request, fp string) {
	ext := strings.ToLower(filepath.Ext(fp))
	switch ext {
	case ".mp3", ".ogg", ".oga", ".opus", ".m4a", ".aac", ".wav", ".flac", ".mp4", ".webm":
		w.Header().Set("Accept-Ranges", "bytes")
	}
	http.ServeFile(w, r, fp)
}

func (app *App) handlePublicPage(w http.ResponseWriter, r *http.Request, slug string) {
	clean := filepath.Base(strings.TrimSpace(slug))
	if clean == "" || clean == "." || clean == ".." {
		http.NotFound(w, r)
		return
	}
	fp := filepath.Join(app.cfg.DataDir, "storage", "pages", clean+".json")
	b, err := os.ReadFile(fp)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	var pg map[string]any
	if json.Unmarshal(b, &pg) != nil {
		http.NotFound(w, r)
		return
	}
	title, _ := pg["title"].(string)
	content, _ := pg["content"].(string)
	if content == "" {
		content, _ = pg["body"].(string)
	}
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	_, _ = fmt.Fprintf(w, "<!doctype html><html lang=\"es\"><head><meta charset=\"utf-8\"><title>%s</title></head><body><main style=\"max-width:780px;margin:2rem auto;padding:0 1rem;font-family:system-ui,sans-serif\"><h1>%s</h1><div>%s</div></main></body></html>",
		html.EscapeString(title), html.EscapeString(title), content)
}

// ── NodeInfo & ActivityPub HTTP Signatures (with PubKey Cache + Date Skew) ────

func (app *App) handleNodeInfoDiscovery(w http.ResponseWriter, r *http.Request) {
	base := strings.TrimRight(app.apBase(r), "/")
	writeAP(w, http.StatusOK, "application/json; charset=utf-8", map[string]any{
		"links": []map[string]string{
			{"rel": "http://nodeinfo.diaspora.software/ns/schema/2.1", "href": base + "/nodeinfo/2.1"},
			{"rel": "http://nodeinfo.diaspora.software/ns/schema/2.0", "href": base + "/nodeinfo/2.0"},
		},
	})
}

func (app *App) handleNodeInfoDoc(w http.ResponseWriter, ver string) {
	var totalPods, totalEps int
	_ = app.store.db.QueryRow(`SELECT COUNT(*) FROM podcasts WHERE status = 'published'`).Scan(&totalPods)
	_ = app.store.db.QueryRow(`SELECT COUNT(*) FROM episodes WHERE status = 'published'`).Scan(&totalEps)
	writeAP(w, http.StatusOK, "application/json; charset=utf-8", map[string]any{
		"version":           ver,
		"software":          map[string]string{"name": "kutpod", "version": "1.0.0"},
		"protocols":         []string{"activitypub"},
		"services":          map[string][]string{"inbound": {}, "outbound": {}},
		"openRegistrations": false,
		"usage": map[string]any{
			"users":      map[string]int{"total": totalPods, "activeHalfyear": totalPods, "activeMonth": totalPods},
			"localPosts": totalEps,
		},
	})
}

type cachedPubKey struct {
	key       *rsa.PublicKey
	expiresAt time.Time
}

var (
	apKeyCacheMu sync.RWMutex
	apKeyCache   = map[string]cachedPubKey{}
)

func fetchCachedRSAPubKey(keyID string) (*rsa.PublicKey, error) {
	apKeyCacheMu.RLock()
	if c, ok := apKeyCache[keyID]; ok && time.Now().Before(c.expiresAt) {
		apKeyCacheMu.RUnlock()
		return c.key, nil
	}
	apKeyCacheMu.RUnlock()

	client := &http.Client{Timeout: 6 * time.Second}
	req, err := http.NewRequest(http.MethodGet, keyID, nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("Accept", "application/activity+json, application/ld+json")
	resp, err := client.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return nil, fmt.Errorf("key fetch HTTP %d", resp.StatusCode)
	}
	var actorDoc map[string]any
	if err := json.NewDecoder(io.LimitReader(resp.Body, 1<<20)).Decode(&actorDoc); err != nil {
		return nil, err
	}
	pk, _ := actorDoc["publicKey"].(map[string]any)
	pubPEM, _ := pk["publicKeyPem"].(string)
	if pubPEM == "" {
		return nil, fmt.Errorf("missing publicKeyPem")
	}
	block, _ := pem.Decode([]byte(pubPEM))
	if block == nil {
		return nil, fmt.Errorf("invalid PEM")
	}
	pubIfc, err := x509.ParsePKIXPublicKey(block.Bytes)
	if err != nil {
		return nil, err
	}
	rsaPub, isRSA := pubIfc.(*rsa.PublicKey)
	if !isRSA {
		return nil, fmt.Errorf("not RSA public key")
	}

	apKeyCacheMu.Lock()
	apKeyCache[keyID] = cachedPubKey{key: rsaPub, expiresAt: time.Now().Add(15 * time.Minute)}
	apKeyCacheMu.Unlock()
	return rsaPub, nil
}

func (app *App) signAndSendAP(ctx context.Context, podcastID int64, inboxURI string, body []byte) error {
	_, privPEM, err := app.store.EnsurePodcastKeypair(podcastID)
	if err != nil {
		return err
	}
	block, _ := pem.Decode([]byte(privPEM))
	if block == nil {
		return fmt.Errorf("invalid private key PEM")
	}
	priv, err := x509.ParsePKCS1PrivateKey(block.Bytes)
	if err != nil {
		k, err2 := x509.ParsePKCS8PrivateKey(block.Bytes)
		if err2 != nil {
			return err
		}
		var ok bool
		if priv, ok = k.(*rsa.PrivateKey); !ok {
			return fmt.Errorf("not RSA key")
		}
	}

	u, err := url.Parse(inboxURI)
	if err != nil {
		return err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, inboxURI, bytes.NewReader(body))
	if err != nil {
		return err
	}
	dateStr := time.Now().UTC().Format(http.TimeFormat)
	sum := sha256.Sum256(body)
	digest := "SHA-256=" + base64.StdEncoding.EncodeToString(sum[:])

	pod, err := app.store.GetPodcastBySlugOrID(fmt.Sprintf("%d", podcastID))
	slug := "podcast"
	if err == nil && pod != nil {
		slug = pod.Slug
	}
	keyID := strings.TrimRight(app.cfg.BaseURL, "/") + "/users/" + slug + "#main-key"
	signingStr := fmt.Sprintf("(request-target): post %s\nhost: %s\ndate: %s\ndigest: %s", u.RequestURI(), u.Host, dateStr, digest)
	h := sha256.Sum256([]byte(signingStr))
	sig, err := rsa.SignPKCS1v15(rand.Reader, priv, crypto.SHA256, h[:])
	if err != nil {
		return err
	}

	req.Header.Set("Content-Type", "application/activity+json")
	req.Header.Set("Date", dateStr)
	req.Header.Set("Digest", digest)
	req.Header.Set("Signature", fmt.Sprintf(`keyId="%s",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="%s"`,
		keyID, base64.StdEncoding.EncodeToString(sig)))

	client := &http.Client{Timeout: 10 * time.Second}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return fmt.Errorf("AP delivery HTTP %d", resp.StatusCode)
	}
	return nil
}

func verifyHTTPSignatureHeader(r *http.Request, body []byte) (keyID string, ok bool) {
	sigHdr := r.Header.Get("Signature")
	if sigHdr == "" {
		return "", false
	}
	if dateHdr := r.Header.Get("Date"); dateHdr != "" {
		t, err := http.ParseTime(dateHdr)
		if err != nil || math.Abs(time.Since(t).Hours()) > 12 {
			return "", false
		}
	}
	parts := map[string]string{}
	for _, seg := range strings.Split(sigHdr, ",") {
		kv := strings.SplitN(strings.TrimSpace(seg), "=", 2)
		if len(kv) == 2 {
			parts[strings.TrimSpace(kv[0])] = strings.Trim(strings.TrimSpace(kv[1]), `"`)
		}
	}
	keyID = parts["keyId"]
	sigB64 := parts["signature"]
	hdrList := strings.Fields(parts["headers"])
	if keyID == "" || sigB64 == "" || len(hdrList) == 0 {
		return "", false
	}
	sigBytes, err := base64.StdEncoding.DecodeString(sigB64)
	if err != nil {
		return "", false
	}

	for _, h := range hdrList {
		if strings.EqualFold(h, "digest") {
			sum := sha256.Sum256(body)
			expected := "SHA-256=" + base64.StdEncoding.EncodeToString(sum[:])
			if r.Header.Get("Digest") != expected {
				return "", false
			}
		}
	}

	rsaPub, err := fetchCachedRSAPubKey(keyID)
	if err != nil {
		return "", false
	}

	var lines []string
	for _, h := range hdrList {
		hl := strings.ToLower(h)
		if hl == "(request-target)" {
			lines = append(lines, "(request-target): "+strings.ToLower(r.Method)+" "+r.URL.RequestURI())
		} else if hl == "host" {
			lines = append(lines, "host: "+r.Host)
		} else {
			lines = append(lines, hl+": "+r.Header.Get(h))
		}
	}
	signedStr := strings.Join(lines, "\n")
	digest := sha256.Sum256([]byte(signedStr))
	return keyID, rsa.VerifyPKCS1v15(rsaPub, crypto.SHA256, digest[:], sigBytes) == nil
}

// ── Stripe & PayPal Webhooks (raw-body HMAC + replay tolerance + PayPal verify)

func verifyStripeSignature(rawBody []byte, sigHeader, secret string) bool {
	if secret == "" || sigHeader == "" {
		return false
	}
	var ts string
	var v1s []string
	for _, part := range strings.Split(sigHeader, ",") {
		kv := strings.SplitN(strings.TrimSpace(part), "=", 2)
		if len(kv) != 2 {
			continue
		}
		if kv[0] == "t" {
			ts = kv[1]
		} else if kv[0] == "v1" {
			v1s = append(v1s, kv[1])
		}
	}
	if ts == "" || len(v1s) == 0 {
		return false
	}
	tsInt, err := strconv.ParseInt(ts, 10, 64)
	if err != nil {
		return false
	}
	if math.Abs(float64(time.Now().Unix()-tsInt)) > 300 {
		return false
	}
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write([]byte(ts))
	mac.Write([]byte("."))
	mac.Write(rawBody)
	expected := hex.EncodeToString(mac.Sum(nil))
	for _, cand := range v1s {
		if hmac.Equal([]byte(expected), []byte(cand)) {
			return true
		}
	}
	return false
}

func verifyPayPalWebhookHeaders(r *http.Request, rawBody []byte, settings map[string]string) bool {
	webhookID := strings.TrimSpace(settings["premium_paypal_webhook_id"])
	clientID := strings.TrimSpace(settings["premium_paypal_client_id"])
	secret := strings.TrimSpace(settings["premium_paypal_secret"])

	transID := r.Header.Get("PAYPAL-TRANSMISSION-ID")
	transTime := r.Header.Get("PAYPAL-TRANSMISSION-TIME")
	transSig := r.Header.Get("PAYPAL-TRANSMISSION-SIG")
	certURL := r.Header.Get("PAYPAL-CERT-URL")
	authAlgo := r.Header.Get("PAYPAL-AUTH-ALGO")

	if transID == "" || transTime == "" || transSig == "" || certURL == "" || authAlgo == "" {
		return false
	}
	if u, err := url.Parse(certURL); err != nil || u.Scheme != "https" || (!strings.HasSuffix(u.Host, ".paypal.com") && u.Host != "api.paypal.com") {
		return false
	}
	if t, err := time.Parse(time.RFC3339, transTime); err != nil || math.Abs(time.Since(t).Minutes()) > 10 {
		return false
	}
	if webhookID == "" || clientID == "" || secret == "" {
		return false
	}

	apiBase := "https://api-m.paypal.com"
	if settings["premium_paypal_sandbox"] == "1" {
		apiBase = "https://api-m.sandbox.paypal.com"
	}
	httpClient := &http.Client{Timeout: 8 * time.Second}

	tokReq, _ := http.NewRequest(http.MethodPost, apiBase+"/v1/oauth2/token", strings.NewReader("grant_type=client_credentials"))
	tokReq.SetBasicAuth(clientID, secret)
	tokReq.Header.Set("Content-Type", "application/x-www-form-urlencoded")
	tokResp, err := httpClient.Do(tokReq)
	if err != nil || tokResp.StatusCode >= 400 {
		return false
	}
	defer tokResp.Body.Close()
	var tokDoc struct {
		AccessToken string `json:"access_token"`
	}
	if json.NewDecoder(io.LimitReader(tokResp.Body, 1<<20)).Decode(&tokDoc) != nil || tokDoc.AccessToken == "" {
		return false
	}

	verifyPayload, _ := json.Marshal(map[string]any{
		"auth_algo":         authAlgo,
		"cert_url":          certURL,
		"transmission_id":   transID,
		"transmission_sig":  transSig,
		"transmission_time": transTime,
		"webhook_id":        webhookID,
		"webhook_event":     json.RawMessage(rawBody),
	})
	vReq, _ := http.NewRequest(http.MethodPost, apiBase+"/v1/notifications/verify-webhook-signature", bytes.NewReader(verifyPayload))
	vReq.Header.Set("Authorization", "Bearer "+tokDoc.AccessToken)
	vReq.Header.Set("Content-Type", "application/json")
	vResp, err := httpClient.Do(vReq)
	if err != nil || vResp.StatusCode >= 400 {
		return false
	}
	defer vResp.Body.Close()
	var vDoc struct {
		VerificationStatus string `json:"verification_status"`
	}
	if json.NewDecoder(io.LimitReader(vResp.Body, 1<<20)).Decode(&vDoc) != nil {
		return false
	}
	return vDoc.VerificationStatus == "SUCCESS"
}

func (app *App) markWebhookProcessed(eventID, provider string) bool {
	if eventID == "" {
		return true
	}
	var exists int
	if app.store.db.QueryRow(app.store.rebind(`SELECT 1 FROM webhook_events WHERE event_id = ? LIMIT 1`), eventID).Scan(&exists) == nil {
		return false
	}
	_, _ = app.store.db.Exec(app.store.rebind(`INSERT INTO webhook_events (event_id, provider, created_at) VALUES (?, ?, ?)`),
		eventID, provider, time.Now().UTC().Format(time.RFC3339))
	return true
}

func (app *App) upsertPremiumSubscriber(podcastID int64, email, provider, status string) {
	if email == "" {
		return
	}
	var existingID int64
	err := app.store.db.QueryRow(app.store.rebind(`SELECT id FROM premium_tokens WHERE podcast_id = ? AND subscriber_email = ? LIMIT 1`), podcastID, email).Scan(&existingID)
	if err == nil {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE premium_tokens SET status = ?, provider = ? WHERE id = ?`), status, provider, existingID)
		return
	}
	var tokBuf [16]byte
	_, _ = rand.Read(tokBuf[:])
	tok := hex.EncodeToString(tokBuf[:])
	_, _ = app.store.db.Exec(app.store.rebind(`INSERT INTO premium_tokens (podcast_id, subscriber_email, token, provider, status, created_at) VALUES (?, ?, ?, ?, ?, ?)`),
		podcastID, email, tok, provider, status, time.Now().UTC().Format(time.RFC3339))
}

func (app *App) handleStripeWebhook(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "Method Not Allowed", http.StatusMethodNotAllowed)
		return
	}
	rawBody, err := io.ReadAll(io.LimitReader(r.Body, 2<<20))
	if err != nil {
		http.Error(w, "Bad Request", http.StatusBadRequest)
		return
	}
	settings := app.store.GetSettings()
	secret := settings["premium_stripe_webhook_secret"]
	if secret != "" && !verifyStripeSignature(rawBody, r.Header.Get("Stripe-Signature"), secret) {
		http.Error(w, "Invalid signature", http.StatusBadRequest)
		return
	}
	var evt struct {
		ID   string `json:"id"`
		Type string `json:"type"`
		Data struct {
			Object map[string]any `json:"object"`
		} `json:"data"`
	}
	if json.Unmarshal(rawBody, &evt) != nil {
		http.Error(w, "Invalid JSON", http.StatusBadRequest)
		return
	}
	if !app.markWebhookProcessed(evt.ID, "stripe") {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"duplicate":true}`))
		return
	}

	obj := evt.Data.Object
	email, _ := obj["customer_email"].(string)
	if email == "" {
		if cd, ok := obj["customer_details"].(map[string]any); ok {
			email, _ = cd["email"].(string)
		}
	}
	var podID int64
	if meta, ok := obj["metadata"].(map[string]any); ok {
		if v, ok := meta["podcast_id"].(string); ok {
			_, _ = fmt.Sscan(v, &podID)
		} else if vf, ok := meta["podcast_id"].(float64); ok {
			podID = int64(vf)
		}
	}

	switch evt.Type {
	case "checkout.session.completed", "invoice.paid", "customer.subscription.resumed":
		app.upsertPremiumSubscriber(podID, email, "stripe", "active")
	case "customer.subscription.deleted":
		if email != "" {
			_, _ = app.store.db.Exec(app.store.rebind(`UPDATE premium_tokens SET status = 'cancelled' WHERE subscriber_email = ? AND provider = 'stripe'`), email)
		}
	case "customer.subscription.paused", "invoice.payment_failed":
		if email != "" {
			_, _ = app.store.db.Exec(app.store.rebind(`UPDATE premium_tokens SET status = 'suspended' WHERE subscriber_email = ? AND provider = 'stripe'`), email)
		}
	}

	w.Header().Set("Content-Type", "application/json")
	_, _ = w.Write([]byte(`{"ok":true}`))
}

func (app *App) handlePayPalWebhook(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "Method Not Allowed", http.StatusMethodNotAllowed)
		return
	}
	rawBody, err := io.ReadAll(io.LimitReader(r.Body, 2<<20))
	if err != nil {
		http.Error(w, "Bad Request", http.StatusBadRequest)
		return
	}
	settings := app.store.GetSettings()
	if !verifyPayPalWebhookHeaders(r, rawBody, settings) {
		http.Error(w, "Invalid PayPal webhook signature", http.StatusBadRequest)
		return
	}
	var evt struct {
		ID        string         `json:"id"`
		EventType string         `json:"event_type"`
		Resource  map[string]any `json:"resource"`
	}
	if json.Unmarshal(rawBody, &evt) != nil {
		http.Error(w, "Invalid JSON", http.StatusBadRequest)
		return
	}
	if !app.markWebhookProcessed(evt.ID, "paypal") {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"ok":true,"duplicate":true}`))
		return
	}
	if sub, ok := evt.Resource["subscriber"].(map[string]any); ok {
		if email, _ := sub["email_address"].(string); email != "" {
			switch evt.EventType {
			case "BILLING.SUBSCRIPTION.ACTIVATED", "PAYMENT.SALE.COMPLETED":
				app.upsertPremiumSubscriber(0, email, "paypal", "active")
			case "BILLING.SUBSCRIPTION.CANCELLED":
				_, _ = app.store.db.Exec(app.store.rebind(`UPDATE premium_tokens SET status = 'cancelled' WHERE subscriber_email = ? AND provider = 'paypal'`), email)
			case "BILLING.SUBSCRIPTION.SUSPENDED":
				_, _ = app.store.db.Exec(app.store.rebind(`UPDATE premium_tokens SET status = 'suspended' WHERE subscriber_email = ? AND provider = 'paypal'`), email)
			}
		}
	}
	w.Header().Set("Content-Type", "application/json")
	_, _ = w.Write([]byte(`{"ok":true}`))
}
