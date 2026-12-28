#!/bin/bash
set -euo pipefail
[[ "$TEST_PASSWORD" =~ ^[a-fA-F0-9]{16}$ ]]
cd /var/www/html
tar -xf /core.tar --strip-components=1 upload
cp config-dist.php config.php
cp admin/config-dist.php admin/config.php
php install/cli_install.php install \
    --username admin --password "$TEST_PASSWORD" --email shop@example.test \
    --http_server http://shop/ --language en-gb --db_driver mysqli --db_hostname db \
    --db_username root --db_password "$TEST_PASSWORD" --db_database opencart \
    --db_port 3306 --db_prefix oc_ >/tmp/setup.log
grep -q SUCCESS /tmp/setup.log
mv install /tmp/installed
if [[ ! -d extension/ocn_language_russian ]]; then cp -R /ru extension/ocn_language_russian; fi
php <<'PHP'
<?php
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli('db', 'root', getenv('TEST_PASSWORD'), 'opencart');
$db->set_charset('utf8mb4');
$rights = json_encode(['access' => ['extension/ocn_backup/module/backup'], 'modify' => []]);
$db->query("INSERT INTO oc_user_group SET name='Observer', permission='$rights'");
$group = $db->insert_id;
$db->query("INSERT INTO oc_user (username, user_group_id, password, firstname, lastname, email, image, status, date_added) SELECT 'observer', $group, password, firstname, lastname, email, image, 1, NOW() FROM oc_user WHERE username='admin'");
if (!$db->query("SELECT 1 FROM oc_language WHERE code='ru-ru'")->num_rows) {
    $db->query("INSERT INTO oc_language SET name='Русский', code='ru-ru', locale='ru_RU.UTF-8', extension='ocn_language_russian', sort_order=2, status=1");
}
$db->query("CREATE DATABASE probe CHARACTER SET utf8mb4");
$pass = $db->real_escape_string(getenv('OCN_RESTORE_PASSWORD'));
$db->query("CREATE USER 'trial'@'%' IDENTIFIED BY '$pass'");
$db->query("GRANT SELECT, INSERT, CREATE ON probe.* TO 'trial'@'%'");
if (getenv('OCN_ENTITY_USER')==='recover') {
    $recovery = $db->real_escape_string(getenv('OCN_ENTITY_PASSWORD'));
    $db->query("CREATE USER 'recover'@'%' IDENTIFIED BY '$recovery'");
    $db->query("GRANT SELECT ON probe.* TO 'recover'@'%'");
    $db->query("GRANT SELECT, INSERT, DELETE ON opencart.* TO 'recover'@'%'");
}
PHP
# Register languages before the first admin request populates the OpenCart cache.
if [[ ${ACCEPT_CASE:-} == ai ]]; then tr -d '\r' </tests/theme8.sh | bash; fi
install -d -m 0700 -o www-data -g www-data "$OCN_BACKUP_DIR" "$OCN_RESTORE_DIR"
echo 'auto_prepend_file=/opt/guard.php' >/usr/local/etc/php/conf.d/backup-guard.ini
printf 'stage3-document' >system/storage/upload/audit.txt
printf 'stage3-original' >image/catalog/audit.png
printf 'excluded' >image/cache/excluded.txt
chown -R www-data:www-data /var/www/html
unset TEST_PASSWORD
exec apache2-foreground
