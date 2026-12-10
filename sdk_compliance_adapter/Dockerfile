FROM composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50 AS composer

FROM php:8.3-cli@sha256:a59cecda6bd7ba9b117d3f1047963fdd6e04f8a87012401831ef3caf44324f9a

WORKDIR /app

RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl gzip python3 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/bin/composer

COPY composer.json composer.lock /app/
COPY lib/ /app/lib/
COPY bin/ /app/bin/

RUN composer install --no-interaction --prefer-dist --no-dev --no-progress

COPY sdk_compliance_adapter/ /app/sdk_compliance_adapter/

RUN php -r 'exit(extension_loaded("curl") ? 0 : 1);'

ENV POSTHOG_CONSUMER=lib_curl

RUN PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s sdk_compliance_adapter -p 'test_*.py' -v

EXPOSE 8080

CMD ["python3", "/app/sdk_compliance_adapter/server.py"]
