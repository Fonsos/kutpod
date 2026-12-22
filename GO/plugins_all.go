package main

import (
	"bytes"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// All 9 KutPod plugin IDs matching PHP KutPod/plugins/*
var AllKutPodPlugins = []KutPodPlugin{
	{ID: "apple_reporter", Name: "Apple Podcasts Reporter", Description: "Sincronización de métricas desde Apple Podcasts Connect"},
	{ID: "youtube_stats", Name: "YouTube Stats", Description: "Estadísticas de listas y vídeos mediante YouTube Data API v3"},
	{ID: "flarum", Name: "Flarum", Description: "Publicación automática de hilos de discusión en Flarum"},
	{ID: "external_metrics", Name: "External Metrics", Description: "Importación y purga de métricas externas CSV"},
	{ID: "episode_sidebar", Name: "Episode Sidebar", Description: "Bloques personalizables en la barra lateral del episodio"},
	{ID: "podcast_details", Name: "Podcast Details", Description: "Detalles enriquecidos y estadísticas por podcast"},
	{ID: "KutBlog", Name: "KutBlog", Description: "Webhook hacia KutBlog al publicar nuevos episodios"},
	{ID: "fediverse", Name: "Fediverse", Description: "Federación ActivityPub (WebFinger, NodeInfo, Actor, Inbox/Outbox)"},
	{ID: "premium", Name: "Premium", Description: "Suscripciones y feeds privados con Stripe y PayPal"},
	{ID: "video_podcast", Name: "Video Podcasts", Description: "Video maestro MP4, streaming adaptativo HLS y paquete Spotify/YouTube"},
	{ID: "voicemail", Name: "Voicemail", Description: "Mensajes de voz con hilos de oyentes (máx. 3 min) y moderación en cascada"},
	{ID: "clips", Name: "Audio Clips", Description: "Crea clips de audio (máx. 90s) de cualquier episodio para compartir en redes sociales"},
}

func (app *App) ListAllPluginsWithParity() []KutPodPlugin {
	activeSet := map[string]bool{}
	for _, id := range app.ActivePluginIDs() {
		activeSet[strings.ToLower(id)] = true
	}
	seen := map[string]bool{}
	var out []KutPodPlugin
	for _, p := range app.ListPlugins() {
		p.Active = activeSet[strings.ToLower(p.ID)]
		seen[strings.ToLower(p.ID)] = true
		out = append(out, p)
	}
	for _, p := range AllKutPodPlugins {
		if !seen[strings.ToLower(p.ID)] {
			p.Active = activeSet[strings.ToLower(p.ID)]
			out = append(out, p)
		}
	}
	return out
}

func (app *App) SavePluginSettings(pluginID string, form url.Values) (string, error) {
	switch strings.ToLower(strings.TrimSpace(pluginID)) {
	case "apple_reporter":
		_ = app.store.SetSetting("apple_reporter_access_token", strings.TrimSpace(form.Get("apple_reporter_access_token")))
		_ = app.store.SetSetting("apple_reporter_user_id", strings.TrimSpace(form.Get("apple_reporter_user_id")))
		_ = app.store.SetSetting("apple_reporter_vendor_id", strings.TrimSpace(form.Get("apple_reporter_vendor_id")))
		auto := "0"
		if form.Get("apple_reporter_auto_sync") != "" {
			auto = "1"
		}
		_ = app.store.SetSetting("apple_reporter_auto_sync", auto)
		return "Configuración de Apple Podcasts Reporter guardada.", nil

	case "youtube_stats":
		_ = app.store.SetSetting("youtube_stats_api_key", strings.TrimSpace(form.Get("youtube_stats_api_key")))
		auto := "0"
		if form.Get("youtube_stats_auto_sync") != "" {
			auto = "1"
		}
		_ = app.store.SetSetting("youtube_stats_auto_sync", auto)
		if iv := strings.TrimSpace(form.Get("youtube_stats_interval_hours")); iv != "" {
			_ = app.store.SetSetting("youtube_stats_interval_hours", iv)
		}
		if pl := strings.TrimSpace(form.Get("youtube_stats_playlists")); pl != "" {
			_ = app.store.SetSetting("youtube_stats_playlists", pl)
		}
		return "Configuración de YouTube Stats guardada.", nil

	case "flarum":
		_ = app.store.SetSetting("flarum_url", strings.TrimRight(strings.TrimSpace(form.Get("flarum_url")), "/"))
		_ = app.store.SetSetting("flarum_api_key", strings.TrimSpace(form.Get("flarum_api_key")))
		uid := strings.TrimSpace(form.Get("flarum_user_id"))
		if uid == "" {
			uid = "1"
		}
		_ = app.store.SetSetting("flarum_user_id", uid)
		return "Configuración de Flarum guardada.", nil

	case "external_metrics":
		if form.Get("action") == "purge_external_stats" {
			_, err := app.store.db.Exec(`DELETE FROM external_platform_stats`)
			if err != nil {
				return "", err
			}
			return "Métricas externas eliminadas.", nil
		}
		return "Sin cambios en métricas externas.", nil

	case "episode_sidebar":
		_ = app.store.SetSetting("episode_sidebar_html", form.Get("episode_sidebar_html"))
		enabled := "0"
		if form.Get("episode_sidebar_enabled") != "" {
			enabled = "1"
		}
		_ = app.store.SetSetting("episode_sidebar_enabled", enabled)
		return "Configuración de barra lateral de episodio guardada.", nil

	case "podcast_details":
		_ = app.store.SetSetting("podcast_details_show_stats", form.Get("podcast_details_show_stats"))
		return "Configuración de detalles de podcast guardada.", nil

	case "kutblog":
		_ = app.store.SetSetting("kutblog_webhook_url", strings.TrimSpace(form.Get("kutblog_webhook_url")))
		_ = app.store.SetSetting("kutblog_webhook_secret", strings.TrimSpace(form.Get("kutblog_webhook_secret")))
		return "Configuración de KutBlog guardada.", nil

	case "premium":
		for _, k := range []string{
			"premium_stripe_webhook_secret",
			"premium_paypal_webhook_id",
			"premium_paypal_client_id",
			"premium_paypal_secret",
			"premium_paypal_sandbox",
		} {
			if form.Has(k) {
				_ = app.store.SetSetting(k, strings.TrimSpace(form.Get(k)))
			}
		}
		return "Configuración de Premium guardada.", nil

	case "fediverse":
		_ = app.store.SetSetting("fediverse_enabled", form.Get("fediverse_enabled"))
		return "Configuración de Fediverse guardada.", nil
	}
	return "", fmt.Errorf("plugin desconocido: %s", pluginID)
}

// NotifyFlarumEpisode creates a discussion thread in Flarum matching KutPod PHP flarum.php
func (app *App) NotifyFlarumEpisode(pod *Podcast, ep *Episode) error {
	if !app.IsPluginActive("flarum") {
		return nil
	}
	settings := app.store.GetSettings()
	baseURL := strings.TrimRight(strings.TrimSpace(settings["flarum_url"]), "/")
	apiKey := strings.TrimSpace(settings["flarum_api_key"])
	userID := strings.TrimSpace(settings["flarum_user_id"])
	if userID == "" {
		userID = "1"
	}
	if baseURL == "" || apiKey == "" {
		return nil
	}
	epURL := fmt.Sprintf("%s/@%s/%s", strings.TrimRight(app.cfg.BaseURL, "/"), pod.Slug, ep.Slug)
	payload, err := json.Marshal(map[string]any{
		"data": map[string]any{
			"type": "discussions",
			"attributes": map[string]any{
				"title":   fmt.Sprintf("%s — %s", pod.Title, ep.Title),
				"content": fmt.Sprintf("%s\n\nEscuchar episodio: %s", ep.NotesMD, epURL),
			},
		},
	})
	if err != nil {
		return err
	}
	req, err := http.NewRequest(http.MethodPost, baseURL+"/api/discussions", bytes.NewReader(payload))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Authorization", fmt.Sprintf("Token %s; userId=%s", apiKey, userID))
	client := &http.Client{Timeout: 10 * time.Second}
	resp, err := client.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	_, _ = io.Copy(io.Discard, resp.Body)
	if resp.StatusCode >= 400 {
		return fmt.Errorf("flarum API HTTP %d", resp.StatusCode)
	}
	return nil
}
