FROM alpine:3.24

ARG WITH_AUTO=1
RUN apk add --no-cache composer php85-ctype php85-dom php85-mbstring php85-tokenizer php85-xml \
    && if [ "$WITH_AUTO" = 1 ]; then apk add --no-cache php85-pecl-opentelemetry; fi

WORKDIR /comparison
COPY composer.json /bundle/
COPY e2e/comparison/projects.php ./
RUN php85 projects.php \
    && for project in projects/*; do \
        COMPOSER_ALLOW_SUPERUSER=1 composer install --working-dir="$project" --no-scripts --no-dev --no-progress --no-interaction --prefer-dist --quiet || exit 1; \
    done \
    && composer clear-cache --quiet

COPY src/ /bundle/src/
COPY config/ /bundle/config/
COPY e2e/comparison/*.php ./
USER nobody
ENTRYPOINT ["timeout", "-k", "5", "240", "php85", "compare.php"]
