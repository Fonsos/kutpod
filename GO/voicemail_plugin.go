package main

import (
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/smtp"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"time"
)

const (
	voicemailMaxDurationSecs = 180
	voicemailMaxBytes        = 15 << 20 // 15 MB
)

type VoicemailMessage struct {
	ID             int64               `json:"id"`
	EpisodeID      int64               `json:"episode_id"`
	ParentID       *int64              `json:"parent_id,omitempty"`
	AuthorName     string              `json:"author_name"`
	AudioURL       string              `json:"audio_url"`
	AudioPath      string              `json:"-"`
	DurationSecs   int                 `json:"duration_secs"`
	MIMEType       string              `json:"mime_type"`
	TranscriptText string              `json:"transcript_text"`
	CreatedAt      string              `json:"created_at"`
	Replies        []*VoicemailMessage `json:"replies"`
}

func (s *Store) ListVoicemailTree(episodeID int64) ([]*VoicemailMessage, error) {
	rows, err := s.db.Query(s.rebind(`
		SELECT id, episode_id, parent_id, author_name, audio_url, audio_path, duration_secs, mime_type, COALESCE(transcript_text,''), created_at
		FROM voicemail_messages
		WHERE episode_id = ?
		ORDER BY id ASC`), episodeID)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	byID := map[int64]*VoicemailMessage{}
	var all []*VoicemailMessage
	for rows.Next() {
		m := &VoicemailMessage{Replies: []*VoicemailMessage{}}
		var pid *int64
		if err := rows.Scan(&m.ID, &m.EpisodeID, &pid, &m.AuthorName, &m.AudioURL, &m.AudioPath, &m.DurationSecs, &m.MIMEType, &m.TranscriptText, &m.CreatedAt); err != nil {
			continue
		}
		m.ParentID = pid
		byID[m.ID] = m
		all = append(all, m)
	}
	var roots []*VoicemailMessage
	for _, m := range all {
		if m.ParentID != nil && *m.ParentID > 0 {
			if parent, ok := byID[*m.ParentID]; ok {
				parent.Replies = append(parent.Replies, m)
				continue
			}
		}
		roots = append(roots, m)
	}
	if roots == nil {
		roots = []*VoicemailMessage{}
	}
	return roots, nil
}

// DeleteVoicemailThread deletes a voicemail message and ALL descendant replies (plus audio files on disk).
func (s *Store) DeleteVoicemailThread(rootID int64) (int, error) {
	rows, err := s.db.Query(`SELECT id, parent_id, audio_path FROM voicemail_messages`)
	if err != nil {
		return 0, err
	}
	children := map[int64][]int64{}
	audioPaths := map[int64]string{}
	exists := false
	for rows.Next() {
		var id int64
		var pid *int64
		var ap string
		if rows.Scan(&id, &pid, &ap) == nil {
			if id == rootID {
				exists = true
			}
			audioPaths[id] = ap
			if pid != nil && *pid > 0 {
				children[*pid] = append(children[*pid], id)
			}
		}
	}
	_ = rows.Close()
	if !exists {
		return 0, nil
	}

	var toDelete []int64
	queue := []int64{rootID}
	for len(queue) > 0 {
		curr := queue[0]
		queue = queue[1:]
		toDelete = append(toDelete, curr)
		queue = append(queue, children[curr]...)
	}

	for _, id := range toDelete {
		if ap := audioPaths[id]; ap != "" {
			_ = os.Remove(ap)
		}
		_, _ = s.db.Exec(s.rebind(`DELETE FROM voicemail_messages WHERE id = ?`), id)
	}
	return len(toDelete), nil
}

func (app *App) handleVoicemailList(w http.ResponseWriter, r *http.Request) {
	epID, err := strconv.ParseInt(r.URL.Query().Get("episode_id"), 10, 64)
	if err != nil || epID <= 0 {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "episode_id inválido"})
		return
	}
	tree, err := app.store.ListVoicemailTree(epID)
	if err != nil {
		writeJSON(w, http.StatusInternalServerError, map[string]string{"error": err.Error()})
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"messages": tree})
}

func (app *App) handleVoicemailSubmit(w http.ResponseWriter, r *http.Request) {
	if r.Method != http.MethodPost {
		http.Error(w, "Method not allowed", http.StatusMethodNotAllowed)
		return
	}
	r.Body = http.MaxBytesReader(w, r.Body, voicemailMaxBytes+(1<<20))
	if err := r.ParseMultipartForm(voicemailMaxBytes); err != nil {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "El archivo de audio supera el límite máximo (15 MB)"})
		return
	}
	epID, err := strconv.ParseInt(strings.TrimSpace(r.FormValue("episode_id")), 10, 64)
	if err != nil || epID <= 0 {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "episode_id requerido"})
		return
	}
	var parentID *int64
	if rawPID := strings.TrimSpace(r.FormValue("parent_id")); rawPID != "" {
		if pid, pErr := strconv.ParseInt(rawPID, 10, 64); pErr == nil && pid > 0 {
			parentID = &pid
		}
	}
	author := strings.TrimSpace(r.FormValue("author_name"))
	if author == "" {
		author = "Oyente"
	}
	if len(author) > 80 {
		author = author[:80]
	}
	durSecs, _ := strconv.Atoi(strings.TrimSpace(r.FormValue("duration_secs")))
	if durSecs > voicemailMaxDurationSecs {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "La duración máxima del mensaje de voz es de 3 minutos (180 segundos)"})
		return
	}
	transcriptText := strings.TrimSpace(r.FormValue("transcript_text"))
	if len(transcriptText) > 2000 {
		transcriptText = transcriptText[:2000]
	}

	var audioURL, dest, mimeType string
	file, hdr, err := r.FormFile("audio")
	hasAudio := err == nil && file != nil
	if !hasAudio && transcriptText == "" {
		writeJSON(w, http.StatusBadRequest, map[string]string{"error": "Adjunta un audio o escribe/dicta un mensaje"})
		return
	}
	if hasAudio {
		defer file.Close()
		ext := strings.ToLower(filepath.Ext(hdr.Filename))
		mimeType = "audio/webm"
		switch ext {
		case ".webm":
			mimeType = "audio/webm"
		case ".ogg", ".opus":
			mimeType = "audio/ogg"
		case ".mp3":
			mimeType = "audio/mpeg"
		case ".m4a", ".mp4":
			mimeType = "audio/mp4"
		case ".wav":
			mimeType = "audio/wav"
		default:
			writeJSON(w, http.StatusBadRequest, map[string]string{"error": "Formato de audio no permitido (usa webm, ogg, mp3, m4a o wav)"})
			return
		}

		vmDir := filepath.Join(app.cfg.DataDir, "storage", "voicemail")
		if err := os.MkdirAll(vmDir, 0o755); err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]string{"error": err.Error()})
			return
		}
		fname := fmt.Sprintf("vm_ep%d_%d%s", epID, time.Now().UnixNano(), ext)
		dest = filepath.Join(vmDir, fname)
		out, err := os.Create(dest)
		if err != nil {
			writeJSON(w, http.StatusInternalServerError, map[string]string{"error": err.Error()})
			return
		}
		n, err := io.Copy(out, io.LimitReader(file, voicemailMaxBytes+1))
		_ = out.Close()
		if err != nil || n > voicemailMaxBytes {
			_ = os.Remove(dest)
			writeJSON(w, http.StatusBadRequest, map[string]string{"error": "Audio demasiado grande (máximo 15 MB)"})
			return
		}

		// Validate real duration with ffprobe if installed
		if pr, pErr := probeMediaFile(dest); pErr == nil && pr.Duration > 0 {
			if pr.Duration > voicemailMaxDurationSecs+2 {
				_ = os.Remove(dest)
				writeJSON(w, http.StatusBadRequest, map[string]string{"error": "El audio supera el límite máximo de 3 minutos (180 segundos)"})
				return
			}
			durSecs = pr.Duration
		}
		audioURL = "/storage/voicemail/" + fname
	} else {
		mimeType = "text/plain"
	}

	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	var id int64
	if app.store.driver == "pgsql" {
		err = app.store.db.QueryRow(app.store.rebind(`
			INSERT INTO voicemail_messages (episode_id, parent_id, author_name, audio_url, audio_path, duration_secs, mime_type, transcript_text, created_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id`),
			epID, parentID, author, audioURL, dest, durSecs, mimeType, transcriptText, now).Scan(&id)
	} else {
		res, iErr := app.store.db.Exec(app.store.rebind(`
			INSERT INTO voicemail_messages (episode_id, parent_id, author_name, audio_url, audio_path, duration_secs, mime_type, transcript_text, created_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)`),
			epID, parentID, author, audioURL, dest, durSecs, mimeType, transcriptText, now)
		err = iErr
		if res != nil {
			id, _ = res.LastInsertId()
		}
	}
	if err != nil {
		if dest != "" {
			_ = os.Remove(dest)
		}
		writeJSON(w, http.StatusInternalServerError, map[string]string{"error": err.Error()})
		return
	}
	if id > 0 && hasAudio && transcriptText == "" && app.shouldTranscribeVoicemail() {
		app.enqueueTranscriptJob("voicemail", id, dest, "auto")
	}
	var epTitle string
	_ = app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(title,'') FROM episodes WHERE id = ? LIMIT 1`), epID).Scan(&epTitle)
	if strings.TrimSpace(epTitle) == "" {
		epTitle = fmt.Sprintf("Episodio #%d", epID)
	}
	aTitle := fmt.Sprintf("Nuevo mensaje de voz de %s", author)
	aBody := fmt.Sprintf("%s dejó una nota de voz en \"%s\" (%ds).", author, epTitle, durSecs)
	if parentID != nil && *parentID > 0 {
		aTitle = fmt.Sprintf("Nueva respuesta de voz de %s", author)
		aBody = fmt.Sprintf("%s respondió al mensaje #%d en \"%s\" (%ds).", author, *parentID, epTitle, durSecs)
	}
	_, _ = app.store.db.Exec(app.store.rebind(`
		INSERT INTO alerts (kind, title, body, link, created_at) VALUES (?, ?, ?, ?, ?)
	`), "voicemail", aTitle, aBody, "/admin/voicemail", now)
	go app.notifyAlertEmail("voicemail", aTitle, aBody, "/admin/voicemail")
	writeJSON(w, http.StatusCreated, map[string]any{
		"ok":            true,
		"id":            id,
		"episode_id":    epID,
		"parent_id":     parentID,
		"author_name":   author,
		"audio_url":     audioURL,
		"duration_secs": durSecs,
		"created_at":    now,
	})
}

func (app *App) handleAdminVoicemail(w http.ResponseWriter, r *http.Request, user *User) {
	if r.Method == http.MethodPost {
		_ = r.ParseForm()
		if id, err := strconv.ParseInt(r.FormValue("id"), 10, 64); err == nil && id > 0 {
			_, _ = app.store.DeleteVoicemailThread(id)
		}
		http.Redirect(w, r, "/admin/voicemail?deleted=1", http.StatusSeeOther)
		return
	}
	rows, _ := app.store.db.Query(`
		SELECT id, episode_id, parent_id, author_name, audio_url, duration_secs, created_at
		FROM voicemail_messages
		ORDER BY episode_id DESC, id ASC`)
	var msgs []map[string]any
	if rows != nil {
		defer rows.Close()
		for rows.Next() {
			var id, epID int64
			var pid *int64
			var author, url, created string
			var dur int
			if rows.Scan(&id, &epID, &pid, &author, &url, &dur, &created) == nil {
				parentStr := ""
				if pid != nil {
					parentStr = strconv.FormatInt(*pid, 10)
				}
				msgs = append(msgs, map[string]any{
					"ID": id, "EpisodeID": epID, "ParentID": parentStr,
					"Author": author, "AudioURL": url, "Duration": dur, "CreatedAt": created,
				})
			}
		}
	}
	w.Header().Set("Content-Type", "text/html; charset=utf-8")
	var b strings.Builder
	b.WriteString(`<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><title>Voicemail — Admin</title><link rel="stylesheet" href="/assets/styles.css"></head><body style="padding:2rem;background:#0b0f19;color:#f1f5f9;font-family:system-ui">`)
	b.WriteString(`<div style="max-width:960px;margin:0 auto"><div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:1.5rem"><h1>Mensajes de Voz (Voicemail)</h1><a href="/admin" style="color:#818cf8">← Volver al panel</a></div>`)
	if r.URL.Query().Get("deleted") == "1" {
		b.WriteString(`<div style="padding:0.75rem 1rem;margin-bottom:1rem;background:#064e3b;border-radius:8px">Hilo eliminado correctamente (incluyendo sus respuestas).</div>`)
	}
	if len(msgs) == 0 {
		b.WriteString(`<p style="color:#94a3b8">No hay mensajes de voz todavía.</p>`)
	} else {
		b.WriteString(`<table style="width:100%;border-collapse:collapse"><thead><tr style="border-bottom:1px solid #1e293b;text-align:left"><th>ID</th><th>Ep</th><th>Hilo</th><th>Autor</th><th>Audio</th><th>Dur</th><th></th></tr></thead><tbody>`)
		for _, m := range msgs {
			hilo := "Raíz"
			if m["ParentID"] != "" {
				hilo = "↳ #" + m["ParentID"].(string)
			}
			b.WriteString(fmt.Sprintf(`<tr style="border-bottom:1px solid #1e293b"><td style="padding:0.6rem">#%v</td><td>Ep %v</td><td>%s</td><td>%s</td><td><audio controls preload="none" src="%s" style="height:32px"></audio></td><td>%vs</td><td><form method="POST" style="margin:0"><input type="hidden" name="id" value="%v"><button type="submit" style="background:#991b1b;color:#fff;border:0;border-radius:6px;padding:6px 10px;cursor:pointer">Eliminar hilo</button></form></td></tr>`,
				m["ID"], m["EpisodeID"], hilo, m["Author"], m["AudioURL"], m["Duration"], m["ID"]))
		}
		b.WriteString(`</tbody></table>`)
	}
	b.WriteString(`</div></body></html>`)
	_, _ = w.Write([]byte(b.String()))
}

func (app *App) notifyAlertEmail(kind, title, body, link string) {
	settings := app.store.GetSettings()
	rawKinds := strings.TrimSpace(settings["alert_email_kinds"])
	if rawKinds == "" {
		return
	}
	var enabled []string
	if json.Unmarshal([]byte(rawKinds), &enabled) != nil || len(enabled) == 0 {
		return
	}
	match := false
	for _, k := range enabled {
		if k == kind {
			match = true
			break
		}
	}
	if !match {
		return
	}
	host := strings.TrimSpace(settings["smtp_host"])
	port := strings.TrimSpace(settings["smtp_port"])
	if port == "" {
		port = "587"
	}
	user := strings.TrimSpace(settings["smtp_user"])
	pass := settings["smtp_pass"]
	from := strings.TrimSpace(settings["from_email"])
	if from == "" {
		from = user
	}
	to := strings.TrimSpace(settings["alert_email_to"])
	if to == "" {
		to = strings.TrimSpace(settings["owner_email"])
	}
	if host == "" || from == "" || to == "" {
		return
	}
	fullBody := title
	if body != "" {
		fullBody += "\n\n" + body
	}
	if link != "" {
		base := strings.TrimRight(app.cfg.BaseURL, "/")
		if base != "" && strings.HasPrefix(link, "/") {
			link = base + link
		}
		fullBody += "\n\nVer en KutPod: " + link
	}
	msg := "From: " + from + "\r\nTo: " + to + "\r\nSubject: [KutPod · " + kind + "] " + title + "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" + fullBody
	var auth smtp.Auth
	if user != "" {
		auth = smtp.PlainAuth("", user, pass, host)
	}
	if err := smtp.SendMail(host+":"+port, auth, from, []string{to}, []byte(msg)); err != nil {
		log.Printf("[KutPod AlertEmail] error enviando alerta (%s) a %s: %v", kind, to, err)
	}
}
