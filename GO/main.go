package main

import (
	"context"
	"flag"
	"log"
	"net/http"
	"os/signal"
	"syscall"
	"time"
)

func main() {
	cfgPath := flag.String("config", "config.json", "Ruta al config.json de KutPod")
	flag.Parse()

	cfg, err := loadConfig(*cfgPath)
	if err != nil {
		log.Printf("Aviso leyendo %s (%v), usando valores por defecto", *cfgPath, err)
	}

	store, err := OpenStoreWithConfig(cfg)
	if err != nil {
		log.Fatalf("No se pudo abrir la BD (%s): %v", cfg.DBDriver, err)
	}
	defer store.Close()

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()

	app := NewApp(cfg, store)
	app.startBackgroundWorkers(ctx)
	app.startVideoWorker(ctx)

	srv := &http.Server{
		Addr:              cfg.ListenAddr,
		Handler:           app,
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       600 * time.Second,
		WriteTimeout:      600 * time.Second,
		IdleTimeout:       120 * time.Second,
	}

	go func() {
		<-ctx.Done()
		shutCtx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
		defer cancel()
		_ = srv.Shutdown(shutCtx)
		app.WaitDownloads(5 * time.Second)
	}()

	go app.startTranscriptWorker(ctx)

	log.Printf("KutPod (Go) escuchando en http://%s (driver=%s)", cfg.ListenAddr, cfg.DBDriver)
	if err := srv.ListenAndServe(); err != nil && err != http.ErrServerClosed {
		log.Fatal(err)
	}
}
