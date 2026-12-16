# FrankenPHP + PHP 8.5 for the Document Extract Kit Bundle demo (Symfony 8)
FROM dunglas/frankenphp:1-php8.5-alpine

# poppler-utils: pdfinfo + pdftotext + pdftoppm (PDF page count, text and page images); tesseract-ocr + Spanish and
# English data: local OCR; util-linux-misc: prlimit (memory cap of those programs, engines.memory_limit).
RUN apk add --no-cache git unzip bash poppler-utils tesseract-ocr tesseract-ocr-data-spa tesseract-ocr-data-eng util-linux-misc

RUN install-php-extensions zip intl sodium pdo_mysql

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

RUN git config --global --add safe.directory /app && \
	git config --global --add safe.directory /var/document-extract-kit-bundle

WORKDIR /app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV PATH="/app/vendor/bin:${PATH}"
ENV SERVER_NAME=:80

COPY docker/frankenphp/Caddyfile /etc/frankenphp/Caddyfile
COPY docker/frankenphp/Caddyfile.dev /etc/frankenphp/Caddyfile.dev
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
