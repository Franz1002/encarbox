#!/bin/bash
# Actualiza el sistema de Encarbox en el hosting con lo último de GitHub: baja lo nuevo de la rama en la que está
# la copia del hosting (main desde el 20 de noviembre de 2026), instala las librerías, corre las migraciones y
# deja la configuración en caché. Al terminar dice qué cambios entraron y comprueba que el sitio responde
# (php artisan sitio:revisar): si una actualización rompe algo, se ve en ese mismo momento.
#
# Uso, en el hosting, por SSH:   ~/actualizar-encarbox.sh
# Ese archivo de la carpeta de inicio es un lanzador que llama a este: lo pone scripts/hosting/instalar-guiones.sh.
# Hasta el 21 de noviembre de 2026 el guion estaba solo ahí, sin copia en ningún lado. No lleva ninguna clave.
#
# Todo va dentro de principal(), que se llama en la última línea: bash lee el archivo a medida que avanza, y el
# `git pull` de aquí adentro puede cambiar este mismo archivo. Así ya lo leyó entero antes de empezar.

set -e

# Dice qué cambios entraron con esta actualización: el título de cada commit que se sumó a la rama, el más nuevo
# primero. $1 es el commit en el que estaba el sistema antes de bajar lo nuevo
cambios() {
    local desde="$1" cuantos

    # Sin saber desde dónde (o con algo que no es un commit), no dice nada
    if [ -z "$desde" ] || ! git rev-parse -q --verify "$desde^{commit}" > /dev/null; then
        return 0
    fi

    cuantos=$(git rev-list --count --first-parent "$desde..HEAD")

    if [ "$cuantos" -eq 0 ]; then
        echo "== No entró ningún cambio: ya estaba al día"
    elif [ "$cuantos" -eq 1 ]; then
        echo "== Entró 1 cambio:"
    else
        echo "== Entraron $cuantos cambios:"
    fi

    git log --oneline --no-decorate --first-parent -n 20 "$desde..HEAD" | sed 's/^/   /'

    if [ "$cuantos" -gt 20 ]; then
        echo "   … y $((cuantos - 20)) más"
    fi

    return 0
}

principal() {
    # La carpeta del sistema es la de este archivo, dos niveles arriba (scripts/hosting)
    cd "$(dirname "${BASH_SOURCE[0]}")/../.."

    # Mientras se actualiza, la cola de cada minuto (cola-encarbox.sh) salta su vuelta: si arranca justo cuando
    # `optimize` rehace los archivos guardados (las rutas, la configuración), no los encuentra y anota un error en
    # «Errores del sistema» (pasó el 5 de diciembre de 2026). La marca se quita al terminar, salga bien o mal; si
    # quedara (la conexión se cortó a la mitad), la cola no le hace caso pasados 15 minutos. Un guion nuevo que
    # sigue con `exec` pone la suya
    local marca
    marca="$(pwd)/storage/framework/actualizando-encarbox"
    mkdir -p storage/framework
    date > "$marca"
    trap 'rm -f "'"$marca"'"' EXIT

    local yo="scripts/hosting/actualizar-encarbox.sh"
    # El Composer 2 de Hostinger. Se llama con php adelante, como estaba
    local composer="${ENCARBOX_COMPOSER:-/usr/local/bin/composer2}"
    # El commit en el que estaba el sistema antes de bajar lo nuevo: con él se dice al final qué entró
    local desde=""

    if [ "${1:-}" != "--ya-bajado" ]; then
        echo "== Antes: $(git log --oneline -1)"
        desde=$(git rev-parse -q --verify HEAD || true)
        local antes
        antes=$(git rev-parse -q --verify "HEAD:$yo" || true)
        git pull --ff-only

        # Si lo que bajó trae otro guion de actualizar, sigue ese: un paso nuevo vale desde esta misma actualización
        if [ "$(git rev-parse -q --verify "HEAD:$yo" || true)" != "$antes" ]; then
            echo "== El guion de actualizar cambió: sigo con el nuevo"
            exec bash "$yo" --ya-bajado "$desde"
        fi
    else
        # Lo llamó la versión anterior de este guion, que ya bajó lo nuevo. Las de hasta el 21 de noviembre de 2026
        # no pasan el commit de antes: git lo recuerda en ORIG_HEAD, que deja al bajar
        desde="${2:-}"
        if [ -z "$desde" ]; then
            desde=$(git rev-parse -q --verify ORIG_HEAD || true)
        fi
    fi

    # --no-scripts: Hostinger no deja que Composer lance otros programas; lo que haría al final se corre aquí abajo
    php "$composer" install --no-dev --optimize-autoloader --no-interaction --no-scripts
    php artisan package:discover --ansi
    php artisan filament:upgrade
    php artisan migrate --force
    php artisan optimize
    echo "== Ahora: $(git log --oneline -1)"
    cambios "$desde"

    # Por último, que el sitio responda: una actualización puede dejar andando los comandos y rota la página.
    # El comando dice qué vio en un renglón, y termina con 0 (responde bien), 2 (desde aquí no se pudo llegar al
    # sitio: no dice que esté caído) u otra cosa (respondió con un error)
    local sitio=0 dijo
    dijo=$(php artisan sitio:revisar) || sitio=$?
    echo "== ${dijo:-El comando que revisa el sitio no dijo nada}"

    if [ "$sitio" -eq 2 ]; then
        echo "   No se pudo comprobar desde el hosting: abre el sitio en el navegador para ver que anda."
    elif [ "$sitio" -ne 0 ]; then
        echo "== OJO: el sitio no quedó respondiendo bien después de actualizar."
        echo "   Ábrelo en el navegador y pásale a Claude todo lo de arriba."
        if [ -n "$desde" ]; then
            echo "   Antes de actualizar estaba en ${desde:0:7}."
        fi
        return 1
    fi
}

principal "$@"; exit $?
