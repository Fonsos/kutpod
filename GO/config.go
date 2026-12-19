package main

import (
	"encoding/json"
	"os"
)

type Config struct {
	ListenAddr    string `json:"listen_addr"`
	DataDir       string `json:"data_dir"`
	DBDriver      string `json:"db_driver"`
	DBPath        string `json:"db_path"`
	DBHost        string `json:"db_host"`
	DBPort        string `json:"db_port"`
	DBName        string `json:"db_name"`
	DBUser        string `json:"db_user"`
	DBPass        string `json:"db_pass"`
	BaseURL       string `json:"base_url"`
	SiteTitle     string `json:"site_title"`
	SessionSecret string `json:"session_secret"`
}

func loadConfig(path string) (*Config, error) {
	cfg := &Config{
		ListenAddr: "127.0.0.1:8093",
		DataDir:    "/var/www/html/tupodcast/kutpod",
		DBDriver:   "sqlite",
		DBPath:     "/var/www/html/tupodcast/kutpod/storage/kutpod.db",
		DBHost:     "127.0.0.1",
		BaseURL:    "https://www.tupodcast.com",
		SiteTitle:  "TuPodcast",
	}
	b, err := os.ReadFile(path)
	if err != nil {
		return cfg, err
	}
	if err := json.Unmarshal(b, cfg); err != nil {
		return cfg, err
	}
	if cfg.ListenAddr == "" {
		cfg.ListenAddr = "127.0.0.1:8093"
	}
	if cfg.DBDriver == "" {
		cfg.DBDriver = "sqlite"
	}
	if cfg.DBPath == "" {
		cfg.DBPath = cfg.DataDir + "/storage/kutpod.db"
	}
	return cfg, nil
}
