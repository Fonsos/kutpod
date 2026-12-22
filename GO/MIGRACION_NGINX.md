# Guía de migración de KutPod (PHP → Go)

Adaptada a tu servidor real:
- **VPS (`proxy-casa`):** `www.tupodcast.com` / `tupodcast.com` → WireGuard (`10.0.0.1` → `10.0.0.2:80`).
- **Servidor en casa (`tupodcast.conf`):** Nginx escuchando en `:80` con `root /var/www/html/tupodcast/kutpod`.

---

## 1. ¿Hay que cambiar algo en el VPS?
**No.** El VPS ya reenvía `www.tupodcast.com` hacia `10.0.0.2:80` con `client_max_body_size 512M`.

---

## 2. Compilar el binario de Go
En tu PC con Go instalado:

```bash
cd /home/elav/Developer/KutStudio/GO/kutpod
go mod tidy
GOOS=linux GOARCH=amd64 CGO_ENABLED=0 go build -ldflags="-s -w" -o kutpod .
```

Usa `modernc.org/sqlite` (SQLite puro en Go, sin CGO), compatible al 100% con **KutFast** y **KutEditor** (incluyendo autenticación 2FA/TOTP y `api_tokens`).

---

## 3. Instalar en tu servidor en casa

1. Crea `/opt/kutpod` y copia el binario y la configuración:
   ```bash
   sudo mkdir -p /opt/kutpod
   sudo install -m 755 kutpod /opt/kutpod/kutpod
   sudo cp config.example.json /opt/kutpod/config.json
   ```
2. Edita `/opt/kutpod/config.json`:
   - `listen_addr`: `"127.0.0.1:8093"`
   - `data_dir`: `"/var/www/html/tupodcast/kutpod"`
   - `db_path`: `"/var/www/html/tupodcast/kutpod/storage/kutpod.db"` *(reutiliza tu SQLite actual)*
   - `base_url`: `"https://www.tupodcast.com"`
3. Verifica permisos sobre `storage/` y `media/`:
   ```bash
   sudo chown -R www-data:www-data /var/www/html/tupodcast/kutpod/storage /var/www/html/tupodcast/kutpod/media
   ```
4. Instala y arranca `systemd`:
   ```bash
   sudo cp deploy/kutpod.service /etc/systemd/system/kutpod.service
   sudo systemctl daemon-reload
   sudo systemctl enable --now kutpod
   sudo systemctl status kutpod
   ```

---

## 4. Cambio en Nginx (`/etc/nginx/sites-available/tupodcast.conf`)

En [tupodcast.conf](file:///home/elav/Developer/KutStudio/GO/Servidor/2026-12-14/etc/nginx/sites-available/tupodcast.conf), sustituye el bloque `server { ... }` manteniendo `/media/` directo desde disco (máxima velocidad para los MP3/M4A) y enviando el resto (API, RSS `/feed/`, redirección OP3 `/r/`, web) a Go en `127.0.0.1:8093`:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name www.tupodcast.com tupodcast.com;

    root /var/www/html/tupodcast/kutpod;
    charset utf-8;
    client_max_body_size 512M;

    add_header X-Content-Type-Options "nosniff" always;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;
    add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
    add_header X-XSS-Protection "1; mode=block" always;
    add_header Strict-Transport-Security "max-age=63072000; includeSubDomains; preload" always;

    access_log /var/log/nginx/tupodcast.access.log;
    error_log  /var/log/nginx/tupodcast.error.log;

    set_real_ip_from 10.0.0.1;
    real_ip_header X-Forwarded-For;
    real_ip_recursive on;

    location ~ /\.(?!well-known) {
        deny all; access_log off; log_not_found off;
    }

    # Archivos de audio/portadas directos desde disco
    location ^~ /media/ {
        access_log off;
        expires 30d;
        add_header Cache-Control "public, immutable";
        add_header Accept-Ranges bytes;
        add_header Access-Control-Allow-Origin "*" always;
        try_files $uri =404;
    }

    # Todo lo demás hacia KutPod Go
    location / {
        proxy_pass http://127.0.0.1:8093;
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto https;
        proxy_read_timeout 600s;
        proxy_send_timeout 600s;
    }
}
```

Valida y recarga Nginx:
```bash
sudo nginx -t && sudo systemctl reload nginx
```
