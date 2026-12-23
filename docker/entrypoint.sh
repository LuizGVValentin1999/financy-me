#!/usr/bin/env bash
set -e
cd /var/www/html

# Só o container "app" prepara o projeto; os outros (fila) só esperam ele.
if [ "${PREPARE_APP:-0}" = "1" ]; then
    composer install --no-interaction --prefer-dist

    if ! grep -q '^APP_KEY=base64:' .env; then
        php artisan key:generate --force
    fi

    php artisan config:clear

    echo "⏳ Aguardando o MySQL..."
    until php artisan migrate --force; do
        sleep 2
    done

    # Base demo só na primeira subida: o DemoSystemSeeder recria o usuário demo.
    if [ "$(php artisan tinker --execute='echo \App\Models\User::count();')" = "0" ]; then
        php artisan db:seed --force
    fi
else
    echo "⏳ Aguardando o app preparar o projeto..."
    until [ -f vendor/autoload.php ] && php artisan migrate:status >/dev/null 2>&1; do
        sleep 2
    done
fi

exec "$@"
