package main

import (
	"database/sql"
	"fmt"
	"strings"
	"time"

	_ "github.com/go-sql-driver/mysql"
	_ "github.com/jackc/pgx/v5/stdlib"
	_ "modernc.org/sqlite"
)

type User struct {
	ID           int64  `json:"id"`
	Email        string `json:"email"`
	Name         string `json:"name"`
	PasswordHash string `json:"-"`
	TOTPSecret   string `json:"-"`
	Role         string `json:"role"`
	Avatar       string `json:"avatar"`
	CreatedAt    string `json:"created_at"`
}

type Podcast struct {
	ID           int64  `json:"id"`
	Slug         string `json:"slug"`
	Title        string `json:"title"`
	Description  string `json:"description"`
	Cover        string `json:"cover"`
	Color        string `json:"color"`
	Language     string `json:"language"`
	Category     string `json:"category"`
	Subcategory  string `json:"subcategory"`
	Type         string `json:"type"`
	Parental     string `json:"parental"`
	Author       string `json:"author"`
	OwnerEmail   string `json:"owner_email"`
	GUID         string `json:"guid"`
	OP3            int    `json:"op3"`
	AutoTranscript int    `json:"auto_transcript"`
	Hidden         int    `json:"hidden"`
	Complete       int    `json:"complete"`
	Status       string `json:"status"`
	EpisodeCount int    `json:"episode_count"`
	Downloads    int64  `json:"downloads"`
}

type Episode struct {
	ID            int64  `json:"id"`
	PodcastID     int64  `json:"podcast_id"`
	PodcastSlug   string `json:"podcast_slug"`
	PodcastTitle  string `json:"podcast_title"`
	PodcastColor  string `json:"podcast_color"`
	GUID          string `json:"guid"`
	Slug          string `json:"slug"`
	Title         string `json:"title"`
	Season        int    `json:"season,omitempty"`
	Number        int    `json:"number,omitempty"`
	EpType        string `json:"ep_type"`
	Parental      string `json:"parental"`
	NotesMD       string `json:"notes_md"`
	AudioURL      string `json:"audio_url"`
	AudioBytes    int64  `json:"audio_bytes"`
	AudioMIME     string `json:"audio_mime"`
	DurationSecs  int    `json:"duration_secs"`
	Cover         string `json:"cover"`
	TranscriptURL string `json:"transcript_url"`
	ChaptersURL   string `json:"chapters_url"`
	CustomTags    string `json:"custom_tags"`
	Status        string `json:"status"`
	PublishedAt   string `json:"published_at"`
	Downloads     int64  `json:"downloads"`
}

type Alert struct {
	ID        int64
	Kind      string
	Title     string
	Body      string
	CreatedAt string
	ReadAt    string
}

type APIToken struct {
	ID        int64
	Label     string
	Prefix    string
	CreatedAt int64
}

type Store struct {
	db     *sql.DB
	driver string
}

func OpenStore(dbPath string) (*Store, error) {
	return OpenStoreWithConfig(&Config{DBDriver: "sqlite", DBPath: dbPath})
}

func OpenStoreWithConfig(cfg *Config) (*Store, error) {
	drv := strings.ToLower(strings.TrimSpace(cfg.DBDriver))
	if drv == "" || drv == "sqlite3" {
		drv = "sqlite"
	}
	var db *sql.DB
	var err error
	switch drv {
	case "pgsql", "postgres", "postgresql":
		drv = "pgsql"
		port := cfg.DBPort
		if port == "" {
			port = "5432"
		}
		host := cfg.DBHost
		if host == "" {
			host = "127.0.0.1"
		}
		dsn := fmt.Sprintf("postgres://%s:%s@%s:%s/%s?sslmode=disable", cfg.DBUser, cfg.DBPass, host, port, cfg.DBName)
		db, err = sql.Open("pgx", dsn)
	case "mysql", "mariadb":
		drv = "mysql"
		port := cfg.DBPort
		if port == "" {
			port = "3306"
		}
		host := cfg.DBHost
		if host == "" {
			host = "127.0.0.1"
		}
		dsn := fmt.Sprintf("%s:%s@tcp(%s:%s)/%s?parseTime=true&charset=utf8mb4", cfg.DBUser, cfg.DBPass, host, port, cfg.DBName)
		db, err = sql.Open("mysql", dsn)
	default:
		drv = "sqlite"
		dsn := fmt.Sprintf("file:%s?_pragma=journal_mode(WAL)&_pragma=busy_timeout(5000)&_pragma=foreign_keys(ON)", cfg.DBPath)
		db, err = sql.Open("sqlite", dsn)
	}
	if err != nil {
		return nil, err
	}
	if err := db.Ping(); err != nil {
		return nil, err
	}
	s := &Store{db: db, driver: drv}
	_ = s.EnsureSchema()
	return s, nil
}

func (s *Store) rebind(q string) string {
	if s.driver != "pgsql" {
		return q
	}
	var b strings.Builder
	b.Grow(len(q) + 8)
	n := 1
	inSingle := false
	for i := 0; i < len(q); i++ {
		c := q[i]
		if c == '\'' {
			b.WriteByte(c)
			if inSingle && i+1 < len(q) && q[i+1] == '\'' {
				b.WriteByte(q[i+1])
				i++
			} else {
				inSingle = !inSingle
			}
			continue
		}
		if c == '?' && !inSingle {
			fmt.Fprintf(&b, "$%d", n)
			n++
		} else {
			b.WriteByte(c)
		}
	}
	return b.String()
}

func (s *Store) Close() error {
	return s.db.Close()
}

func (s *Store) GetSettings() map[string]string {
	out := map[string]string{}
	rows, err := s.db.Query(`SELECT k, COALESCE(v,'') FROM settings`)
	if err != nil {
		return out
	}
	defer rows.Close()
	for rows.Next() {
		var k, v string
		if rows.Scan(&k, &v) == nil {
			out[k] = v
		}
	}
	return out
}

func (s *Store) SetSetting(k, v string) error {
	if s.driver == "mysql" {
		_, err := s.db.Exec(`INSERT INTO settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)`, k, v)
		return err
	}
	_, err := s.db.Exec(s.rebind(`INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v`), k, v)
	return err
}

func (s *Store) FindUserByLogin(login string) (*User, error) {
	row := s.db.QueryRow(s.rebind(`SELECT id, email, name, COALESCE(password_hash,''), COALESCE(totp_secret,''), role, COALESCE(avatar,''), created_at FROM users WHERE email = ? OR name = ? LIMIT 1`), login, login)
	var u User
	if err := row.Scan(&u.ID, &u.Email, &u.Name, &u.PasswordHash, &u.TOTPSecret, &u.Role, &u.Avatar, &u.CreatedAt); err != nil {
		return nil, err
	}
	return &u, nil
}

func (s *Store) GetUserByID(id int64) (*User, error) {
	row := s.db.QueryRow(`SELECT id, email, name, COALESCE(password_hash,''), COALESCE(totp_secret,''), role, COALESCE(avatar,''), created_at FROM users WHERE id = ? LIMIT 1`, id)
	var u User
	if err := row.Scan(&u.ID, &u.Email, &u.Name, &u.PasswordHash, &u.TOTPSecret, &u.Role, &u.Avatar, &u.CreatedAt); err != nil {
		return nil, err
	}
	return &u, nil
}

func (s *Store) ListUsers() []User {
	rows, err := s.db.Query(`SELECT id, email, name, role, COALESCE(avatar,''), created_at FROM users ORDER BY id ASC`)
	if err != nil {
		return nil
	}
	defer rows.Close()
	var out []User
	for rows.Next() {
		var u User
		if rows.Scan(&u.ID, &u.Email, &u.Name, &u.Role, &u.Avatar, &u.CreatedAt) == nil {
			out = append(out, u)
		}
	}
	return out
}

func (s *Store) CreateSession(token string, userID int64, ip, ua string) error {
	exp := time.Now().Add(30 * 24 * time.Hour).UTC().Format("2006-01-02 15:04:05")
	_, err := s.db.Exec(`INSERT INTO sessions (token, user_id, ip, user_agent, expires_at) VALUES (?, ?, ?, ?, ?)`, token, userID, ip, ua, exp)
	return err
}

func (s *Store) GetSessionUser(token string) (*User, error) {
	var uid int64
	now := time.Now().UTC().Format("2006-01-02 15:04:05")
	err := s.db.QueryRow(`SELECT user_id FROM sessions WHERE token = ? AND expires_at > ? LIMIT 1`, token, now).Scan(&uid)
	if err != nil {
		return nil, err
	}
	return s.GetUserByID(uid)
}

func (s *Store) DeleteSession(token string) {
	_, _ = s.db.Exec(`DELETE FROM sessions WHERE token = ?`, token)
}

func (s *Store) SaveEditorToken(token string, userID int64, client string) error {
	now := time.Now().Unix()
	exp := now + 365*86400
	_, err := s.db.Exec(`INSERT INTO editor_api_tokens (token, user_id, client, created_at, last_used, expires_at) VALUES (?, ?, ?, ?, ?, ?)`,
		token, userID, client, now, now, exp)
	return err
}

func (s *Store) ListAPITokens(userID int64) []APIToken {
	rows, err := s.db.Query(`SELECT id, label, COALESCE(prefix,''), created_at FROM api_tokens WHERE user_id = ? ORDER BY id DESC`, userID)
	if err != nil {
		return nil
	}
	defer rows.Close()
	var out []APIToken
	for rows.Next() {
		var t APIToken
		if rows.Scan(&t.ID, &t.Label, &t.Prefix, &t.CreatedAt) == nil {
			out = append(out, t)
		}
	}
	return out
}

func (s *Store) ListPodcasts() ([]Podcast, error) {
	rows, err := s.db.Query(`
		SELECT p.id, p.slug, p.title, COALESCE(p.description,''), COALESCE(p.cover,''), COALESCE(p.color,'#ff5f7e'),
		       COALESCE(p.language,'es'), COALESCE(p.category,''), COALESCE(p.subcategory,''), COALESCE(p.type,'episodic'),
		       COALESCE(p.parental,'clean'), COALESCE(p.author,''), COALESCE(p.owner_email,''), COALESCE(p.guid,''),
		       COALESCE(p.op3,1), COALESCE(p.auto_transcript,1), COALESCE(p.hidden,0), COALESCE(p.complete,0), COALESCE(p.status,'published'),
		       (SELECT COUNT(*) FROM episodes e WHERE e.podcast_id = p.id),
		       (SELECT COALESCE(SUM(e.downloads),0) FROM episodes e WHERE e.podcast_id = p.id)
		FROM podcasts p ORDER BY p.id ASC`)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var out []Podcast
	for rows.Next() {
		var p Podcast
		if rows.Scan(&p.ID, &p.Slug, &p.Title, &p.Description, &p.Cover, &p.Color, &p.Language, &p.Category, &p.Subcategory, &p.Type, &p.Parental, &p.Author, &p.OwnerEmail, &p.GUID, &p.OP3, &p.AutoTranscript, &p.Hidden, &p.Complete, &p.Status, &p.EpisodeCount, &p.Downloads) == nil {
			out = append(out, p)
		}
	}
	if out == nil {
		out = []Podcast{}
	}
	return out, nil
}

func (s *Store) GetPodcastBySlugOrID(key string) (*Podcast, error) {
	row := s.db.QueryRow(`
		SELECT p.id, p.slug, p.title, COALESCE(p.description,''), COALESCE(p.cover,''), COALESCE(p.color,'#ff5f7e'),
		       COALESCE(p.language,'es'), COALESCE(p.category,''), COALESCE(p.subcategory,''), COALESCE(p.type,'episodic'),
		       COALESCE(p.parental,'clean'), COALESCE(p.author,''), COALESCE(p.owner_email,''), COALESCE(p.guid,''),
		       COALESCE(p.op3,1), COALESCE(p.auto_transcript,1), COALESCE(p.hidden,0), COALESCE(p.complete,0), COALESCE(p.status,'published'),
		       (SELECT COUNT(*) FROM episodes e WHERE e.podcast_id = p.id),
		       (SELECT COALESCE(SUM(e.downloads),0) FROM episodes e WHERE e.podcast_id = p.id)
		FROM podcasts p WHERE LOWER(p.slug) = LOWER(?) OR CAST(p.id AS TEXT) = ? LIMIT 1`, key, key)
	var p Podcast
	if err := row.Scan(&p.ID, &p.Slug, &p.Title, &p.Description, &p.Cover, &p.Color, &p.Language, &p.Category, &p.Subcategory, &p.Type, &p.Parental, &p.Author, &p.OwnerEmail, &p.GUID, &p.OP3, &p.AutoTranscript, &p.Hidden, &p.Complete, &p.Status, &p.EpisodeCount, &p.Downloads); err != nil {
		return nil, err
	}
	return &p, nil
}

func (s *Store) ListEpisodes(podcastID int64, publishedOnly bool, q, tag string, limit int) ([]Episode, error) {
	if limit <= 0 {
		limit = 200
	}
	query := `
		SELECT e.id, e.podcast_id, p.slug, p.title, COALESCE(p.color,'#ff5f7e'), e.guid, e.slug, e.title,
		       COALESCE(e.season,0), COALESCE(e.number,0), COALESCE(e.ep_type,'full'), COALESCE(e.parental,'clean'),
		       COALESCE(e.notes_md,''), COALESCE(e.audio_url,''), COALESCE(e.audio_bytes,0), COALESCE(e.audio_mime,'audio/mpeg'),
		       COALESCE(e.duration_secs,0), COALESCE(NULLIF(e.cover,''), COALESCE(p.cover,'')), COALESCE(e.transcript_url,''), COALESCE(e.chapters_url,''),
		       COALESCE(e.custom_tags,''), e.status, COALESCE(e.published_at, e.created_at), COALESCE(e.downloads,0)
		FROM episodes e
		JOIN podcasts p ON p.id = e.podcast_id
		WHERE 1=1
	`
	var args []any
	if podcastID > 0 {
		query += ` AND e.podcast_id = ?`
		args = append(args, podcastID)
	}
	if publishedOnly {
		query += ` AND e.status = 'published'`
	}
	if q != "" {
		like := "%" + strings.ToLower(q) + "%"
		query += ` AND (LOWER(e.title) LIKE ? OR LOWER(COALESCE(e.notes_md,'')) LIKE ? OR LOWER(COALESCE(e.custom_tags,'')) LIKE ?)`
		args = append(args, like, like, like)
	}
	if tag != "" {
		like := "%" + strings.ToLower(tag) + "%"
		query += ` AND LOWER(COALESCE(e.custom_tags,'')) LIKE ?`
		args = append(args, like)
	}
	query += ` ORDER BY COALESCE(e.published_at, e.created_at) DESC, e.id DESC LIMIT ?`
	args = append(args, limit)

	rows, err := s.db.Query(query, args...)
	if err != nil {
		return nil, err
	}
	defer rows.Close()
	var out []Episode
	for rows.Next() {
		var e Episode
		if rows.Scan(&e.ID, &e.PodcastID, &e.PodcastSlug, &e.PodcastTitle, &e.PodcastColor, &e.GUID, &e.Slug, &e.Title,
			&e.Season, &e.Number, &e.EpType, &e.Parental, &e.NotesMD, &e.AudioURL, &e.AudioBytes, &e.AudioMIME,
			&e.DurationSecs, &e.Cover, &e.TranscriptURL, &e.ChaptersURL, &e.CustomTags, &e.Status, &e.PublishedAt, &e.Downloads) == nil {
			out = append(out, e)
		}
	}
	if out == nil {
		out = []Episode{}
	}
	return out, nil
}

func (s *Store) GetEpisode(podcastID int64, epKey string) (*Episode, error) {
	row := s.db.QueryRow(`
		SELECT e.id, e.podcast_id, p.slug, p.title, COALESCE(p.color,'#ff5f7e'), e.guid, e.slug, e.title,
		       COALESCE(e.season,0), COALESCE(e.number,0), COALESCE(e.ep_type,'full'), COALESCE(e.parental,'clean'),
		       COALESCE(e.notes_md,''), COALESCE(e.audio_url,''), COALESCE(e.audio_bytes,0), COALESCE(e.audio_mime,'audio/mpeg'),
		       COALESCE(e.duration_secs,0), COALESCE(NULLIF(e.cover,''), COALESCE(p.cover,'')), COALESCE(e.transcript_url,''), COALESCE(e.chapters_url,''),
		       COALESCE(e.custom_tags,''), e.status, COALESCE(e.published_at, e.created_at), COALESCE(e.downloads,0)
		FROM episodes e
		JOIN podcasts p ON p.id = e.podcast_id
		WHERE e.podcast_id = ? AND (LOWER(e.slug) = LOWER(?) OR CAST(e.id AS TEXT) = ?) LIMIT 1`, podcastID, epKey, epKey)
	var e Episode
	if err := row.Scan(&e.ID, &e.PodcastID, &e.PodcastSlug, &e.PodcastTitle, &e.PodcastColor, &e.GUID, &e.Slug, &e.Title,
		&e.Season, &e.Number, &e.EpType, &e.Parental, &e.NotesMD, &e.AudioURL, &e.AudioBytes, &e.AudioMIME,
		&e.DurationSecs, &e.Cover, &e.TranscriptURL, &e.ChaptersURL, &e.CustomTags, &e.Status, &e.PublishedAt, &e.Downloads); err != nil {
		return nil, err
	}
	return &e, nil
}

func (s *Store) UnreadAlertsCount() int {
	var c int
	_ = s.db.QueryRow(`SELECT COUNT(*) FROM alerts WHERE read_at IS NULL`).Scan(&c)
	return c
}

func (s *Store) ListAlerts(limit int) []Alert {
	rows, err := s.db.Query(`SELECT id, kind, title, COALESCE(body,''), created_at, COALESCE(read_at,'') FROM alerts ORDER BY id DESC LIMIT ?`, limit)
	if err != nil {
		return nil
	}
	defer rows.Close()
	var out []Alert
	for rows.Next() {
		var a Alert
		if rows.Scan(&a.ID, &a.Kind, &a.Title, &a.Body, &a.CreatedAt, &a.ReadAt) == nil {
			out = append(out, a)
		}
	}
	return out
}
