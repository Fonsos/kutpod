package main

import (
	"context"
	"fmt"
	"log"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

func (app *App) findWhisperBin() string {
	candidates := []string{
		strings.TrimSpace(os.Getenv("KUTPOD_WHISPER_BIN")),
		"/usr/local/bin/whisper-cli",
		"/opt/whisper.cpp/build/bin/whisper-cli",
		"/usr/bin/whisper-cli",
	}
	for _, c := range candidates {
		if c == "" {
			continue
		}
		if info, err := os.Stat(c); err == nil && !info.IsDir() {
			return c
		}
	}
	if p, err := exec.LookPath("whisper-cli"); err == nil {
		return p
	}
	return ""
}

func (app *App) findWhisperModel() string {
	candidates := []string{
		strings.TrimSpace(os.Getenv("KUTPOD_WHISPER_MODEL")),
		"/opt/whisper.cpp/models/ggml-small.bin",
		"/opt/whisper.cpp/models/ggml-base.bin",
		"/opt/whisper.cpp/models/ggml-medium.bin",
		"/opt/whisper.cpp/models/ggml-tiny.bin",
	}
	for _, c := range candidates {
		if c == "" {
			continue
		}
		if info, err := os.Stat(c); err == nil && !info.IsDir() {
			return c
		}
	}
	return ""
}

func (app *App) shouldTranscribeVoicemail() bool {
	v := strings.TrimSpace(app.store.GetSettings()["transcript_voicemail_enabled"])
	return v == "" || v == "1"
}

func (app *App) shouldTranscribeEpisode(podcastID int64) bool {
	v := strings.TrimSpace(app.store.GetSettings()["transcript_episodes_enabled"])
	if v != "" && v != "1" {
		return false
	}
	if podcastID <= 0 {
		return true
	}
	autoTr := 1
	_ = app.store.db.QueryRow(app.store.rebind(`SELECT COALESCE(auto_transcript, 1) FROM podcasts WHERE id = ? LIMIT 1`), podcastID).Scan(&autoTr)
	return autoTr == 1
}

func (app *App) enqueueTranscriptJob(targetType string, targetID int64, sourcePath, lang string) {
	sourcePath = strings.TrimSpace(sourcePath)
	if targetID <= 0 || sourcePath == "" {
		return
	}
	if lang == "" {
		lang = "auto"
	}
	var existing int64
	_ = app.store.db.QueryRow(app.store.rebind(`SELECT id FROM transcript_jobs WHERE target_type = ? AND target_id = ? AND status IN ('pending','processing') LIMIT 1`), targetType, targetID).Scan(&existing)
	if existing > 0 {
		return
	}
	_, _ = app.store.db.Exec(app.store.rebind(`INSERT INTO transcript_jobs (target_type, target_id, source_path, language, status) VALUES (?, ?, ?, ?, 'pending')`),
		targetType, targetID, sourcePath, lang)
}

func (app *App) resolveTranscriptSource(sourcePath string) string {
	p := strings.TrimSpace(sourcePath)
	if p == "" {
		return ""
	}
	if info, err := os.Stat(p); err == nil && !info.IsDir() {
		return p
	}
	if strings.HasPrefix(p, "/media/") {
		for _, cand := range []string{
			filepath.Join(app.cfg.DataDir, "storage", p),
			filepath.Join(app.cfg.DataDir, p),
		} {
			if info, err := os.Stat(cand); err == nil && !info.IsDir() {
				return cand
			}
		}
	}
	if strings.HasPrefix(p, "/storage/") {
		cand := filepath.Join(app.cfg.DataDir, p)
		if info, err := os.Stat(cand); err == nil && !info.IsDir() {
			return cand
		}
	}
	return ""
}

func (app *App) processNextTranscriptJob() bool {
	var id, targetID int64
	var targetType, sourcePath, lang string
	err := app.store.db.QueryRow(`SELECT id, target_type, target_id, source_path, COALESCE(language,'auto') FROM transcript_jobs WHERE status = 'pending' ORDER BY id ASC LIMIT 1`).
		Scan(&id, &targetType, &targetID, &sourcePath, &lang)
	if err != nil {
		return false
	}

	_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'processing', updated_at = datetime('now') WHERE id = ?`), id)

	whisper := app.findWhisperBin()
	model := app.findWhisperModel()
	if whisper == "" || model == "" {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?`),
			"whisper-cli o modelo ggml no encontrado", id)
		return true
	}

	src := app.resolveTranscriptSource(sourcePath)
	if src == "" {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?`),
			"Archivo fuente no encontrado: "+sourcePath, id)
		return true
	}

	tmpDir, err := os.MkdirTemp("", fmt.Sprintf("kp_tr_%d_*", id))
	if err != nil {
		return true
	}
	defer os.RemoveAll(tmpDir)

	tmpWav := filepath.Join(tmpDir, "audio_16k.wav")
	ffmpegBin, err := findMediaBin("ffmpeg")
	if err != nil {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?`),
			"ffmpeg no encontrado: "+err.Error(), id)
		return true
	}
	if out, err := exec.Command(ffmpegBin, "-y", "-i", src, "-ar", "16000", "-ac", "1", "-c:a", "pcm_s16le", tmpWav).CombinedOutput(); err != nil {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?`),
			"ffmpeg error: "+string(out), id)
		return true
	}

	if lang == "" {
		lang = "auto"
	}
	prefix := filepath.Join(tmpDir, "out")
	if out, err := exec.Command(whisper, "-m", model, "-l", lang, "-f", tmpWav, "-ovtt", "-oj", "-otxt", "-of", prefix).CombinedOutput(); err != nil {
		_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'failed', error_log = ?, updated_at = datetime('now') WHERE id = ?`),
			"whisper error: "+string(out), id)
		return true
	}

	if targetType == "episode" {
		uploadsDir := filepath.Join(app.cfg.DataDir, "media", "uploads")
		_ = os.MkdirAll(uploadsDir, 0o755)
		vttDest := filepath.Join(uploadsDir, fmt.Sprintf("ep_%d_transcript.vtt", targetID))
		jsonDest := filepath.Join(uploadsDir, fmt.Sprintf("ep_%d_transcript.json", targetID))
		if b, err := os.ReadFile(prefix + ".vtt"); err == nil {
			_ = os.WriteFile(vttDest, b, 0o644)
			relURL := fmt.Sprintf("/media/uploads/ep_%d_transcript.vtt", targetID)
			_, _ = app.store.db.Exec(app.store.rebind(`UPDATE episodes SET transcript_url = COALESCE(NULLIF(transcript_url, ''), ?), updated_at = datetime('now') WHERE id = ?`), relURL, targetID)
		}
		if b, err := os.ReadFile(prefix + ".json"); err == nil {
			_ = os.WriteFile(jsonDest, b, 0o644)
		}
	} else if targetType == "voicemail" {
		if b, err := os.ReadFile(prefix + ".txt"); err == nil {
			txt := strings.Join(strings.Fields(string(b)), " ")
			if txt != "" {
				_, _ = app.store.db.Exec(app.store.rebind(`UPDATE voicemail_messages SET transcript_text = ? WHERE id = ?`), txt, targetID)
			}
		}
	}

	_, _ = app.store.db.Exec(app.store.rebind(`UPDATE transcript_jobs SET status = 'ready', error_log = NULL, updated_at = datetime('now') WHERE id = ?`), id)
	return true
}

func (app *App) startTranscriptWorker(ctx context.Context) {
	if app.findWhisperBin() == "" || app.findWhisperModel() == "" {
		return
	}
	log.Printf("[KutPod Transcript Worker] Whisper detectado, iniciando worker en segundo plano")
	ticker := time.NewTicker(5 * time.Second)
	defer ticker.Stop()
	for {
		for app.processNextTranscriptJob() {
			if ctx.Err() != nil {
				return
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}
