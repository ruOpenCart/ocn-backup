#!/bin/bash
set -euo pipefail
echo 'mysqli.default_socket=/var/run/mysqld/mysqld.sock' >/usr/local/etc/php/conf.d/testsocket.ini
if [[ -f /preview.zip ]]; then
  php -r '$zip=new ZipArchive; if ($zip->open("/preview.zip")!==true || !$zip->extractTo("/package")) exit(1);'
else
  cp -R /source-package /package
fi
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
if [[ "${TRANSFER_VARIANT:-stock}" == ai ]]; then
  cp /theme.zip /tmp/theme8.zip
  sed "s/new mysqli('db'/new mysqli('localhost'/" /theme8.sh | tr -d '\r' | bash
fi
mkdir -m 0700 /tmp/transfer-vault /tmp/release
exec php -d zend.exception_ignore_args=1 /transfer.php
