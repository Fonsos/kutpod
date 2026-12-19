<img width="2254" height="1372" alt="kutpod" src="https://github.com/user-attachments/assets/8898b1e0-7492-45a9-97c7-c4e2e49cb4a2" />
<img width="2252" height="1366" alt="kutpod_front" src="https://github.com/user-attachments/assets/ab13c83f-5bf5-4de2-a7ea-abc69bba20cd" />

# KutPod

<p align="center">
  <strong>🇬🇧 <a href="#english">English</a></strong> · <strong>🇪🇸 <a href="#español">Español</a></strong>
</p>

<p align="center">
  <em>The lightweight, self-hosted podcast platform with native Fediverse (ActivityPub) integration, Podcasting 2.0 namespaces, and pure PHP & SQLite architecture.</em>
</p>

---

<a name="english"></a>
## 🇬🇧 English

**KutPod** is an independent, self-hosted podcast web hosting and management platform built in **pure PHP and SQLite** with zero heavyweight frameworks, Node.js dependencies, or database servers required. It acts as the core server (backend, API, and frontend) of the **KutStudio** suite.

### Key Features

* **Self-Contained & Ultra-Fast**: Runs on any standard Linux web server with PHP 8.1+ and SQLite. No Composer dependencies, no heavy database services (MySQL/PostgreSQL), and minimal memory footprint.
* **Native Fediverse Integration (ActivityPub)**: KutPod functions as a fully federated instance. Fediverse users (Mastodon, Pleroma, Misskey, etc.) can discover, follow, and interact with your podcasts directly using handles like `@mypodcast@yourdomain.com`.
* **Podcasting 2.0 Compliant**: Full support for Podcasting 2.0 tags including a built-in **visual chapter editor** (timestamps, links, and per-chapter artwork), episode-specific art, **searchable & interactive WebVTT/SRT transcripts** with click-to-seek timestamps, funding/value elements, `podcast:person`, and location tags.
* **Native OP3 Analytics & Podcast Details**: Built-in privacy-respecting download and audience analytics via OP3, normalized podcast app grouping, plus the **Podcast Details** plugin (yearly publishing calendar heatmap, gamification badges, title word cloud, cast participation, audio bitrate/size breakdown, and Podcasting 2.0 checklist).
* **Optional Lossless MP3 ID3v2 Tagging**: Optionally embed ID3v2 metadata (title, show, author, season/episode, and cover art) into local MP3 files via `ffmpeg -c copy` from both the web editor and the **KutEditor** API.
* **Dual Runtime — PHP & Go**: Available in both `/PHP/` (pure PHP 8.1+) and `/GO/` (single self-contained Go binary with embedded templates/assets, graceful shutdown, and zero runtime dependencies). Supports **SQLite** (`WAL`, `busy_timeout`, `foreign_keys=ON`), **PostgreSQL**, and **MariaDB/MySQL**.
* **Video Podcasts Plugin (`video_podcast`)**: Upload episode videos and process them asynchronously via `ffprobe`/`ffmpeg` into normalized MP4 (`H.264`/`AAC 48 kHz`/`+faststart`), adaptive **HLS** (`master.m3u8`), and `-16 LUFS` derivative audio for classic RSS. Includes `/feed/{show}/video.xml`, `include_video_in_rss` toggle, `hls.js` web player with Safari native fallback, Video/Audio switch, and Spotify/YouTube export packages.
* **Voicemail Plugin (`voicemail`)**: Clean listener audio comment widget below episode notes with browser recording (`MediaRecorder`) or file upload (max **3 minutes / 15 MB**), **threaded replies**, and cascading delete in `/admin/voicemail` (deleting a message removes its entire thread and audio files).
* **Modular Plugin Ecosystem**: Extend KutPod with built-in plugins: **Video Podcasts**, **Voicemail**, **Podcast Details**, **YouTube Statistics**, **Apple Reporter**, **Episode Sidebar**, **Premium Subscriptions** (Stripe/PayPal with verified webhooks & idempotency), **External Metrics**, **Flarum**, and **KutBlog**.
* **Static Pages & Modern Public Frontend**: Markdown static pages manager (with live/split preview), customizable public show directories, episode pages, and a persistent audio player that continues playing smoothly as visitors browse your site.
* **Granular Permissions, Security & Multi-Show Hosting**: Host unlimited podcast shows from a single installation with multi-user role management, 2FA TOTP, optional **Admin IP/CIDR allowlist**, and safe reference-checked media deletion.
* **RESTful Client API**: High-performance API designed for seamless integration with desktop and mobile clients: **KutEditor**, **KutFast**, and **KutFast_Linux**.
* **Automated Web Installer & Verified Updater**: Web-based setup wizard and one-click in-app updater with automatic backups, ZIP integrity checks, and **SHA-256** verification from GitHub releases.

### Project Structure

* `/PHP/`: Original PHP 8.1+ application (`api/`, `cli/`, `includes/`, `pages/`, `plugins/`, `public/`, `storage/`).
* `/GO/`: High-performance Go port (`kutpod` binary, multi-DB SQLite/PostgreSQL/MariaDB, built-in background workers, race-tested suite).
* `/PHP/cli/video_worker.php`: Asynchronous FFmpeg/ffprobe video transcoding worker for PHP deployments.
* `/GO/deploy/`: `systemd` unit and Nginx migration guide (`MIGRACION_NGINX.md`).

### Installation & Deployment

1. **Clone or Extract**: Place the KutPod files into your web server directory (e.g. `/var/www/html/kutpod`).
2. **Set File Permissions**:
   ```bash
   sudo chown -R www-data:www-data /var/www/html/kutpod
   sudo chmod -R 755 /var/www/html/kutpod
   ```
3. **Web Wizard**: Navigate to `https://yourdomain.com/install.php` in your browser and follow the step-by-step setup wizard to create the administrator account.
4. **Cron Workers (PHP)**: Add the Fediverse and Video transcoding workers to your crontab:
   ```bash
   * * * * * php /var/www/html/kutpod/cli/ap-deliver.php >/dev/null 2>&1
   * * * * * php /var/www/html/kutpod/cli/video_worker.php >/dev/null 2>&1
   ```
   *(In the **Go** version, both workers run automatically inside the `kutpod` binary.)*

> [!IMPORTANT]
> Always review `security_guide.md` and ensure direct HTTP access to the `/storage` directory is blocked in your Nginx or Apache configuration.

### The KutStudio Suite

KutPod connects natively with:
* **KutEditor**: Desktop multitrack DAW, chapter editor, and audio production environment (Qt 6 / C++).
* **KutFast**: Agile web publisher for recording and instant episode creation.
* **KutFast_Linux**: Native Linux desktop companion for rapid episode dispatching.

---

<a name="español"></a>
## 🇪🇸 Español

**KutPod** es una plataforma de alojamiento web y gestión de podcasts independiente y auto-alojada, construida en **PHP puro y SQLite**, sin dependencias de Node.js, Composer ni bases de datos pesadas. Sirve como el núcleo de servidor (backend, API y frontend) de la suite **KutStudio**.

### Características Principales

* **Independiente y Ultra-Ligero**: Funciona en cualquier servidor web estándar con PHP 8.1+ y SQLite. Sin necesidad de servicios pesados (MySQL/PostgreSQL) y con un consumo de recursos mínimo.
* **Integración Nativa con el Fediverso (ActivityPub)**: KutPod actúa como una instancia federada completa. Los usuarios de Mastodon, Pleroma, Misskey y el resto del Fediverso pueden buscar, seguir e interactuar con tus podcasts directamente (ej. `@mipodcast@tudominio.com`).
* **Soporte Podcasting 2.0**: Compatibilidad total con especificaciones de Podcasting 2.0: **editor visual de capítulos** (tiempos, enlaces e imágenes por capítulo), arte individual por episodio, **transcripciones WebVTT/SRT buscables e interactivas** (clic para saltar al segundo exacto), `podcast:person`, enlaces de financiación y geolocalización.
* **Estadísticas Nativas con OP3 y Detalles del Podcast**: Métricas de audiencia y descargas transparentes mediante OP3 con agrupación limpia de apps, más el plugin **Detalles del Podcast** (calendario anual de publicación con mapa de calor, medallas, nube de palabras, participantes/Cast, calidad/tamaño de audio y checklist Podcasting 2.0).
* **Etiquetado ID3v2 Opcional sin Recodificar**: Opción para incrustar automáticamente título, podcast, autor, temporada/episodio y portada en MP3 locales mediante `ffmpeg -c copy`, tanto desde el panel web como desde la API de **KutEditor**.
* **Doble Motor — PHP y Go**: Disponible en `/PHP/` (PHP 8.1+ puro) y en `/GO/` (binario único en Go con plantillas embebidas, apagado limpio y cero dependencias en tiempo de ejecución). Soporte para **SQLite** (`WAL`, `busy_timeout`, `foreign_keys=ON`), **PostgreSQL** y **MariaDB/MySQL**.
* **Plugin de Podcasts en Video (`video_podcast`)**: Sube el video de un episodio y procésalo de forma asíncrona con `ffprobe`/`ffmpeg` para generar MP4 normalizado (`H.264`/`AAC 48 kHz`/`+faststart`), **HLS** adaptativo (`master.m3u8`) y audio derivativo a `-16 LUFS` para el RSS clásico. Incluye `/feed/{show}/video.xml`, flag `include_video_in_rss`, reproductor web con `hls.js` (fallback nativo en Safari), selector Video/Solo Audio y exportación lista para Spotify/YouTube.
* **Plugin Voicemail (`voicemail`)**: Debajo de las notas de cada episodio, los oyentes pueden grabar (`MediaRecorder`) o subir un mensaje de voz de hasta **3 minutos / 15 MB**, con **respuestas en hilo** y moderación en `/admin/voicemail` con **borrado en cascada** (eliminar un mensaje borra todo su hilo y sus archivos de audio).
* **Sistema Modular de Plugins**: Amplía KutPod con plugins integrados: **Podcasts en Video**, **Voicemail**, **Detalles del Podcast**, **Estadísticas de YouTube**, **Apple Reporter**, **Sidebar de Episodios**, **Suscripciones Premium** (Stripe/PayPal con verificación real de firmas e idempotencia), **Métricas Externas**, **Flarum** y **KutBlog**.
* **Páginas Estáticas, Frontend Moderno y Reproductor Continuo**: Editor Markdown con vista previa dividida para páginas públicas, portales personalizables y un reproductor global que no interrumpe el audio al navegar.
* **Seguridad, Permisos y Múltiples Podcasts**: Aloja múltiples programas con roles diferenciados, 2FA TOTP, **control de acceso al panel admin por IP/CIDR**, y borrado seguro de archivos multimedia compartidos.
* **API RESTful para Clientes**: Interfaz de API de alto rendimiento lista para conectar con los clientes de escritorio **KutEditor**, **KutFast** y **KutFast_Linux**.
* **Instalador y Actualizador Web Verificado**: Asistente de configuración paso a paso y actualización en 1 clic desde GitHub Releases con respaldo automático, comprobación ZIP y **verificación SHA-256**.

### Estructura del Proyecto

* `/PHP/`: Aplicación original en PHP 8.1+ (`api/`, `cli/`, `includes/`, `pages/`, `plugins/`, `public/`, `storage/`).
* `/GO/`: Versión nativa en Go (binario `kutpod`, multi-BD SQLite/PostgreSQL/MariaDB, workers integrados y tests con `-race`).
* `/PHP/cli/video_worker.php`: Worker asíncrono de transcodificación FFmpeg/ffprobe para instalaciones PHP.
* `/GO/deploy/`: Servicio `systemd` y guía de migración Nginx (`MIGRACION_NGINX.md`).

### Instalación y Despliegue

1. **Subir Archivos**: Copia los archivos de KutPod en el directorio raíz de tu servidor web (ej. `/var/www/html/kutpod`).
2. **Configurar Permisos**:
   ```bash
   sudo chown -R www-data:www-data /var/www/html/kutpod
   sudo chmod -R 755 /var/www/html/kutpod
   ```
3. **Asistente Web**: Accede a `https://tudominio.com/install.php` y completa el formulario de inicialización para crear el usuario administrador.
4. **Tareas Programadas / Cron (PHP)**: Configura los workers de Fediverso y transcodificación de video en tu crontab:
   ```bash
   * * * * * php /var/www/html/kutpod/cli/ap-deliver.php >/dev/null 2>&1
   * * * * * php /var/www/html/kutpod/cli/video_worker.php >/dev/null 2>&1
   ```
   *(En la versión **Go**, ambos workers corren integrados dentro del binario `kutpod`.)*

> [!IMPORTANT]
> Consulta `security_guide.md` y asegúrate de restringir el acceso web directo al directorio `/storage` en tu servidor web (Nginx o Apache).

### Suite KutStudio

KutPod se integra de forma transparente con:
* **KutEditor**: Editor de audio multipista, gestor de capítulos y generador de episodios (Qt 6 / C++).
* **KutFast**: Publicador web ligero para crear episodios al instante.
* **KutFast_Linux**: Cliente nativo para escritorio Linux enfocado en publicación ágil.

---

## 💖 Support & Donations / Soporte y Donaciones

If you find this project useful and want to support its ongoing development, consider making a donation. Every contribution helps keep the project active, independent, and constantly improving!

Si este proyecto te resulta útil y deseas apoyar su desarrollo continuo, considera hacer una donación. ¡Cada aporte ayuda a mantener el proyecto activo, independiente y en constante evolución!

* ☕ **Buy Me a Coffee**: [buymeacoffee.com/ernestoacostame](https://www.buymeacoffee.com/ernestoacostame)
* 💖 **Ko-fi**: [ko-fi.com/ernestoacostame](https://ko-fi.com/ernestoacostame)
* 🅿️ **PayPal**: [paypal.com/paypalme/elav](https://www.paypal.com/paypalme/elav)

<p align="center">
  <a href="https://www.buymeacoffee.com/ernestoacostame" target="_blank">
    <img src="https://img.shields.io/badge/Buy%20Me%20a%20Coffee-Invítame%20un%20café-FFDD00?style=for-the-badge&logo=buy-me-a-coffee&logoColor=black" alt="Buy Me a Coffee">
  </a>
  &nbsp;&nbsp;
  <a href="https://ko-fi.com/ernestoacostame" target="_blank">
    <img src="https://img.shields.io/badge/Ko--fi-Apóyame-FF5E5B?style=for-the-badge&logo=ko-fi&logoColor=white" alt="Ko-fi">
  </a>
  &nbsp;&nbsp;
  <a href="https://www.paypal.com/paypalme/elav" target="_blank">
    <img src="https://img.shields.io/badge/PayPal-Donar%20%2F%20Donate-00457C?style=for-the-badge&logo=paypal&logoColor=white" alt="PayPal">
  </a>
</p>
