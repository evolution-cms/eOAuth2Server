#!/usr/bin/env bash
set -euo pipefail

cd /var/www/html
if [[ ! -f core/config/database/connections/default.php ]]; then
    cp ht.access .htaccess
    sed -i '/^RewriteEngine On/a RewriteRule ^[.]well-known/oauth-authorization-server/?$ index.php [L,QSA]\nRewriteRule ^[.]well-known/oauth-protected-resource(?:/.*)?$ index.php [L,QSA]' .htaccess
    database=(--databaseType=sqlite)
    if [[ -n ${EOAS_TEST_DB_HOST:-} ]]; then
        database=(--databaseType=mysql --databaseServer="$EOAS_TEST_DB_HOST" --databaseUser=evolution --databasePassword=eoas-demo-db)
    fi
    (cd install && php cli-install.php --typeInstall=1 "${database[@]}" --database=evolution --tablePrefix=evo_ \
        --cmsAdmin=admin --cmsAdminEmail=admin@example.test --cmsPassword=eoas-demo-local --language=en \
        --removeInstall=y --skipComposer=y)
fi

if [[ ! -f core/storage/eoas-demo-ready ]]; then
    mkdir -p core/custom/config/cms/settings
    cat >core/custom/composer.json <<'JSON'
{
    "name": "evolutioncms/custom",
    "minimum-stability": "dev",
    "prefer-stable": true,
    "repositories": [
        {"type": "path", "url": "../../../../../eoas", "options": {"symlink": true}},
        {"type": "path", "url": "../../../../../emcp", "options": {"symlink": true}}
    ],
    "require": {"evolution-cms/eopenauthserver": "*@dev", "evolution-cms/emcp": "*@dev"}
}
JSON
    cp /eoas/docker/demo-config.php core/custom/config/cms/settings/eOpenAuthServer.php
    cat >core/custom/config/cms/settings/eMCP.php <<'PHP'
<?php
return ['auth' => ['mode' => 'pat', 'oauth' => ['enabled' => true]], 'security' => ['enable_write_tools' => true]];
PHP
    (cd core && composer update --no-dev --prefer-dist --no-interaction --optimize-autoloader \
        evolution-cms/eopenauthserver evolution-cms/emcp --with-all-dependencies)
    rm -f core/storage/cache/env.php
    touch core/storage/eoas-demo-ready
fi

(cd core && php artisan migrate --force)
php /eoas/docker/seed-demo.php
chown -R www-data:www-data assets core/storage core/database core/custom core/config
exec apache2-foreground
