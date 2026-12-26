#!/bin/bash
set -euo pipefail
echo 'mysqli.default_socket=/var/run/mysqld/mysqld.sock' >/usr/local/etc/php/conf.d/testsocket.ini
tar -xf /core.tar --strip-components=1 upload
cp config-dist.php config.php
cp admin/config-dist.php admin/config.php
php install/cli_install.php install \
  --username admin --password "$TEST_PASSWORD" --email admin@example.test \
  --http_server http://shop/ --language en-gb --db_driver mysqli --db_hostname localhost \
  --db_username root --db_password "$TEST_PASSWORD" --db_database opencart \
  --db_port 3306 --db_prefix oc_ >/tmp/setup.log
grep -q SUCCESS /tmp/setup.log || { sed "s/$TEST_PASSWORD/***/g" /tmp/setup.log | tail -c 500; exit 1; }
mv install /tmp/installed
mkdir -m 0700 /tmp/transfer-vault /tmp/release
exec php -d zend.exception_ignore_args=1 /transfer.php
