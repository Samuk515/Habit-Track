FROM php:8.2-apache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Install MySQL support and Composer's archive extractor
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && docker-php-ext-install mysqli \
    && rm -rf /var/lib/apt/lists/*

# Enable Apache rewrite module
RUN a2enmod rewrite

# Copy Apache configuration
COPY apache.conf /etc/apache2/sites-available/000-default.conf

# Copy project files
COPY . /var/www/html/

RUN composer install --no-dev --optimize-autoloader --working-dir=/var/www/html

# Set permissions
RUN chown -R www-data:www-data /var/www/html

EXPOSE 80
