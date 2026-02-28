FROM php:8.3-cli-alpine

RUN apk add --no-cache $PHPIZE_DEPS curl-dev \
    && docker-php-ext-install curl \
    && apk del $PHPIZE_DEPS

WORKDIR /app

COPY src/ /app/src/
COPY public/ /app/public/

CMD ["php", "-S", "0.0.0.0:8000", "-t", "/app/public", "/app/public/router.php"]
