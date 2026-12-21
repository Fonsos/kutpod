package main

import (
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
)

func findFlameBin() string {
	candidates := []string{
		strings.TrimSpace(os.Getenv("KUTPOD_FLAME_BIN")),
		"/usr/local/bin/flame",
		"/usr/bin/flame",
	}
	for _, c := range candidates {
		if c == "" {
			continue
		}
		if info, err := os.Stat(c); err == nil && !info.IsDir() {
			return c
		}
	}
	if p, err := exec.LookPath("flame"); err == nil {
		return p
	}
	return ""
}

func shouldEncodeWithFlame(srcPath string) bool {
	if findFlameBin() == "" {
		return false
	}
	if strings.ToLower(filepath.Ext(srcPath)) != ".mp3" {
		return true
	}
	out, err := exec.Command("ffprobe", "-v", "error", "-show_entries", "format=bit_rate", "-of", "default=noprint_wrappers=1:nokey=1", srcPath).Output()
	if err != nil {
		return false
	}
	if br, err := strconv.ParseInt(strings.TrimSpace(string(out)), 10, 64); err == nil && br > 115000 {
		return true
	}
	return false
}

func encodeMP3WithFlame(srcPath, destMP3 string) error {
	flame := findFlameBin()
	if flame == "" {
		return fmt.Errorf("flame not found")
	}
	tmpWav := destMP3 + ".tmp.wav"
	defer os.Remove(tmpWav)

	if out, err := exec.Command("ffmpeg", "-y", "-i", srcPath, "-vn", "-ar", "48000", "-ac", "2", "-c:a", "pcm_s16le", tmpWav).CombinedOutput(); err != nil {
		return fmt.Errorf("ffmpeg wav: %s: %w", string(out), err)
	}
	if out, err := exec.Command(flame, "-b", "96", "-q", "2", "--id3v2-only", "--add-id3v2", tmpWav, destMP3).CombinedOutput(); err != nil {
		_ = os.Remove(destMP3)
		return fmt.Errorf("flame: %s: %w", string(out), err)
	}
	return nil
}
