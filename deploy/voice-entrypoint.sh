#!/bin/sh
set -eu

if [ "${1:-}" = apache2-foreground ]; then
    su -s /bin/sh www-data -c 'php /var/www/html/app/init-container.php'
fi

exec docker-php-entrypoint "$@"
