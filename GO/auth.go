package main

import (
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha1"
	"crypto/sha256"
	"database/sql"
	"encoding/base32"
	"encoding/binary"
	"encoding/hex"
	"fmt"
	"net/http"
	"strings"
	"sync"
	"time"

	"golang.org/x/crypto/bcrypt"
)

type RateLimiter struct {
	mu       sync.Mutex
	failures map[string][]time.Time
}

func NewRateLimiter() *RateLimiter {
	return &RateLimiter{failures: make(map[string][]time.Time)}
}

func (rl *RateLimiter) IsLimited(ip string) bool {
	rl.mu.Lock()
	defer rl.mu.Unlock()
	cutoff := time.Now().Add(-15 * time.Minute)
	var valid []time.Time
	for _, t := range rl.failures[ip] {
		if t.After(cutoff) {
			valid = append(valid, t)
		}
	}
	rl.failures[ip] = valid
	return len(valid) >= 5
}

func (rl *RateLimiter) RecordFailure(ip string) {
	rl.mu.Lock()
	defer rl.mu.Unlock()
	rl.failures[ip] = append(rl.failures[ip], time.Now())
}

func verifyPassword(plain, hash string) bool {
	if hash == "" {
		return false
	}
	if strings.HasPrefix(hash, "$2y$") || strings.HasPrefix(hash, "$2a$") || strings.HasPrefix(hash, "$2b$") {
		return bcrypt.CompareHashAndPassword([]byte("$2a$"+hash[4:]), []byte(plain)) == nil
	}
	return false
}

// verifyTOTP checks RFC 6238 6-digit TOTP with +-1 step (30s) window.
func verifyTOTP(secretB32, code string) bool {
	cleanSecret := strings.ToUpper(strings.ReplaceAll(strings.TrimSpace(secretB32), " ", ""))
	key, err := base32.StdEncoding.WithPadding(base32.NoPadding).DecodeString(cleanSecret)
	if err != nil {
		return false
	}
	code = strings.TrimSpace(code)
	if len(code) != 6 {
		return false
	}
	nowStep := time.Now().Unix() / 30
	for _, offset := range []int64{-1, 0, 1} {
		var buf [8]byte
		binary.BigEndian.PutUint64(buf[:], uint64(nowStep+offset))
		mac := hmac.New(sha1.New, key)
		mac.Write(buf[:])
		sum := mac.Sum(nil)
		off := sum[len(sum)-1] & 0x0f
		bin := (int(sum[off]&0x7f) << 24) |
			(int(sum[off+1]&0xff) << 16) |
			(int(sum[off+2]&0xff) << 8) |
			int(sum[off+3]&0xff)
		if fmt.Sprintf("%06d", bin%1000000) == code {
			return true
		}
	}
	return false
}

func randomHex(nBytes int) string {
	b := make([]byte, nBytes)
	_, _ = rand.Read(b)
	return hex.EncodeToString(b)
}

func sha256Hex(s string) string {
	sum := sha256.Sum256([]byte(s))
	return hex.EncodeToString(sum[:])
}

func clientIP(r *http.Request) string {
	if xff := r.Header.Get("X-Forwarded-For"); xff != "" {
		return strings.TrimSpace(strings.Split(xff, ",")[0])
	}
	if xri := r.Header.Get("X-Real-IP"); xri != "" {
		return strings.TrimSpace(xri)
	}
	return r.RemoteAddr
}

func (s *Store) VerifyBearer(r *http.Request) (*User, error) {
	auth := r.Header.Get("Authorization")
	tok := strings.TrimSpace(strings.TrimPrefix(auth, "Bearer "))
	if tok == "" {
		return nil, sql.ErrNoRows
	}
	var uid int64
	now := time.Now().Unix()
	err := s.db.QueryRow(`SELECT user_id FROM editor_api_tokens WHERE token = ? AND expires_at > ? LIMIT 1`, tok, now).Scan(&uid)
	if err != nil {
		// Fallback to persistent api_tokens (sha256)
		err = s.db.QueryRow(`SELECT user_id FROM api_tokens WHERE token_hash = ? LIMIT 1`, sha256Hex(tok)).Scan(&uid)
		if err != nil {
			return nil, err
		}
	}
	return s.GetUserByID(uid)
}

const adminCookieName = "kp_sess"

func (s *Store) CurrentAdminUser(r *http.Request) *User {
	c, err := r.Cookie(adminCookieName)
	if err != nil || c.Value == "" {
		return nil
	}
	u, err := s.GetSessionUser(c.Value)
	if err != nil {
		return nil
	}
	return u
}

func setAdminCookie(w http.ResponseWriter, r *http.Request, token string) {
	secure := r.TLS != nil || strings.EqualFold(r.Header.Get("X-Forwarded-Proto"), "https")
	http.SetCookie(w, &http.Cookie{
		Name:     adminCookieName,
		Value:    token,
		Path:     "/",
		Expires:  time.Now().Add(30 * 24 * time.Hour),
		HttpOnly: true,
		Secure:   secure,
		SameSite: http.SameSiteLaxMode,
	})
}

func clearAdminCookie(w http.ResponseWriter) {
	http.SetCookie(w, &http.Cookie{
		Name:     adminCookieName,
		Value:    "",
		Path:     "/",
		MaxAge:   -1,
		HttpOnly: true,
		SameSite: http.SameSiteLaxMode,
	})
}
