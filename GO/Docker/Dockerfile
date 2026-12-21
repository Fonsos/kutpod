# ============================================================================
# KutPod (Go) · Dockerfile
# Build context: KutPod/GO/  (docker build -f Docker/Dockerfile .)
# ============================================================================
FROM golang:1.25-alpine AS builder
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY . .
RUN CGO_ENABLED=0 go build -ldflags="-s -w" -o /out/kutpod .

FROM alpine:3.21
RUN apk add --no-cache ca-certificates tzdata ffmpeg
WORKDIR /app
COPY --from=builder /out/kutpod /usr/local/bin/kutpod
COPY Docker/config.docker.json /etc/kutpod/config.json
RUN mkdir -p /data/storage
VOLUME ["/data"]
EXPOSE 8093
ENTRYPOINT ["/usr/local/bin/kutpod"]
CMD ["-config", "/etc/kutpod/config.json"]
