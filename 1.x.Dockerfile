FROM php:8.5.13-cli

# Add the docker-php-extension-installer
ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

# Install PHP extensions
RUN chmod +x /usr/local/bin/install-php-extensions && \
    install-php-extensions mbstring pdo_mysql pdo_sqlsrv zip exif pcntl gd memcached redis swoole opcache curl readline sqlite3 msgpack igbinary pcov sockets bcmath soap imagick ftp intl

# libheif arrives indirectly via imagick; upgrade it from trixie-security and fail the build if a cached layer keeps an older one
RUN apt-get update && \
    apt-get install -y --only-upgrade $(dpkg-query -W -f='${binary:Package}\n' 'libheif*' | cut -d: -f1) && \
    dpkg --compare-versions "$(dpkg-query -W -f='${Version}' libheif1)" ge 1.23.4 && \
    rm -rf /var/lib/apt/lists/*

# Harden ImageMagick against malicious-image RCE (disable dangerous coders/delegates + resource caps)
COPY docker/imagemagick-policy.xml /tmp/imagemagick-policy.xml
RUN mkdir -p /etc/ImageMagick-7 && \
    for d in /etc/ImageMagick-7 /etc/ImageMagick-6; do \
        if [ -d "$d" ]; then cp /tmp/imagemagick-policy.xml "$d/policy.xml"; fi; \
    done && \
    rm -f /tmp/imagemagick-policy.xml

# Install additional dependencies
RUN apt-get update && apt-get install -y --no-install-recommends \
    build-essential \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    locales \
    zip \
    jpegoptim \
    optipng \
    pngquant \
    gifsicle \
    unzip \
    git \
    curl \
    lua-zlib-dev \
    libmemcached-dev \
    nginx \
    vim \
    xvfb \
    ffmpeg \
    fontconfig \
    libxrender1 \
    libxext6 \
    xfonts-75dpi \
    xfonts-base && \
    apt-get clean && \
    rm -rf /var/lib/apt/lists/*

# Install wkhtmltopdf from GitHub releases (not available in Debian Trixie repos)
RUN ARCH=$(dpkg --print-architecture) && \
    if [ "$ARCH" = "arm64" ]; then \
        curl -L -o /tmp/wkhtmltox.deb https://github.com/wkhtmltopdf/packaging/releases/download/0.12.6.1-3/wkhtmltox_0.12.6.1-3.bookworm_arm64.deb; \
    else \
        curl -L -o /tmp/wkhtmltox.deb https://github.com/wkhtmltopdf/packaging/releases/download/0.12.6.1-3/wkhtmltox_0.12.6.1-3.bookworm_amd64.deb; \
    fi && \
    dpkg -i /tmp/wkhtmltox.deb || apt-get install -f -y && \
    rm /tmp/wkhtmltox.deb

# Node runs the lightweight Playwright PHP protocol bridge. Chromium remains in
# the separate browser container.
RUN curl -fsSL https://deb.nodesource.com/setup_20.x | bash - && \
    apt-get install -y nodejs && \
    apt-get clean && \
    rm -rf /var/lib/apt/lists/*

# --chown here instead of a later `chown -R`/`chmod -R` over the tree: a recursive metadata change
# rewrites every file into a new layer, which doubled the image (two 14.9 GB layers).
COPY --chown=www-data:www-data . /var/www/html/

# Set the working directory
WORKDIR /var/www/html/

# Install Composer globally
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# storage/ and bootstrap/cache/ are .dockerignored, so recreate the skeleton Laravel expects
RUN mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache && \
    chown -R www-data:www-data storage bootstrap/cache && \
    chmod -R 777 storage bootstrap/cache

# Copy configuration files
# COPY ./docker/unit.json /docker-entrypoint.d/
COPY docker/docker-php-ext-opcache-prod.ini /usr/local/etc/php/conf.d/docker-php-ext-opcache.ini
COPY docker/php.ini /usr/local/etc/php/conf.d/zx-app-config.ini

# Configure Git to allow safe directory for the project
RUN git config --global --add safe.directory /var/www/html

# Install PHP dependencies for production
RUN composer install --no-dev --optimize-autoloader

RUN npm install --prefix vendor/playwright-php/playwright/bin \
    --save-exact --ignore-scripts playwright@1.63.0

# Expose the required port
EXPOSE 8000

# Keep container running without starting a web server
CMD ["tail", "-f", "/dev/null"]
