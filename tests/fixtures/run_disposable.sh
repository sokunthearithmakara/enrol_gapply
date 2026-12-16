#!/usr/bin/env bash
# This file is part of Moodle - https://moodle.org/
# SPDX-License-Identifier: GPL-3.0-or-later
# Runs only in throwaway, loopback-only containers. No site config, DB or moodledata are used.
# Optionally pass an existing read-only PHPUnit dependency tree in GAPPLY_PHPUNIT_VENDOR_DIR.
set -euo pipefail

web=$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)
secret=$(openssl rand -hex 24)
phpunit_mount=()
if [[ -n ${GAPPLY_PHPUNIT_VENDOR_DIR:-} ]]; then
    vendor=$(cd "$GAPPLY_PHPUNIT_VENDOR_DIR" && pwd)
    test -f "$vendor/bin/phpunit"
    phpunit_mount=(--mount "type=bind,src=$vendor,dst=/test-vendor,readonly")
fi
db=$(docker run --pull=never --rm -d --label enrol-gapply-fixture=true --network none --tmpfs /var/lib/mysql --tmpfs /run/mysqld \
    --env MARIADB_RANDOM_ROOT_PASSWORD=1 --env MARIADB_DATABASE=gapply_fixture --env MARIADB_USER=fixtures \
    --env MARIADB_PASSWORD="$secret" mariadb:11 --bind-address=127.0.0.1)
trap 'docker stop "$db" >/dev/null 2>&1 || true' EXIT
for i in {1..30}; do
    if docker exec "$db" mariadb-admin --protocol=tcp -h127.0.0.1 ping --silent >/dev/null 2>&1; then
        break
    fi
    sleep 1
done

docker run --pull=never --rm -i --label enrol-gapply-fixture=true --network "container:$db" \
    "${phpunit_mount[@]}" --mount "type=bind,src=$web,dst=/source,readonly" \
    --mount 'type=bind,src=/dev/null,dst=/source/config.php,readonly' --tmpfs /sandbox:exec,size=1100m \
    --env GAPPLY_DISPOSABLE=1 --env FIXTURE_DB_PASSWORD="$secret" \
    --entrypoint bash moodlehq/moodle-php-apache:8.3 -seu <<'BASH'
set -o pipefail
mkdir /sandbox/web /sandbox/moodledata /sandbox/phpunitdata
(cd /source && tar --exclude='./.git' --exclude='./config.php' --exclude='./enrol/gapply/.git' \
    --exclude='./local/hello' --exclude='./local/greetings' --exclude='./.codegraph' --exclude='./vendor' \
    --exclude='./node_modules' -cf - .) \
    | tar -xf - -C /sandbox/web
cd /sandbox/web
cat >config.php <<'PHP'
<?php
global $CFG;
$CFG = new stdClass();
$CFG->dbtype = 'mariadb';
$CFG->dblibrary = 'native';
$CFG->dbhost = '127.0.0.1';
$CFG->dbname = 'gapply_fixture';
$CFG->dbuser = 'fixtures';
$CFG->dbpass = getenv('FIXTURE_DB_PASSWORD');
$CFG->prefix = 'gaf_';
$CFG->dboptions = ['dbport' => 3306, 'dbsocket' => '', 'dbcollation' => 'utf8mb4_unicode_ci'];
$CFG->wwwroot = 'http://127.0.0.1:8999';
$CFG->dataroot = '/sandbox/moodledata';
$CFG->admin = 'admin';
$CFG->directorypermissions = 0770;
$CFG->noemailever = true;
$CFG->phpunit_dataroot = '/sandbox/phpunitdata';
$CFG->phpunit_prefix = 'gafunit_';
require_once(__DIR__ . '/lib/setup.php');
PHP
adminpass=$(php -r 'echo "Synthetic1!" . bin2hex(random_bytes(18));')
if ! php admin/cli/install_database.php --agree-license --adminpass="$adminpass" \
        --fullname='Disposable gapply fixtures' --shortname='gapply-fixtures' >/sandbox/install.log 2>&1; then
    grep -Ei 'required|error|failed|exception|maturity|extension' /sandbox/install.log | head -15 || true
    exit 7
fi
unset adminpass
printf 'Isolated Moodle installation succeeded\n'
# Use only the sandbox's loopback interface. Do not retain request logs with synthetic token URLs.
php -S 127.0.0.1:8999 -t /sandbox/web >/dev/null 2>&1 &
http_pid=$!
trap 'kill "$http_pid" 2>/dev/null || true' EXIT
for i in {1..20}; do
    if php -r 'exit(is_resource(@fsockopen("127.0.0.1", 8999)) ? 0 : 1);'; then
        break
    fi
    sleep 1
done
php -r 'define("CLI_SCRIPT", true); define("WS_SERVER", true); require "config.php";
    require "enrol/gapply/tests/fixtures/disposable_applicant.php";'
php -r 'define("CLI_SCRIPT", true); define("WS_SERVER", true); require "config.php";
    try { require "enrol/gapply/tests/fixtures/disposable_manager.php"; }
    catch (Throwable $e) {
        fwrite(STDERR, get_class($e).": ".$e->getMessage()." (".basename($e->getFile()).":".$e->getLine().")\n");
        exit(1);
    }'
if [[ -f /test-vendor/bin/phpunit ]]; then
    ln -s /test-vendor vendor
    if ! php admin/tool/phpunit/cli/util.php --install >/sandbox/phpunit-install.log 2>&1; then
        tail -20 /sandbox/phpunit-install.log
        exit 8
    fi
    php admin/tool/phpunit/cli/util.php --buildconfig
    php vendor/bin/phpunit --testsuite enrol_gapply_testsuite | tee /sandbox/phpunit.log
    if grep -Fq 'No tests executed!' /sandbox/phpunit.log; then
        exit 9
    fi
fi
BASH
