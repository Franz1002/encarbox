#!/bin/bash
# Actualiza el sistema de Encarbox en el hosting con lo último de GitHub: baja lo nuevo de la rama en la que está
# la copia del hosting (main desde el 20 de noviembre de 2026), instala las librerías, corre las migraciones y
# deja la configuración en caché.
#
# Uso, en el hosting, por SSH:   ~/actualizar-encarbox.sh
# Ese archivo de la carpeta de inicio es un lanzador que llama a este: lo pone scripts/hosting/instalar-guiones.sh.
# Hasta el 21 de noviembre de 2026 el guion estaba solo ahí, sin copia en ningún lado. No lleva ninguna clave.
#
# Todo va dentro de principal(), que se llama en la última línea: bash lee el archivo a medida que avanza, y el
# `git pull` de aquí adentro puede cambiar este mismo archivo. Así ya lo leyó entero antes de empezar.

set -e

principal() {
    # La carpeta del sistema es la de este archivo, dos niveles arriba (scripts/hosting)
    cd "$(dirname "${BASH_SOURCE[0]}")/../.."

    local yo="scripts/hosting/actualizar-encarbox.sh"
    # El Composer 2 de Hostinger. Se llama con php adelante, como estaba
    local composer="${ENCARBOX_COMPOSER:-/usr/local/bin/composer2}"

    if [ "${1:-}" != "--ya-bajado" ]; then
        echo "== Antes: $(git log --oneline -1)"
        local antes
        antes=$(git rev-parse -q --verify "HEAD:$yo" || true)
        git pull --ff-only

        # Si lo que bajó trae otro guion de actualizar, sigue ese: un paso nuevo vale desde esta misma actualización
        if [ "$(git rev-parse -q --verify "HEAD:$yo" || true)" != "$antes" ]; then
            echo "== El guion de actualizar cambió: sigo con el nuevo"
            exec bash "$yo" --ya-bajado
        fi
    fi

    # --no-scripts: Hostinger no deja que Composer lance otros programas; lo que haría al final se corre aquí abajo
    php "$composer" install --no-dev --optimize-autoloader --no-interaction --no-scripts
    php artisan package:discover --ansi
    php artisan filament:upgrade
    php artisan migrate --force
    php artisan optimize
    echo "== Ahora: $(git log --oneline -1)"
}

principal "$@"; exit $?
