#!/bin/sh
set -e

cert=/etc/nginx/certs/cert.pem
key=/etc/nginx/certs/key.pem

# In local development (SSL_SELF_SIGNED=true), generate a self-signed certificate if missing.
if [ "$SSL_SELF_SIGNED" = "true" ] && { [ ! -f "$cert" ] || [ ! -f "$key" ]; }; then
    echo "Generating a self-signed certificate for localhost..."
    mkdir -p /etc/nginx/certs
    openssl req -x509 -nodes -newkey rsa:2048 -days 825 \
        -subj "/CN=localhost" \
        -addext "subjectAltName=DNS:localhost,IP:127.0.0.1,IP:::1" \
        -keyout "$key" -out "$cert" 2>/dev/null || true
fi

# Enable HTTPS on port 443 only when certificate and key are present.
if [ -f "$cert" ] && [ -f "$key" ]; then
    echo "SSL certificate found, enabling HTTPS on port 443."
else
    echo "No SSL certificate found; running in HTTP-only mode on port 80."
    rm -f /etc/nginx/conf.d/ssl.conf
fi
