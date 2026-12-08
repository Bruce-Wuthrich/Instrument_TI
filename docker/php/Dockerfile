# Image PHP-FPM de développement (pas de Node.js : AssetMapper)
FROM php:8.5-fpm

ARG UID=1000
ARG GID=1000

# Outils système minimaux (git/unzip pour Composer)
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

# Extensions PHP via install-php-extensions (gère les dépendances système)
COPY --from=ghcr.io/mlocati/php-extension-installer:2.13.4 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions intl pdo_mysql gd zip opcache

# Composer
COPY --from=composer:2.11.3 /usr/bin/composer /usr/local/bin/composer

# Utilisateur non-root aligné sur l'utilisateur WSL
RUN groupadd --gid ${GID} app \
    && useradd --uid ${UID} --gid ${GID} --create-home --shell /bin/bash app

# Dossier du cache Composer appartenant à app : un volume nommé neuf en hérite (sinon il serait créé en root)
RUN mkdir -p /home/app/.composer/cache && chown -R app:app /home/app/.composer

COPY dev.ini /usr/local/etc/php/conf.d/zz-dev.ini

# php-fpm tourne directement sous l'utilisateur app (USER ci-dessous) :
# les fichiers créés par la console ou par FPM appartiennent à l'utilisateur WSL.
WORKDIR /var/www/html
USER app
