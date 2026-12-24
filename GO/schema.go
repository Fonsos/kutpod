package main

import (
	"fmt"
	"strings"
)

func (s *Store) EnsureSchema() error {
	stmts := []string{
		`CREATE TABLE IF NOT EXISTS settings (k VARCHAR(191) PRIMARY KEY, v TEXT)`,
		`CREATE TABLE IF NOT EXISTS users (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			email TEXT NOT NULL UNIQUE,
			name TEXT NOT NULL,
			password_hash TEXT NOT NULL DEFAULT '',
			totp_secret TEXT,
			role TEXT NOT NULL DEFAULT 'admin',
			avatar TEXT,
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS podcasts (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			slug TEXT NOT NULL UNIQUE,
			title TEXT NOT NULL,
			description TEXT,
			cover TEXT,
			color TEXT,
			language TEXT NOT NULL DEFAULT 'es',
			category TEXT,
			subcategory TEXT,
			type TEXT NOT NULL DEFAULT 'episodic',
			parental TEXT NOT NULL DEFAULT 'clean',
			author TEXT,
			owner_email TEXT,
			guid TEXT,
			op3 INTEGER NOT NULL DEFAULT 1,
			auto_transcript INTEGER NOT NULL DEFAULT 1,
			hidden INTEGER NOT NULL DEFAULT 0,
			complete INTEGER NOT NULL DEFAULT 0,
			status TEXT NOT NULL DEFAULT 'published',
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS episodes (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			podcast_id INTEGER NOT NULL,
			guid TEXT NOT NULL UNIQUE,
			slug TEXT NOT NULL,
			title TEXT NOT NULL,
			season INTEGER DEFAULT 0,
			number INTEGER DEFAULT 0,
			ep_type TEXT NOT NULL DEFAULT 'full',
			parental TEXT NOT NULL DEFAULT 'clean',
			notes_md TEXT,
			audio_url TEXT,
			audio_bytes INTEGER DEFAULT 0,
			audio_mime TEXT,
			duration_secs INTEGER DEFAULT 0,
			cover TEXT,
			transcript_url TEXT,
			chapters_url TEXT,
			custom_tags TEXT,
			status TEXT NOT NULL DEFAULT 'draft',
			published_at TEXT,
			downloads INTEGER NOT NULL DEFAULT 0,
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS alerts (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			kind TEXT,
			title TEXT,
			body TEXT,
			created_at TEXT NOT NULL DEFAULT '',
			read_at TEXT
		)`,
		`CREATE TABLE IF NOT EXISTS api_tokens (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			label TEXT,
			prefix TEXT,
			token_hash TEXT,
			created_at INTEGER DEFAULT 0
		)`,
		`CREATE TABLE IF NOT EXISTS podcast_keypairs (
			podcast_id INTEGER PRIMARY KEY,
			public_pem TEXT NOT NULL,
			private_pem TEXT NOT NULL,
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS ap_followers (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			podcast_id INTEGER NOT NULL,
			actor_uri TEXT NOT NULL,
			inbox_uri TEXT NOT NULL,
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS ap_queue (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			podcast_id INTEGER NOT NULL DEFAULT 0,
			inbox_uri TEXT NOT NULL,
			payload_json TEXT NOT NULL,
			attempts INTEGER NOT NULL DEFAULT 0,
			status TEXT NOT NULL DEFAULT 'pending',
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS premium_tokens (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			podcast_id INTEGER NOT NULL DEFAULT 0,
			subscriber_email TEXT NOT NULL,
			token TEXT NOT NULL UNIQUE,
			provider TEXT NOT NULL DEFAULT 'stripe',
			status TEXT NOT NULL DEFAULT 'active',
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS webhook_events (
			event_id VARCHAR(191) PRIMARY KEY,
			provider TEXT NOT NULL,
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS episode_media (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			episode_id INTEGER NOT NULL UNIQUE,
			audio_url TEXT DEFAULT '',
			audio_size_bytes INTEGER DEFAULT 0,
			audio_duration INTEGER DEFAULT 0,
			video_source_url TEXT DEFAULT '',
			hls_manifest_url TEXT DEFAULT '',
			width INTEGER DEFAULT 0,
			height INTEGER DEFAULT 0,
			fps REAL DEFAULT 0,
			vcodec TEXT DEFAULT '',
			acodec TEXT DEFAULT '',
			video_size_bytes INTEGER DEFAULT 0,
			has_vfr INTEGER DEFAULT 0,
			include_video_in_rss INTEGER DEFAULT 0,
			status TEXT NOT NULL DEFAULT 'pending',
			error_log TEXT DEFAULT '',
			updated_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS video_jobs (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			episode_id INTEGER NOT NULL,
			input_path TEXT NOT NULL,
			status TEXT NOT NULL DEFAULT 'pending',
			attempts INTEGER NOT NULL DEFAULT 0,
			error_log TEXT DEFAULT '',
			created_at TEXT NOT NULL DEFAULT '',
			updated_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS episode_clips (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			episode_id INTEGER NOT NULL,
			title TEXT NOT NULL DEFAULT '',
			start_sec INTEGER NOT NULL DEFAULT 0,
			end_sec INTEGER NOT NULL DEFAULT 30,
			duration_secs INTEGER NOT NULL DEFAULT 0,
			audio_url TEXT NOT NULL DEFAULT '',
			audio_path TEXT NOT NULL DEFAULT '',
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS voicemail_messages (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			episode_id INTEGER NOT NULL,
			parent_id INTEGER DEFAULT NULL,
			author_name TEXT NOT NULL,
			audio_url TEXT NOT NULL,
			audio_path TEXT NOT NULL,
			duration_secs INTEGER NOT NULL DEFAULT 0,
			mime_type TEXT NOT NULL DEFAULT 'audio/webm',
			transcript_text TEXT DEFAULT '',
			created_at TEXT NOT NULL DEFAULT ''
		)`,
		`CREATE TABLE IF NOT EXISTS transcript_jobs (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			target_type TEXT NOT NULL,
			target_id INTEGER NOT NULL,
			source_path TEXT NOT NULL,
			language TEXT NOT NULL DEFAULT 'auto',
			status TEXT NOT NULL DEFAULT 'pending',
			error_log TEXT,
			created_at TEXT NOT NULL DEFAULT (datetime('now')),
			updated_at TEXT NOT NULL DEFAULT (datetime('now'))
		)`,
	}

	for _, raw := range stmts {
		q := raw
		switch s.driver {
		case "pgsql":
			q = strings.ReplaceAll(q, "INTEGER PRIMARY KEY AUTOINCREMENT", "BIGSERIAL PRIMARY KEY")
			q = strings.ReplaceAll(q, "AUTOINCREMENT", "")
		case "mysql":
			q = strings.ReplaceAll(q, "INTEGER PRIMARY KEY AUTOINCREMENT", "BIGINT AUTO_INCREMENT PRIMARY KEY")
			q = strings.ReplaceAll(q, "email TEXT NOT NULL UNIQUE", "email VARCHAR(191) NOT NULL UNIQUE")
			q = strings.ReplaceAll(q, "slug TEXT NOT NULL UNIQUE", "slug VARCHAR(191) NOT NULL UNIQUE")
			q = strings.ReplaceAll(q, "guid TEXT NOT NULL UNIQUE", "guid VARCHAR(191) NOT NULL UNIQUE")
			q = strings.ReplaceAll(q, "token TEXT NOT NULL UNIQUE", "token VARCHAR(191) NOT NULL UNIQUE")
		}
		if _, err := s.db.Exec(q); err != nil {
			return fmt.Errorf("schema (%s): %w", s.driver, err)
		}
	}
	if s.driver == "sqlite" {
		_, _ = s.db.Exec(`ALTER TABLE voicemail_messages ADD COLUMN transcript_text TEXT DEFAULT ''`)
		_, _ = s.db.Exec(`ALTER TABLE podcasts ADD COLUMN auto_transcript INTEGER NOT NULL DEFAULT 1`)
		_, _ = s.db.Exec(`ALTER TABLE podcasts ADD COLUMN complete INTEGER NOT NULL DEFAULT 0`)
	}
	return nil
}
