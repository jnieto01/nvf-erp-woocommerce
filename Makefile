# NVF ERP para WooCommerce. Todo corre en Docker: no hace falta PHP ni WordPress instalados.
#   make sdk    copia la librería de ../store-sdk-php en lib/store-sdk
#   make up     levanta WordPress + WooCommerce en http://localhost:4821 (solo local)
#   make test   corre los tests dentro de ese WordPress
#   make lint   revisa la sintaxis con PHP 8.3
#   make dist   arma dist/nvf-erp-woocommerce-<versión>.zip y su SHA-256
#   make down   apaga (los datos quedan); make clean los borra

VERSION := $(shell sed -n "s/^define('NVF_ERP_WC_VERSION', '\(.*\)');/\1/p" nvf-erp-woocommerce.php)
ENV := dev/.env.local
COMPOSE := docker compose --env-file $(ENV) -f dev/docker-compose.yml
WP := $(COMPOSE) run --rm -T cli wp
SDK := ../store-sdk-php

.PHONY: sdk up test lint dist down clean

sdk:
	rm -rf lib/store-sdk && mkdir -p lib/store-sdk
	cp -R $(SDK)/src lib/store-sdk/src
	cp $(SDK)/LICENSE lib/store-sdk/LICENSE
	@sed -n "s/.*SDK = '\(.*\)'.*/store-sdk-php \1/p" $(SDK)/src/Version.php > lib/store-sdk/VERSION
	@cat lib/store-sdk/VERSION

$(ENV):
	@umask 077; { echo "WP_DB_PASSWORD=$$(openssl rand -hex 16)"; echo "WP_ADMIN_PASSWORD=$$(openssl rand -hex 12)"; } > $(ENV)
	@echo "contraseñas locales en $(ENV)"

up: $(ENV)
	$(COMPOSE) up -d db wp
	@for i in $$(seq 1 60); do curl -s -o /dev/null http://127.0.0.1:4821/ && break; sleep 2; done
	@$(WP) core is-installed 2>/dev/null || $(WP) core install --url=http://localhost:4821 --title="Tienda de prueba NVF" \
		--admin_user=admin --admin_email=admin@example.com --admin_password="$$(sed -n 's/^WP_ADMIN_PASSWORD=//p' $(ENV))" --skip-email
	@$(WP) plugin is-installed woocommerce || $(WP) plugin install woocommerce
	$(WP) plugin activate woocommerce nvf-erp-woocommerce
	$(WP) option update woocommerce_currency USD
	$(WP) rewrite structure '/%postname%/' --hard
	@echo "WordPress en http://localhost:4821/wp-admin (usuario admin, contraseña en $(ENV))"

test:
	$(COMPOSE) run --rm -T cli wp eval-file wp-content/plugins/nvf-erp-woocommerce/tests/run.php $(FILTER)

lint:
	docker run --rm -v "$(CURDIR)":/app:ro -w /app php:8.3-cli sh -c 'find . -name "*.php" -not -path "./dist/*" -print0 | xargs -0 -n1 php -l | grep -v "^No syntax errors" || true; echo ok'

dist:
	@test -f lib/store-sdk/src/Client.php || { echo "falta lib/store-sdk: make sdk"; exit 1; }
	rm -rf dist && mkdir -p dist/nvf-erp-woocommerce
	cp -R nvf-erp-woocommerce.php uninstall.php readme.txt LICENSE includes lib dist/nvf-erp-woocommerce/
	cd dist && zip -qr nvf-erp-woocommerce-$(VERSION).zip nvf-erp-woocommerce && shasum -a 256 nvf-erp-woocommerce-$(VERSION).zip > nvf-erp-woocommerce-$(VERSION).zip.sha256
	rm -rf dist/nvf-erp-woocommerce
	@cat dist/nvf-erp-woocommerce-$(VERSION).zip.sha256

down:
	$(COMPOSE) down

clean:
	$(COMPOSE) down -v
