# Nodus OSINT enumeration sidecar. Heavy recon tooling lives here, OUT of the main
# app image: subfinder (passive, 50+ sources incl VirusTotal when keyed) + dnsx
# (active DNS brute-force). A tiny Bun HTTP server wraps them. Internal network only,
# shared-token authed. Kept separate so the NOC app stays lean and this can be scaled
# / rate-limited independently.
# ProjectDiscovery tools built from their release tags on the current Go toolchain, with
# the network/crypto modules raised to their latest patch. The upstream release binaries
# lag Go security releases (v2.17.0 shipped on go1.26.0). Module downloads are checked
# against the Go checksum database.
FROM golang:1.26-bookworm AS pdtools
RUN set -eux; export CGO_ENABLED=0 GOFLAGS=-trimpath; \
    git clone -q --depth 1 -b v2.17.0 https://github.com/projectdiscovery/subfinder /src/sf; cd /src/sf; \
    go get golang.org/x/net@latest golang.org/x/crypto@latest golang.org/x/text@latest github.com/klauspost/compress@latest; go mod tidy; \
    go build -ldflags "-s -w" -o /out/subfinder ./cmd/subfinder; \
    git clone -q --depth 1 -b v1.3.1 https://github.com/projectdiscovery/dnsx /src/dx; cd /src/dx; \
    go get golang.org/x/net@latest golang.org/x/crypto@latest golang.org/x/text@latest github.com/klauspost/compress@latest; go mod tidy; \
    go build -ldflags "-s -w" -o /out/dnsx ./cmd/dnsx

FROM oven/bun:1-debian
RUN apt-get update && apt-get upgrade -y && apt-get install -y --no-install-recommends \
    ca-certificates curl unzip netbase \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /app
# Built from source in the pdtools stage above.
COPY --from=pdtools /out/subfinder /out/dnsx /usr/local/bin/
COPY wordlist.txt /app/wordlist.txt
COPY server.ts /app/server.ts
ENV ENUM_PORT=8099
EXPOSE 8099
# Drop root — the service only spawns subfinder/dnsx and writes per-request temp
# configs under /tmp, none of which need privilege. The oven/bun image ships `bun`.
USER bun
CMD ["bun", "server.ts"]
