FROM php:8.4-apache

RUN apt-get update \
	&& apt-get install -y --no-install-recommends git git-lfs openssh-client unzip libonig-dev libzip-dev \
	&& docker-php-ext-install mbstring pdo_mysql zip \
	&& rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV APACHE_DOCUMENT_ROOT=/workspace/apps/php-git-server/public
RUN groupadd --gid 1001 appuser \
	&& useradd --uid 1001 --gid 1001 --no-create-home --shell /usr/sbin/nologin appuser
ENV APACHE_RUN_USER=appuser
ENV APACHE_RUN_GROUP=appuser
RUN sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf \
	&& sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf \
	&& sed -ri -e '/<VirtualHost \*:80>/a\\tAllowEncodedSlashes NoDecode' /etc/apache2/sites-available/000-default.conf \
	&& printf '%s\n' 'AllowEncodedSlashes NoDecode' > /etc/apache2/conf-available/php-git-server-encoded-slashes.conf \
	&& a2enconf php-git-server-encoded-slashes \
	&& a2enmod rewrite headers

WORKDIR /workspace/apps/php-git-server

CMD mkdir -p /data \
	&& chown -R appuser:appuser /data \
	&& php -r 'for ($i = 0; $i < 60; $i++) { try { new PDO(getenv("DB_DSN"), getenv("DB_USER"), getenv("DB_PASSWORD")); exit(0); } catch (Throwable $e) { sleep(1); } } fwrite(STDERR, "MySQL did not become ready in time\n"); exit(1);' \
	&& composer install --no-interaction --prefer-dist \
	&& apache2-foreground
