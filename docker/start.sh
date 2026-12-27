#!/bin/sh
set -eu

PORT="${PORT:-8080}"

# Dynamically bind Apache to the port provided by Render
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf

# Suppress ServerName warning in logs
if ! grep -q '^ServerName ' /etc/apache2/apache2.conf; then
    echo 'ServerName localhost' >> /etc/apache2/apache2.conf
fi

exec apache2-foreground
