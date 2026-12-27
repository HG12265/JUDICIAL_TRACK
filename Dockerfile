FROM php:8.3-apache

# Install system dependencies and PHP extensions required by JUDICIAL TRACK
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        libpq-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libzip-dev \
        libonig-dev \
        unzip \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo \
        pdo_pgsql \
        gd \
        mbstring \
        zip \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Ensure .htaccess rules in the project root and subdirectories are enforced
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# Basic hardened PHP settings for production
RUN printf '%s\n' \
    'expose_php = Off' \
    'display_errors = Off' \
    'log_errors = On' \
    'error_log = /dev/stderr' \
    'session.cookie_httponly = 1' \
    'session.cookie_samesite = Lax' \
    > /usr/local/etc/php/conf.d/judicial-track.ini

# Copy Composer binary from official image
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install production PHP dependencies first for better layer caching
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

# Copy application source
COPY . .

# Make startup script executable (strip CRLF if checked out on Windows) and ensure Apache owns web root
RUN sed -i 's/\r$//' /var/www/html/docker/start.sh \
    && chmod +x /var/www/html/docker/start.sh \
    && chown -R www-data:www-data /var/www/html

# Render injects $PORT at runtime (defaulting to 8080 locally)
ENV PORT=8080
EXPOSE 8080

CMD ["/var/www/html/docker/start.sh"]
