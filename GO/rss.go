package main

import (
	"bytes"
	"crypto/md5"
	"encoding/hex"
	"encoding/xml"
	"fmt"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

func xmlEsc(s string) string {
	var b bytes.Buffer
	_ = xml.EscapeText(&b, []byte(s))
	return b.String()
}

func (app *App) handleFeed(w http.ResponseWriter, r *http.Request, slug string) {
	slug = strings.TrimSuffix(slug, ".xml")
	pod, err := app.store.GetPodcastBySlugOrID(slug)
	if err != nil {
		http.NotFound(w, r)
		return
	}
	eps, err := app.store.ListEpisodes(pod.ID, true, "", "", 200)
	if err != nil {
		http.Error(w, err.Error(), http.StatusInternalServerError)
		return
	}
	base := strings.TrimRight(app.cfg.BaseURL, "/")
	if base == "" {
		base = "https://" + r.Host
	}
	op3Prefix := ""
	if pod.OP3 == 1 {
		op3Prefix = "https://op3.dev/e/"
	}

	var sb strings.Builder
	sb.WriteString(`<?xml version="1.0" encoding="UTF-8"?>` + "\n")
	sb.WriteString(`<rss version="2.0" xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd" xmlns:podcast="https://podcastindex.org/namespace/1.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:content="http://purl.org/rss/1.0/modules/content/">` + "\n")
	sb.WriteString("  <channel>\n")
	sb.WriteString("    <title>" + xmlEsc(pod.Title) + "</title>\n")
	sb.WriteString("    <link>" + xmlEsc(base+"/@"+pod.Slug) + "</link>\n")
	sb.WriteString(`    <atom:link href="` + xmlEsc(base+"/feed/"+pod.Slug) + `" rel="self" type="application/rss+xml"/>` + "\n")
	if app.store.PodcastHasReadyVideo(pod.ID) {
		sb.WriteString(`    <atom:link href="` + xmlEsc(base+"/feed/"+pod.Slug+"/video.xml") + `" rel="alternate" type="application/rss+xml" title="` + xmlEsc(pod.Title+" (Video)") + `"/>` + "\n")
	}
	sb.WriteString("    <language>" + xmlEsc(pod.Language) + "</language>\n")
	sb.WriteString("    <description>" + xmlEsc(pod.Description) + "</description>\n")
	sb.WriteString("    <itunes:author>" + xmlEsc(pod.Author) + "</itunes:author>\n")
	sb.WriteString("    <itunes:summary>" + xmlEsc(pod.Description) + "</itunes:summary>\n")
	sb.WriteString("    <itunes:type>" + xmlEsc(pod.Type) + "</itunes:type>\n")
	sb.WriteString("    <podcast:medium>podcast</podcast:medium>\n")
	explicit := "false"
	if pod.Parental == "explicit" {
		explicit = "true"
	}
	sb.WriteString("    <itunes:explicit>" + explicit + "</itunes:explicit>\n")
	if pod.OwnerEmail != "" {
		ownerName := pod.Author
		if ownerName == "" {
			ownerName = pod.Title
		}
		sb.WriteString("    <itunes:owner>\n")
		sb.WriteString("      <itunes:name>" + xmlEsc(ownerName) + "</itunes:name>\n")
		sb.WriteString("      <itunes:email>" + xmlEsc(pod.OwnerEmail) + "</itunes:email>\n")
		sb.WriteString("    </itunes:owner>\n")
	}
	if pod.Cover != "" {
		cov := pod.Cover
		if strings.HasPrefix(cov, "/") {
			cov = base + cov
		}
		sb.WriteString(`    <itunes:image href="` + xmlEsc(cov) + `"/>` + "\n")
		sb.WriteString("    <image>\n")
		sb.WriteString("      <url>" + xmlEsc(cov) + "</url>\n")
		sb.WriteString("      <title>" + xmlEsc(pod.Title) + "</title>\n")
		sb.WriteString("      <link>" + xmlEsc(base+"/@"+pod.Slug) + "</link>\n")
		sb.WriteString("    </image>\n")
	}
	if pod.Category != "" {
		if pod.Subcategory != "" {
			sb.WriteString(`    <itunes:category text="` + xmlEsc(pod.Category) + `">` + "\n")
			sb.WriteString(`      <itunes:category text="` + xmlEsc(pod.Subcategory) + `"/>` + "\n")
			sb.WriteString("    </itunes:category>\n")
		} else {
			sb.WriteString(`    <itunes:category text="` + xmlEsc(pod.Category) + `"/>` + "\n")
		}
	}
	if pod.GUID != "" {
		sb.WriteString("    <podcast:guid>" + xmlEsc(pod.GUID) + "</podcast:guid>\n")
	}
	sb.WriteString("    <generator>KutPod Go</generator>\n")

	for _, ep := range eps {
		epURL := base + "/@" + pod.Slug + "/" + ep.Slug
		audio := ep.AudioURL
		if strings.HasPrefix(audio, "/") {
			audio = base + audio
		}
		if op3Prefix != "" && audio != "" && !strings.HasPrefix(audio, op3Prefix) {
			audio = op3Prefix + strings.TrimPrefix(strings.TrimPrefix(audio, "https://"), "http://")
		}
		pub := time.Now().UTC().Format(time.RFC1123Z)
		if t, err := time.Parse("2006-01-02 15:04:05", ep.PublishedAt); err == nil {
			pub = t.UTC().Format(time.RFC1123Z)
		} else if t, err := time.Parse(time.RFC3339, ep.PublishedAt); err == nil {
			pub = t.UTC().Format(time.RFC1123Z)
		}
		sb.WriteString("    <item>\n")
		sb.WriteString("      <title>" + xmlEsc(ep.Title) + "</title>\n")
		sb.WriteString("      <itunes:title>" + xmlEsc(ep.Title) + "</itunes:title>\n")
		sb.WriteString("      <link>" + xmlEsc(epURL) + "</link>\n")
		sb.WriteString(`      <guid isPermaLink="false">` + xmlEsc(ep.GUID) + "</guid>\n")
		sb.WriteString("      <pubDate>" + pub + "</pubDate>\n")
		notesRSS := ep.NotesMD
		if app.IsPluginActive("voicemail") {
			notesRSS += "\n\n<p>🎙️ ¿Qué opinas? <a href=\"" + xmlEsc(epURL) + "#kp-voicemail\">Deja tu mensaje de voz</a></p>"
		}
		sb.WriteString("      <description><![CDATA[" + strings.ReplaceAll(notesRSS, "]]>", "]]]]><![CDATA[>") + "]]></description>\n")
		sb.WriteString("      <content:encoded><![CDATA[" + strings.ReplaceAll(notesRSS, "]]>", "]]]]><![CDATA[>") + "]]></content:encoded>\n")
		epExp := "false"
		if ep.Parental == "explicit" {
			epExp = "true"
		}
		sb.WriteString("      <itunes:explicit>" + epExp + "</itunes:explicit>\n")
		if ep.EpType != "" {
			sb.WriteString("      <itunes:episodeType>" + xmlEsc(ep.EpType) + "</itunes:episodeType>\n")
		}
		if ep.Cover != "" {
			ecov := ep.Cover
			if strings.HasPrefix(ecov, "/") {
				ecov = base + ecov
			}
			sb.WriteString(`      <itunes:image href="` + xmlEsc(ecov) + `"/>` + "\n")
		}
		if audio != "" {
			if vm, mErr := app.store.GetEpisodeMedia(ep.ID); mErr == nil && vm.Status == "ready" && vm.VideoSourceURL != "" {
				vURL := vm.VideoSourceURL
				if strings.HasPrefix(vURL, "/") {
					vURL = base + vURL
				}
				hlsURL := vm.HLSManifestURL
				if strings.HasPrefix(hlsURL, "/") {
					hlsURL = base + hlsURL
				}
				if vm.IncludeVideoInRSS {
					sb.WriteString(fmt.Sprintf(`      <enclosure url="%s" length="%d" type="video/mp4"/>`+"\n", xmlEsc(vURL), vm.VideoSizeBytes))
				} else {
					sb.WriteString(fmt.Sprintf(`      <enclosure url="%s" length="%d" type="%s"/>`+"\n", xmlEsc(audio), ep.AudioBytes, xmlEsc(ep.AudioMIME)))
					sb.WriteString(fmt.Sprintf(`      <podcast:alternateEnclosure type="video/mp4" length="%d" title="Video MP4">`+"\n", vm.VideoSizeBytes))
					sb.WriteString(`        <podcast:source uri="` + xmlEsc(vURL) + `"/>` + "\n")
					sb.WriteString("      </podcast:alternateEnclosure>\n")
				}
				if hlsURL != "" {
					sb.WriteString(`      <podcast:alternateEnclosure type="application/x-mpegURL" length="0" title="HLS Video">` + "\n")
					sb.WriteString(`        <podcast:source uri="` + xmlEsc(hlsURL) + `"/>` + "\n")
					sb.WriteString("      </podcast:alternateEnclosure>\n")
				}
			} else {
				sb.WriteString(fmt.Sprintf(`      <enclosure url="%s" length="%d" type="%s"/>`+"\n", xmlEsc(audio), ep.AudioBytes, xmlEsc(ep.AudioMIME)))
			}
		}
		if ep.DurationSecs > 0 {
			sb.WriteString(fmt.Sprintf("      <itunes:duration>%d</itunes:duration>\n", ep.DurationSecs))
		}
		if ep.Season > 0 {
			sb.WriteString(fmt.Sprintf("      <itunes:season>%d</itunes:season>\n", ep.Season))
			sb.WriteString(fmt.Sprintf("      <podcast:season>%d</podcast:season>\n", ep.Season))
		}
		if ep.Number > 0 {
			sb.WriteString(fmt.Sprintf("      <itunes:episode>%d</itunes:episode>\n", ep.Number))
			sb.WriteString(fmt.Sprintf("      <podcast:episode>%d</podcast:episode>\n", ep.Number))
		}
		if ep.TranscriptURL != "" {
			trURL := ep.TranscriptURL
			if strings.HasPrefix(trURL, "/") {
				trURL = base + trURL
			}
			trType := "text/vtt"
			if strings.HasSuffix(strings.ToLower(trURL), ".json") {
				trType = "application/json"
			} else if strings.HasSuffix(strings.ToLower(trURL), ".srt") {
				trType = "application/x-subrip"
			}
			sb.WriteString(`      <podcast:transcript url="` + xmlEsc(trURL) + `" type="` + trType + `"/>` + "\n")
			if trType == "text/vtt" && strings.HasPrefix(ep.TranscriptURL, "/") {
				jsonRel := strings.TrimSuffix(ep.TranscriptURL, ".vtt") + ".json"
				if _, err := os.Stat(filepath.Join(app.cfg.DataDir, "storage", jsonRel)); err == nil {
					sb.WriteString(`      <podcast:transcript url="` + xmlEsc(base+jsonRel) + `" type="application/json"/>` + "\n")
				}
			}
		}
		if ep.ChaptersURL != "" {
			sb.WriteString(`      <podcast:chapters url="` + xmlEsc(ep.ChaptersURL) + `" type="application/json+chapters"/>` + "\n")
		}
		sb.WriteString("    </item>\n")
	}

	sb.WriteString("  </channel>\n</rss>\n")
	body := sb.String()
	sum := md5.Sum([]byte(body))
	etag := `"` + hex.EncodeToString(sum[:]) + `"`
	w.Header().Set("Access-Control-Allow-Origin", "*")
	w.Header().Set("Cache-Control", "public, max-age=300")
	w.Header().Set("ETag", etag)
	if strings.TrimSpace(r.Header.Get("If-None-Match")) == etag {
		w.WriteHeader(http.StatusNotModified)
		return
	}
	w.Header().Set("Content-Type", "application/rss+xml; charset=utf-8")
	_, _ = w.Write([]byte(body))
}
