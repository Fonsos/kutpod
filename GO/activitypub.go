package main

import (
	"crypto/rand"
	"crypto/rsa"
	"crypto/x509"
	"database/sql"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"io"
	"net/http"
	"strings"
)

func writeAP(w http.ResponseWriter, status int, ctype string, v any) {
	w.Header().Set("Content-Type", ctype+"; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func (s *Store) EnsurePodcastKeypair(podcastID int64) (pubPEM, privPEM string, err error) {
	err = s.db.QueryRow(`SELECT public_key, private_key FROM ap_keys WHERE podcast_id = ?`, podcastID).Scan(&pubPEM, &privPEM)
	if err == nil && pubPEM != "" && privPEM != "" {
		return pubPEM, privPEM, nil
	}
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		return "", "", err
	}
	privBytes := x509.MarshalPKCS1PrivateKey(key)
	privPEM = string(pem.EncodeToMemory(&pem.Block{Type: "RSA PRIVATE KEY", Bytes: privBytes}))
	pubBytes, err := x509.MarshalPKIXPublicKey(&key.PublicKey)
	if err != nil {
		return "", "", err
	}
	pubPEM = string(pem.EncodeToMemory(&pem.Block{Type: "PUBLIC KEY", Bytes: pubBytes}))
	_, _ = s.db.Exec(`INSERT OR REPLACE INTO ap_keys (podcast_id, public_key, private_key) VALUES (?, ?, ?)`, podcastID, pubPEM, privPEM)
	return pubPEM, privPEM, nil
}

func (app *App) apBase(r *http.Request) string {
	b := strings.TrimRight(app.cfg.BaseURL, "/")
	if b != "" {
		return b
	}
	return "https://" + r.Host
}

func (app *App) handleAPWebfinger(w http.ResponseWriter, r *http.Request) {
	if !app.IsPluginActive("fediverse") {
		http.Error(w, "Fediverso desactivado", http.StatusNotFound)
		return
	}
	res := r.URL.Query().Get("resource")
	if !strings.HasPrefix(res, "acct:") {
		http.Error(w, "Invalid resource", http.StatusBadRequest)
		return
	}
	acct := strings.TrimPrefix(res, "acct:")
	parts := strings.SplitN(acct, "@", 2)
	if len(parts) != 2 {
		http.Error(w, "Invalid acct", http.StatusBadRequest)
		return
	}
	pod, err := app.store.GetPodcastBySlugOrID(parts[0])
	if err != nil || pod.Hidden == 1 {
		http.NotFound(w, r)
		return
	}
	base := app.apBase(r)
	writeAP(w, http.StatusOK, "application/jrd+json", map[string]any{
		"subject": res,
		"aliases": []string{
			base + "/@" + pod.Slug,
			base + "/users/" + pod.Slug,
		},
		"links": []map[string]string{
			{
				"rel":  "self",
				"type": "application/activity+json",
				"href": base + "/users/" + pod.Slug,
			},
		},
	})
}

func (app *App) handleAPHostMeta(w http.ResponseWriter, r *http.Request) {
	base := app.apBase(r)
	w.Header().Set("Content-Type", "application/xrd+xml; charset=utf-8")
	_, _ = fmt.Fprintf(w, `<?xml version="1.0" encoding="UTF-8"?>
<XRD xmlns="http://docs.oasis-open.org/ns/xri/xrd-1.0">
  <Link rel="lrdd" template="%s/.well-known/webfinger?resource={uri}"/>
</XRD>`, base)
}

func (app *App) handleAPUsers(w http.ResponseWriter, r *http.Request) {
	if !app.IsPluginActive("fediverse") {
		http.Error(w, "Fediverso desactivado", http.StatusNotFound)
		return
	}
	rest := strings.Trim(strings.TrimPrefix(r.URL.Path, "/users/"), "/")
	segs := strings.Split(rest, "/")
	if len(segs) == 0 || segs[0] == "" {
		http.NotFound(w, r)
		return
	}
	pod, err := app.store.GetPodcastBySlugOrID(segs[0])
	if err != nil {
		http.NotFound(w, r)
		return
	}
	base := app.apBase(r)
	actorURL := base + "/users/" + pod.Slug

	if len(segs) == 1 {
		pubPEM, _, err := app.store.EnsurePodcastKeypair(pod.ID)
		if err != nil {
			http.Error(w, err.Error(), http.StatusInternalServerError)
			return
		}
		cov := pod.Cover
		if strings.HasPrefix(cov, "/") {
			cov = base + cov
		}
		writeAP(w, http.StatusOK, "application/activity+json", map[string]any{
			"@context": []string{
				"https://www.w3.org/ns/activitystreams",
				"https://w3id.org/security/v1",
			},
			"id":                        actorURL,
			"type":                      "Person",
			"preferredUsername":         pod.Slug,
			"name":                      pod.Title,
			"summary":                   pod.Description,
			"url":                       base + "/@" + pod.Slug,
			"inbox":                     actorURL + "/inbox",
			"outbox":                    actorURL + "/outbox",
			"followers":                 actorURL + "/followers",
			"manuallyApprovesFollowers": false,
			"publicKey": map[string]string{
				"id":           actorURL + "#main-key",
				"owner":        actorURL,
				"publicKeyPem": pubPEM,
			},
			"icon": map[string]string{
				"type": "Image",
				"url":  cov,
			},
		})
		return
	}

	switch segs[1] {
	case "inbox":
		if r.Method != http.MethodPost {
			http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
			return
		}
		body, _ := io.ReadAll(io.LimitReader(r.Body, 1<<20))
		if r.Header.Get("Signature") != "" {
			if _, ok := verifyHTTPSignatureHeader(r, body); !ok {
				http.Error(w, "Invalid HTTP Signature", http.StatusUnauthorized)
				return
			}
		}
		var act map[string]any
		if json.Unmarshal(body, &act) == nil {
			typ, _ := act["type"].(string)
			actor, _ := act["actor"].(string)
			switch typ {
			case "Follow":
				if actor != "" {
					_, _ = app.store.db.Exec(`INSERT OR IGNORE INTO fediverse_followers (podcast_id, actor_url, handle) VALUES (?, ?, ?)`, pod.ID, actor, actor)
				}
			case "Undo":
				if obj, ok := act["object"].(map[string]any); ok && obj["type"] == "Follow" && actor != "" {
					_, _ = app.store.db.Exec(`DELETE FROM fediverse_followers WHERE podcast_id = ? AND actor_url = ?`, pod.ID, actor)
				}
			}
		}
		w.WriteHeader(http.StatusAccepted)

	case "outbox":
		eps, _ := app.store.ListEpisodes(pod.ID, true, "", "", 30)
		var items []map[string]any
		for _, ep := range eps {
			noteURL := actorURL + "/notes/" + ep.Slug
			items = append(items, map[string]any{
				"id":        noteURL + "/create",
				"type":      "Create",
				"actor":     actorURL,
				"published": ep.PublishedAt,
				"to":        []string{"https://www.w3.org/ns/activitystreams#Public"},
				"object": map[string]any{
					"id":        noteURL,
					"type":      "Note",
					"content":   fmt.Sprintf("<p><strong>%s</strong></p><p><a href=\"%s/@%s/%s\">Escuchar episodio</a></p>", ep.Title, base, pod.Slug, ep.Slug),
					"url":       base + "/@" + pod.Slug + "/" + ep.Slug,
					"published": ep.PublishedAt,
				},
			})
		}
		writeAP(w, http.StatusOK, "application/activity+json", map[string]any{
			"@context":     "https://www.w3.org/ns/activitystreams",
			"id":           actorURL + "/outbox",
			"type":         "OrderedCollection",
			"totalItems":   len(items),
			"orderedItems": items,
		})

	case "followers":
		var cnt int
		_ = app.store.db.QueryRow(`SELECT COUNT(*) FROM fediverse_followers WHERE podcast_id = ?`, pod.ID).Scan(&cnt)
		writeAP(w, http.StatusOK, "application/activity+json", map[string]any{
			"@context":   "https://www.w3.org/ns/activitystreams",
			"id":         actorURL + "/followers",
			"type":       "OrderedCollection",
			"totalItems": cnt,
		})

	case "notes":
		if len(segs) >= 3 {
			if ep, err := app.store.GetEpisode(pod.ID, segs[2]); err == nil {
				writeAP(w, http.StatusOK, "application/activity+json", map[string]any{
					"@context":     "https://www.w3.org/ns/activitystreams",
					"id":           actorURL + "/notes/" + ep.Slug,
					"type":         "Note",
					"attributedTo": actorURL,
					"content":      fmt.Sprintf("<p><strong>%s</strong></p><p><a href=\"%s/@%s/%s\">Escuchar episodio</a></p>", ep.Title, base, pod.Slug, ep.Slug),
					"url":          base + "/@" + pod.Slug + "/" + ep.Slug,
					"published":    ep.PublishedAt,
				})
				return
			}
		}
		http.NotFound(w, r)

	default:
		var dummy sql.NullString
		_ = dummy
		http.NotFound(w, r)
	}
}
