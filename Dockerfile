# the different stages of this Dockerfile are meant to be built into separate images
# https://docs.docker.com/develop/develop-images/multistage-build/#stop-at-a-specific-build-stage
# https://docs.docker.com/compose/compose-file/#target


# https://docs.docker.com/engine/reference/builder/#understand-how-arg-and-from-interact
ARG PHP_VERSION=8.2.37
ARG CADDY_VERSION=2.11.4
# Caddy binary version, can be ahead of the base image (CADDY_VERSION)
ARG CADDY_BUILD_VERSION=2.11.6
ARG VULCAIN_VERSION=1.4.2
ARG KIN_OPENAPI_VERSION=0.149.0
ARG X_NET_VERSION=0.64.0
ARG GO_JOSE_VERSION=4.1.6
ARG KLAUSPOST_COMPRESS_VERSION=1.20.2
ARG GO_VERSION=1.26

# yarn build
FROM node:22 AS yarn_build
WORKDIR /usr/app
RUN corepack enable && corepack prepare yarn@1.22.22 --activate
RUN apt-get update && apt-get install tar
RUN mkdir -p /usr/app/vendor/symfony
RUN curl -L https://github.com/symfony/ux-autocomplete/archive/v2.7.1.tar.gz -o ux-autocomplete.tar.gz
RUN tar -xzvf ux-autocomplete.tar.gz --directory /usr/app/vendor/symfony
RUN mv /usr/app/vendor/symfony/ux-autocomplete-2.7.1 /usr/app/vendor/symfony/ux-autocomplete
COPY package.json yarn.lock ./
RUN yarn install
COPY . .
RUN yarn build

# Prod image
FROM php:${PHP_VERSION}-fpm-alpine AS app_php

# needed for security updates until the base image is updated (full upgrade, no per-package pinning)
# APK_UPGRADE_DATE (set to the day by the workflows) invalidates the build cache once a day:
# otherwise the cached layer keeps the Alpine packages of the first build (e.g. busybox CVEs).
ARG APK_UPGRADE_DATE=""
RUN echo "apk upgrade ${APK_UPGRADE_DATE}" && apk upgrade --no-cache

# Allow to use development versions of Symfony
ARG STABILITY="stable"
ENV STABILITY ${STABILITY}

# Allow to select Symfony version
ARG SYMFONY_VERSION=""
ENV SYMFONY_VERSION ${SYMFONY_VERSION}

ENV APP_ENV=prod

WORKDIR /srv/app

# php extensions installer: https://github.com/mlocati/docker-php-extension-installer
ADD https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN chmod +x /usr/local/bin/install-php-extensions

# persistent / runtime deps
RUN apk add --no-cache \
		acl \
		fcgi \
		file \
		gettext \
		git \
    	nghttp2 \
        libcrypto3 \
        libssl3 \
	;

# redis 6.4.0 ne compile pas avec install-php-extensions 2.13.4 (php_phpser_api.h manquant) :
# version fixe, à retirer quand l'installateur la gère.
RUN set -eux; \
    install-php-extensions \
    	intl \
    	zip \
    	apcu \
		opcache \
    	xsl \
    	redis-6.3.0 \
    	bcmath \
    ;

###> doctrine/doctrine-bundle ###
RUN apk add --no-cache --virtual .pgsql-deps postgresql-dev; \
	docker-php-ext-install -j$(nproc) pdo_pgsql; \
	apk add --no-cache --virtual .pgsql-rundeps so:libpq.so.5; \
	apk del .pgsql-deps
###< doctrine/doctrine-bundle ###
###< recipes ###

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/conf.d/app.ini $PHP_INI_DIR/conf.d/
COPY docker/php/conf.d/app.prod.ini $PHP_INI_DIR/conf.d/

COPY docker/php/php-fpm.d/zz-docker.conf /usr/local/etc/php-fpm.d/zz-docker.conf
RUN mkdir -p /var/run/php

COPY docker/php/docker-healthcheck.sh /usr/local/bin/docker-healthcheck
RUN chmod +x /usr/local/bin/docker-healthcheck

HEALTHCHECK --interval=10s --timeout=3s --retries=3 CMD ["docker-healthcheck"]

COPY docker/php/docker-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

ENTRYPOINT ["docker-entrypoint"]
CMD ["php-fpm"]

# https://getcomposer.org/doc/03-cli.md#composer-allow-superuser
ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="${PATH}:/root/.composer/vendor/bin"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN chown -R www-data: /srv/app/ /var/run/php/

# prevent the reinstallation of vendors at every changes in the source code
USER www-data
COPY --chown=www-data:www-data composer.* symfony.* ./
RUN set -eux; \
    if [ -f composer.json ]; then \
		composer install --prefer-dist --no-dev --no-autoloader --no-scripts --no-progress; \
		composer clear-cache; \
    fi

# copy sources
COPY --chown=www-data:www-data . .
RUN rm -Rf docker/

RUN set -eux; \
	mkdir -p var/cache var/log; \
	if [ -f composer.json ]; then \
		composer dump-autoload --classmap-authoritative --no-dev; \
		composer dump-env prod; \
		COMPOSER_MEMORY_LIMIT=-1 composer run-script --no-dev post-install-cmd; \
		chmod +x bin/console; sync; \
	fi;

# copy yarn build output
COPY --from=yarn_build --chown=www-data:www-data /usr/app/public/build/ public/build/

# Dev image
FROM app_php AS app_php_dev

USER root

###> recipes ###
###> symfony/panther ###
# Chromium and ChromeDriver
ENV PANTHER_NO_SANDBOX 1
# Not mandatory, but recommended
ENV PANTHER_CHROME_ARGUMENTS='--disable-dev-shm-usage'
RUN apk add --no-cache chromium chromium-chromedriver

# Firefox and geckodriver
#ARG GECKODRIVER_VERSION=0.29.0
#RUN apk add --no-cache firefox
#RUN wget -q https://github.com/mozilla/geckodriver/releases/download/v$GECKODRIVER_VERSION/geckodriver-v$GECKODRIVER_VERSION-linux64.tar.gz; \
#	tar -zxf geckodriver-v$GECKODRIVER_VERSION-linux64.tar.gz -C /usr/bin; \
#	rm geckodriver-v$GECKODRIVER_VERSION-linux64.tar.gz
###< symfony/panther ###


# Additional dev tools (graphviz is to have the dot program to generate the workflows' graphs)
RUN apk add --no-cache \
    	make \
    	nano \
    	vim \
    	neovim \
    	graphviz \
	;

# Load aliases at interactive shell (sh -l)
ENV ENV="/etc/profile"

ENV APP_ENV=dev XDEBUG_MODE=off
USER www-data
# We must create directories to avoid problems with EasyAdmin which checks rights
# even a cloud storgae is used (thoses directories will stay empty when a cloud
# storage is used).
RUN mkdir -p /srv/app/public/storage/uploads/category
RUN mkdir -p /srv/app/public/storage/uploads/menu
RUN mkdir -p /srv/app/public/storage/uploads/product
RUN mkdir -p /srv/app/public/storage/uploads/user

USER root
VOLUME /srv/app/var/

RUN rm $PHP_INI_DIR/conf.d/app.prod.ini; \
	mv "$PHP_INI_DIR/php.ini" "$PHP_INI_DIR/php.ini-production"; \
	mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini"

COPY docker/php/conf.d/app.dev.ini $PHP_INI_DIR/conf.d/

RUN set -eux; \
	install-php-extensions xdebug

RUN rm -f .env.local.php

# Build Caddy with the Vulcain module, using an up-to-date Go toolchain
FROM golang:${GO_VERSION}-alpine AS app_caddy_builder

ARG CADDY_BUILD_VERSION
ARG VULCAIN_VERSION
# Pulled by vulcain, pinned for GHSA-r277-6w6q-xmqw until a vulcain release bumps it
ARG KIN_OPENAPI_VERSION
# Pulled by caddy, pinned for CVE-2026-78669 until a caddy release bumps it
ARG X_NET_VERSION
# Pulled by caddy, pinned for CVE-2026-116587 until a caddy release bumps it
ARG GO_JOSE_VERSION
# Pulled by caddy, pinned for CVE-2026-116591 until a caddy release bumps it
ARG KLAUSPOST_COMPRESS_VERSION

RUN go install github.com/caddyserver/xcaddy/cmd/xcaddy@latest

RUN xcaddy build v${CADDY_BUILD_VERSION} \
	--output /usr/bin/caddy \
	--with github.com/dunglas/vulcain/caddy@v${VULCAIN_VERSION} \
	--with github.com/getkin/kin-openapi/openapi3@v${KIN_OPENAPI_VERSION} \
	--with golang.org/x/net/http2@v${X_NET_VERSION} \
	--with github.com/go-jose/go-jose/v4@v${GO_JOSE_VERSION} \
	--with github.com/klauspost/compress@v${KLAUSPOST_COMPRESS_VERSION}

# Caddy image
FROM caddy:${CADDY_VERSION} AS app_caddy

WORKDIR /srv/app

# 555: the container runs as non-root (helm chart podSecurityContext)
COPY --from=app_caddy_builder --chmod=555 /usr/bin/caddy /usr/bin/caddy

COPY --from=app_php /srv/app/public public/
COPY docker/caddy/Caddyfile /etc/caddy/Caddyfile

# needed for security updates until the base image is updated (full upgrade, no per-package pinning)
# APK_UPGRADE_DATE (set to the day by the workflows) invalidates the build cache once a day:
# otherwise the cached layer keeps the Alpine packages of the first build (e.g. busybox CVEs).
ARG APK_UPGRADE_DATE=""
RUN echo "apk upgrade ${APK_UPGRADE_DATE}" && apk upgrade --no-cache

WORKDIR /srv/app
