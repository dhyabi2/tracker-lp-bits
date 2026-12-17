# T-13: Digest-pinned for reproducible builds. Update via Renovate.
FROM openresty/openresty:alpine@sha256:8994aa2aaab5f52fe4de69264af620b4b5da47dfd418e862bbcd931e11a60e83

# 安装基础依赖
RUN apk add --no-cache gettext~=1.0 bash~=5.3 curl~=8 openssl~=3.5 socat~=1.8

# Base-image CVE treadmill: the digest-pinned base accumulates CVEs
# (libexpat, libpng, …) faster than the pin is bumped. Upgrade all
# userland packages from the alpine repo at build time instead of
# chasing per-package pins.
RUN apk upgrade --no-cache

# CVE-2026-85091: zlib 1.3.1.x heap overflow in gz_vacate; upgrade to
# the patched build until the pinned digest moves past it.
RUN apk upgrade --no-cache zlib

# CVE-2026-4775: libtiff OOB heap write in putcontig8bitYCbCr44tile;
# upgrade to 4.7.2 until the pinned digest moves past it.
RUN apk upgrade --no-cache tiff

# CVE-2026-111497: Brotli decoder OOB write; upgrade to 1.2.1-r0 until
# the pinned digest moves past it.
RUN apk upgrade --no-cache brotli-libs

# CVE-2026-107891: musl regcomp integer overflow → arbitrary code
# execution; upgrade to 1.2.6-r3 until the pinned digest moves past it.
RUN apk upgrade --no-cache musl musl-utils

# CVE-2026-87636 / CVE-2026-9947 / CVE-2025-10911: libxslt XML type
# confusion and use-after-free; upgrade to 1.1.43-r4 until the pinned
# digest moves past it.
RUN apk upgrade --no-cache libxslt

# CVE-2026-11979 / CVE-2026-86138..44: libxml2 (seven HIGH, fixed in
# 2.13.9-r5); upgrade until the pinned digest moves past it.
RUN apk upgrade --no-cache libxml2

# CVE-2026-124317 / CVE-2026-128241 / CVE-2026-134703: libexpat (fixed
# in 2.11.0-r0); upgrade until the pinned digest moves past it.
RUN apk upgrade --no-cache libexpat

# CVE-2026-140044: busybox (fixed in 1.37.0-r32).
RUN apk upgrade --no-cache busybox busybox-binsh ssl_client

# 拷贝 entrypoint
COPY .docker/openresty/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY .docker/openresty/render-config.sh /usr/local/bin/render-config.sh
COPY .docker/openresty/cert-watcher.sh /usr/local/bin/cert-watcher.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/render-config.sh /usr/local/bin/cert-watcher.sh

# Copy nginx config, site templates, and lua scripts into the image.
# In dev, these are bind-mounted from .docker/openresty/. In production,
# they must be baked into the image because named volumes are empty
# on first mount and would hide the image content.
COPY .docker/openresty/nginx.conf /usr/local/openresty/nginx/conf/nginx.conf
COPY .docker/openresty/sites/ /etc/nginx/conf.d/sites/
COPY .docker/openresty/lua/ /usr/local/openresty/lua/

# Remove the default openresty vhost — it conflicts with our app.conf
# (both listen on port 80 with server_name localhost).
RUN rm -f /etc/nginx/conf.d/default.conf

CMD ["/bin/sh", "/usr/local/bin/entrypoint.sh"]
