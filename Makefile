SHELL := /bin/bash

PHPCS := ./vendor/bin/phpcs --standard=phpcs.xml --no-colors
PHPCBF := ./vendor/bin/phpcbf --standard=phpcs.xml --no-colors
# setup-php in CI sets memory_limit=-1; match it so local runs don't stop at a lower php.ini limit.
PHPUNIT := php -d memory_limit=-1 ./vendor/bin/phpunit --bootstrap vendor/autoload.php --configuration phpunit.xml
# CI passes the pull request or push range as LINT_DIFF. Recipes read it from the environment
# as "$$LINT_DIFF" so Make never expands it into shell source. Locally, lint the working
# tree against the merge base with origin/main, including untracked files.
override LINT_DIFF := $(value LINT_DIFF)
export LINT_DIFF
LARAVEL ?= 13

.PHONY: install validate lint format test coverage test-laravel test-example

install:
	composer install --prefer-dist --no-progress

validate:
	composer validate --no-check-version --strict

lint: validate
	$(PHPCS) --runtime-set ignore_non_auto_fixable_on_exit 1 lib test
	set -euo pipefail; paths=(':(glob)lib/**/*.php' ':(glob)test/**/*.php'); \
	if [ -n "$${LINT_DIFF:-}" ]; then \
		git diff --name-only --diff-filter=ACMR -z "$$LINT_DIFF" -- "$${paths[@]}"; \
	else \
		base=$$(git merge-base origin/main HEAD) || exit 1; \
		git diff --name-only --diff-filter=ACMR -z "$$base" -- "$${paths[@]}"; \
		git ls-files --others --exclude-standard -z -- "$${paths[@]}"; \
	fi | xargs -0 -r $(PHPCS) --extensions=php

format:
	$(PHPCBF) --runtime-set ignore_non_auto_fixable_on_exit 1 lib test

test:
	$(PHPUNIT) --no-coverage
	PYTHONDONTWRITEBYTECODE=1 python3 -m unittest discover -s sdk_compliance_adapter -v

coverage:
	XDEBUG_MODE=coverage $(PHPUNIT) --coverage-text

test-laravel:
	bash scripts/test-laravel.sh $(LARAVEL)

test-example:
	test -f examples/laravel/composer.lock
	composer validate --working-dir=examples/laravel --strict --no-check-publish
	composer install --working-dir=examples/laravel --prefer-dist --no-progress --no-interaction --no-scripts --no-plugins
	composer audit --working-dir=examples/laravel --locked --no-interaction
	composer run --working-dir=examples/laravel test
