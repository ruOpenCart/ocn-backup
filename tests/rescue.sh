#!/bin/bash
set -euo pipefail
[[ "$TEST_PASSWORD" =~ ^[a-fA-F0-9]{16}$ ]]
install -d -m 0700 -o www-data -g www-data /handoff "$OCN_BACKUP_DIR"
if [[ ! -e /srv/current ]]; then
    mkdir -p "$OCN_WEBROOT" "$OCN_RESTORE_DIR"
    chmod 0700 "$OCN_RESTORE_DIR"
    cd "$OCN_WEBROOT"
    case "$RESCUE_CASE" in
        legacy) source_tar=/tests/core.tar ;;
        ai) source_tar=/tests/screens/stock.tar ;;
        stock|re1|re2) source_tar=/tests/screens/$RESCUE_CASE.tar ;;
        *) exit 1 ;;
    esac
    tar -xf "$source_tar" --strip-components=1 upload
    cp config-dist.php config.php
    cp admin/config-dist.php admin/config.php
    php install/cli_install.php install \
        --username admin --password "$TEST_PASSWORD" --email shop@example.test \
        --http_server "$OCN_URL" --db_driver mysqli --db_hostname db \
        --db_username root --db_password "$TEST_PASSWORD" --db_database opencart \
        --db_port 3306 --db_prefix oc_ >/tmp/setup.log
    grep -q SUCCESS /tmp/setup.log
    mv install /tmp/installed
    if [[ "$RESCUE_CASE" == ai ]]; then
        cp /tests/screens/theme8.zip /tmp/theme8.zip
        tr -d '\r' </tests/theme8.sh | bash
    fi
    mv system/storage "$OCN_STORAGE"
    sed -i "s@DIR_SYSTEM \\. 'storage/'@'/srv/initial/storage/'@" config.php admin/config.php
    for config in config.php admin/config.php; do
        grep -Fq "define('DIR_STORAGE', '/srv/initial/storage/');" "$config"
    done
    php /tests/rescue_fixture.php seed
    ln -s /srv/initial /srv/current
    chown -R www-data:www-data /srv
fi

cat >/etc/apache2/sites-available/000-default.conf <<'APACHE'
<VirtualHost *:80>
    ServerName shop
    DocumentRoot /srv/current/web
    <Directory /srv/current/web>
        Options FollowSymLinks
        AllowOverride None
        Require all granted
    </Directory>
</VirtualHost>
APACHE
cat >/usr/local/etc/php/conf.d/zz-rescue.ini <<'INI'
auto_prepend_file=/opt/backup/system/guard.php
realpath_cache_size=0
opcache.enable=0
INI
cd /
unset TEST_PASSWORD
exec apache2-foreground
