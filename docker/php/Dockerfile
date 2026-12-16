FROM php:8.3-fpm

# Dependencias del sistema requeridas por Laravel y extensiones
RUN apt-get update && apt-get install -y --no-install-recommends \
    git \
    curl \
    libpng-dev \
    libjpeg62-turbo-dev \
    libfreetype6-dev \
    libonig-dev \
    libxml2-dev \
    libzip-dev \
    libicu-dev \
    zip \
    unzip \
    default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        pdo_mysql \
        mbstring \
        exif \
        pcntl \
        bcmath \
        gd \
        zip \
        intl \
        opcache \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Composer oficial
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Configuración recomendada de PHP
RUN { \
    echo 'memory_limit=256M'; \
    echo 'upload_max_filesize=20M'; \
    echo 'post_max_size=25M'; \
    echo 'max_execution_time=120'; \
} > /usr/local/etc/php/conf.d/dulceria.ini

# Soporte para leer bases de datos Microsoft Access (.mdb / .accdb) de sistemas Windows legacy
RUN apt-get update && apt-get install -y --no-install-recommends mdbtools \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html
