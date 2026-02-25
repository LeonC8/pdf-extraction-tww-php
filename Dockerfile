FROM php:8.3-apache

# Install system dependencies
RUN apt-get update && apt-get install -y \
    poppler-utils \
    libmagickwand-dev \
    libzip-dev \
    unzip \
    && rm -rf /var/lib/apt/lists/*

# Install PHP extensions
RUN pecl install imagick \
    && docker-php-ext-enable imagick \
    && docker-php-ext-install zip

# Install Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Enable Apache mod_rewrite
RUN a2enmod rewrite

# Allow .htaccess overrides
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

# PHP config: increase upload/memory limits
RUN echo "upload_max_filesize=50M\n\
post_max_size=60M\n\
max_execution_time=300\n\
max_input_time=300\n\
memory_limit=512M" > /usr/local/etc/php/conf.d/yacht.ini

WORKDIR /var/www/html

# Install Composer dependencies first (layer caching)
COPY composer.json ./
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Copy application source
COPY . .

# Fix permissions
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
