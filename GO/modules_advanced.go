package main

import (
	"encoding/csv"
	"encoding/xml"
	"fmt"
	"io"
	"net/http"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"time"
)

type rssFeed struct {
	Channel struct {
		Title       string `xml:"title"`
		Description string `xml:"description"`
		Language    string `xml:"language"`
		Items       []struct {
			Title       string `xml:"title"`
			Description string `xml:"description"`
			GUID        string `xml:"guid"`
			PubDate     string `xml:"pubDate"`
			Duration    string `xml:"duration"`
			Enclosure   struct {
				URL    string `xml:"url,attr"`
				Length int64  `xml:"length,attr"`
				Type   string `xml:"type,attr"`
			} `xml:"enclosure"`
		} `xml:"item"`
	} `xml:"channel"`
}

type FFmpegJob struct {
	ID        int64
	EpisodeID int64
	Title     string
	Input     string
	Output    string
	Status    string
	Error     string
	CreatedAt string
}

var (
	ffmpegMu   sync.Mutex
	ffmpegJobs []FFmpegJob
	ffmpegSeq  int64
)

func parseITunesDuration(s string) int {
	s = strings.TrimSpace(s)
	if s == "" {
		return 0
	}
	if n, err := strconv.Atoi(s); err == nil {
		return n
	}
	parts := strings.Split(s, ":")
	if len(parts) == 2 {
		m, _ := strconv.Atoi(parts[0])
		sec, _ := strconv.Atoi(parts[1])
		return m*60 + sec
	}
	if len(parts) == 3 {
		h, _ := strconv.Atoi(parts[0])
		m, _ := strconv.Atoi(parts[1])
		sec, _ := strconv.Atoi(parts[2])
		return h*3600 + m*60 + sec
	}
	return 0
}

func (app *App) importRSSFeed(feedURL string) (string, int, error) {
	client := &http.Client{Timeout: 25 * time.Second}
	resp, err := client.Get(feedURL)
	if err != nil {
		return "", 0, err
	}
	defer resp.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 16<<20))
	if err != nil {
		return "", 0, err
	}
	var rss rssFeed
	if err := xml.Unmarshal(raw, &rss); err != nil {
		return "", 0, err
	}
	title := strings.TrimSpace(rss.Channel.Title)
	if title == "" {
		return "", 0, fmt.Errorf("el feed RSS no tiene título")
	}
	slug := makeSlug(title)
	pod, err := app.store.GetPodcastBySlugOrID(slug)
	var podID int64
	if err != nil {
		res, err := app.store.db.Exec(`INSERT INTO podcasts (slug, title, description, language, guid, op3, status) VALUES (?, ?, ?, ?, ?, 1, 'published')`,
			slug, title, rss.Channel.Description, rss.Channel.Language, randomHex(16))
		if err != nil {
			return "", 0, err
		}
		podID, _ = res.LastInsertId()
	} else {
		podID = pod.ID
	}

	imported := 0
	for _, it := range rss.Channel.Items {
		epSlug := makeSlug(it.Title)
		guid := strings.TrimSpace(it.GUID)
		if guid == "" {
			guid = randomHex(16)
		}
		pub := time.Now().UTC().Format("2006-01-02 15:04:05")
		if t, err := time.Parse(time.RFC1123Z, it.PubDate); err == nil {
			pub = t.UTC().Format("2006-01-02 15:04:05")
		} else if t, err := time.Parse(time.RFC1123, it.PubDate); err == nil {
			pub = t.UTC().Format("2006-01-02 15:04:05")
		}
		dur := parseITunesDuration(it.Duration)
		mime := it.Enclosure.Type
		if mime == "" {
			mime = "audio/mpeg"
		}
		res, err := app.store.db.Exec(`
			INSERT OR IGNORE INTO episodes (podcast_id, guid, slug, title, notes_md, audio_url, audio_bytes, audio_mime, duration_secs, status, published_at)
			VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'published', ?)`,
			podID, guid, epSlug, it.Title, it.Description, it.Enclosure.URL, it.Enclosure.Length, mime, dur, pub)
		if err == nil {
			if aff, _ := res.RowsAffected(); aff > 0 {
				imported++
			}
		}
	}
	return slug, imported, nil
}

func (app *App) enqueueFFmpegJob(ep *Episode) {
	if ep == nil || !strings.HasPrefix(ep.AudioURL, "/media/") {
		return
	}
	inPath := filepath.Join(app.cfg.DataDir, strings.TrimPrefix(ep.AudioURL, "/"))
	outPath := strings.TrimSuffix(inPath, filepath.Ext(inPath)) + "_norm.mp3"
	ffmpegMu.Lock()
	ffmpegSeq++
	id := ffmpegSeq
	ffmpegJobs = append(ffmpegJobs, FFmpegJob{
		ID:        id,
		EpisodeID: ep.ID,
		Title:     ep.Title,
		Input:     inPath,
		Output:    outPath,
		Status:    "processing",
		CreatedAt: time.Now().Format("2006-01-02 15:04:05"),
	})
	ffmpegMu.Unlock()

	go func() {
		ffmpegBin, ffErr := findMediaBin("ffmpeg")
		if ffErr != nil {
			ffmpegMu.Lock()
			for i := range ffmpegJobs {
				if ffmpegJobs[i].ID == id {
					ffmpegJobs[i].Status = "failed"
					ffmpegJobs[i].Error = ffErr.Error()
					break
				}
			}
			ffmpegMu.Unlock()
			return
		}
		cmd := exec.Command(ffmpegBin, "-y", "-i", inPath, "-af", "loudnorm=I=-16:TP=-1.5:LRA=11", "-codec:a", "libmp3lame", "-b:a", "192k", outPath)
		out, err := cmd.CombinedOutput()
		ffmpegMu.Lock()
		defer ffmpegMu.Unlock()
		for i := range ffmpegJobs {
			if ffmpegJobs[i].ID == id {
				if err != nil {
					ffmpegJobs[i].Status = "failed"
					ffmpegJobs[i].Error = string(out)
				} else {
					ffmpegJobs[i].Status = "done"
					newRel := "/media/" + strings.TrimPrefix(strings.TrimPrefix(outPath, filepath.Join(app.cfg.DataDir, "media")), "/")
					_, _ = app.store.db.Exec(`UPDATE episodes SET audio_url = ? WHERE id = ?`, newRel, ep.ID)
				}
				break
			}
		}
	}()
}

func (app *App) handleExternalCSVImport(r *http.Request) (int, error) {
	if err := r.ParseMultipartForm(32 << 20); err != nil {
		return 0, err
	}
	podID, _ := strconv.ParseInt(r.FormValue("podcast_id"), 10, 64)
	platform := r.FormValue("platform")
	if platform == "" {
		platform = "apple"
	}
	f, hdr, err := r.FormFile("csv")
	if err != nil {
		return 0, err
	}
	defer f.Close()
	cr := csv.NewReader(f)
	rows, err := cr.ReadAll()
	if err != nil {
		return 0, err
	}
	eps, _ := app.store.ListEpisodes(podID, false, "", "", 500)
	byTitle := map[string]int64{}
	for _, e := range eps {
		byTitle[strings.ToLower(strings.TrimSpace(e.Title))] = e.ID
	}
	imported := 0
	for i, row := range rows {
		if i == 0 || len(row) < 2 {
			continue
		}
		epID, ok := byTitle[strings.ToLower(strings.TrimSpace(row[0]))]
		if !ok {
			continue
		}
		plays, _ := strconv.Atoi(strings.TrimSpace(row[1]))
		listeners := plays
		if len(row) > 2 {
			if l, err := strconv.Atoi(strings.TrimSpace(row[2])); err == nil {
				listeners = l
			}
		}
		_, err := app.store.db.Exec(`
			INSERT INTO external_platform_stats (podcast_id, episode_id, platform, source_file, plays, listeners)
			VALUES (?, ?, ?, ?, ?, ?)
			ON CONFLICT(episode_id, platform) DO UPDATE SET plays = excluded.plays, listeners = excluded.listeners, imported_at = datetime('now')`,
			podID, epID, platform, hdr.Filename, plays, listeners)
		if err == nil {
			imported++
		}
	}
	return imported, nil
}
