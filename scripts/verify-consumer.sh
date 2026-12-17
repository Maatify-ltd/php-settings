#!/usr/bin/env bash
# Consumer Verification Harness for maatify/php-settings.
#
# Builds a clean consumer project OUTSIDE the repository, installs the package
# artifact root through Composer (path repository, copied, production
# dependencies only, authoritative classmap), and runs a realistic workflow
# through the public API against the real database. It never requires src/
# directly and never uses the package's autoload-dev or test bootstrap.
#
# Expects the SETTINGS_INTEGRATION_DB_* variables from scripts/with-integration-db.sh.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# A caller may supply a lock resolved from this exact consumer manifest.
resolve_lock=""
if [ "${1:-}" = "--resolve-lock" ] && [ "$#" -eq 2 ] && [[ $2 == /* ]]; then
    resolve_lock="$2"
elif [ "$#" -ne 0 ]; then
    echo "Usage: $0 [--resolve-lock /absolute/output.lock]" >&2
    exit 64
fi

consumer_run() {
    local work="$1"

    # Artifact copy: package content only (no vendor, lock, caches).
    mkdir "$work/artifact" "$work/consumer"
    (cd "$root" && tar --exclude=./vendor --exclude=./composer.lock --exclude=./.phpunit.cache --exclude=./.php-cs-fixer.cache -cf - .) \
        | (cd "$work/artifact" && tar -xf -)

    cat > "$work/consumer/composer.json" <<JSON
{
    "name": "example/settings-consumer",
    "type": "project",
    "repositories": [
        { "type": "path", "url": "../artifact", "options": { "symlink": false } }
    ],
    "require": { "maatify/php-settings": "*@dev" },
    "minimum-stability": "dev",
    "prefer-stable": true,
    "config": { "classmap-authoritative": true, "allow-plugins": false }
}
JSON
    cp "$root/tests/Consumer/consumer.php" "$work/consumer/consumer.php"

    cd "$work/consumer"
    if [ -n "$resolve_lock" ]; then
        composer update --no-dev --no-install --no-scripts --no-interaction --no-progress
        cp composer.lock "$resolve_lock"
        return
    fi
    if [ -n "${SETTINGS_CONSUMER_LOCK:-}" ]; then
        cp "$SETTINGS_CONSUMER_LOCK" composer.lock
        composer validate --check-lock --no-check-publish
    fi
    composer install --no-dev --no-interaction --no-progress --prefer-dist
    php consumer.php
}

run_once() {
    local work
    work="$(mktemp -d "${TMPDIR:-/tmp}/maatify-php-settings-consumer.XXXXXX")"
    # Each run starts from its own clean, independent consumer project.
    (
        trap 'rm -rf "$work"' EXIT
        consumer_run "$work"
    )
}

# Repeatability (TESTING_STANDARD section 3.4): two runs, each from its own clean state.
run_once
if [ -n "$resolve_lock" ]; then
    exit 0
fi
run_once
echo "Consumer harness repeated from two independent clean states."
