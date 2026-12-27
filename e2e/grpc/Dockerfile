FROM alpine:3.24

RUN apk add --no-cache composer php85-pecl-grpc php85-dom php85-mbstring php85-tokenizer php85-xml \
    && php85 --ri grpc

WORKDIR /bundle/e2e/grpc
COPY composer.json /bundle/
COPY e2e/grpc/composer.json ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-scripts --no-dev --no-interaction --prefer-dist --no-progress --no-cache

COPY src/ /bundle/src/
COPY config/ /bundle/config/
COPY e2e/grpc/*.php ./

USER nobody
ENTRYPOINT ["timeout", "-k", "3", "30", "php85", "-d", "memory_limit=128M"]
