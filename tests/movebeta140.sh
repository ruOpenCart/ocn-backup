#!/bin/bash
set -euo pipefail
umask 077
cd /var/www/html
echo 'mysqli.default_socket=/var/run/mysqld/mysqld.sock' >/usr/local/etc/php/conf.d/testsocket.ini
php -r '$z = new ZipArchive; if (hash_file("sha256","/package.zip")!==getenv("MOVE_SHA") || $z->open("/package.zip")!==true || !$z->extractTo("/package")) exit(1);'
mkdir -m 0700 "$OCN_BACKUP_DIR" /tmp/keys
if [[ "$SIDE" == origin ]]; then
    chmod 0700 /offline /receipt
    mkdir -m 0700 /tmp/transit
    tar -xf /core.tar --strip-components=1 upload
    cp config-dist.php config.php
    cp admin/config-dist.php admin/config.php
    php install/cli_install.php install --username admin --password "$TEST_PASSWORD" --email tester@example.test \
      --http_server http://origin:8081/ --language en-gb --db_driver mysqli --db_hostname localhost \
      --db_username root --db_password "$TEST_PASSWORD" --db_database opencart --db_port 3306 --db_prefix oc_ >/tmp/setup.log
    grep -q SUCCESS /tmp/setup.log
    mv install /tmp/installed
    php -d zend.exception_ignore_args=1 /move.php
    unset TEST_PASSWORD
    php -S 0.0.0.0:8080 -t /tmp/transit 2>/tmp/export.log &
    touch /tmp/ready
    exec php -S 0.0.0.0:8081 -t /var/www/html 2>/tmp/http.log
else
    mkdir -p /var/www/html/{admin,system/storage}
    mkdir -m 0700 /tmp/release
    php -d zend.exception_ignore_args=1 /move.php
    unset TEST_PASSWORD
    cd /tmp/release/web
    touch /tmp/ready
    exec php -S 0.0.0.0:8081 -t /tmp/release/web /gate.php 2>/tmp/http.log
fi
