#!/bin/bash
# Pone en la carpeta de inicio del hosting los lanzadores de los guiones de Encarbox:
#
#   ~/actualizar-encarbox.sh   baja lo último de GitHub (lo corre Franz por SSH)
#   ~/cola-encarbox.sh         atiende la cola (lo corre cada minuto la tarea programada de hPanel)
#   ~/whatsapp-claves.sh       guarda las claves de Meta (se corre con bash ~/whatsapp-claves.sh)
#
# Un lanzador es un archivo corto que llama al guion de verdad, que está aquí, en scripts/hosting, y se actualiza
# con el sistema. Así los comandos de siempre y la tarea programada no cambian, y los guiones tienen copia en
# GitHub: hasta el 21 de noviembre de 2026 estaban solo en la carpeta de inicio (lo eligió Franz ese día).
#
# Uso, en el hosting, una sola vez (o de nuevo, el día que haya que armar el hosting otra vez):
#     bash ~/domains/encarbox.org/sistema/scripts/hosting/instalar-guiones.sh
#
# Lo que había antes se guarda en ~/guiones-antes/. Si un día hubiera que volver a eso: cp -p ~/guiones-antes/*.sh ~/
# Se puede correr más de una vez: un lanzador que ya está no se vuelve a guardar, ni un guion igual a uno ya guardado.
# No toca el .env ni pide ninguna clave.
#
# Si el sistema está en una versión que todavía no trae los guiones (una vuelta atrás a antes del 21 de noviembre),
# los lanzadores de actualizar y de la cola hacen lo de siempre por su cuenta: la cola nunca se queda sin atender.
#
# ENCARBOX_CASA solo existe para las pruebas automáticas (tests/Feature/GuionesHostingTest.php).

set -Eeuo pipefail

SISTEMA=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
CASA=${ENCARBOX_CASA:-$HOME}
ANTES="$CASA/guiones-antes"
MARCA="Lanzador de Encarbox"
HOY=$(TZ=America/La_Paz date '+%d/%m/%Y')

for guion in actualizar-encarbox.sh cola-encarbox.sh whatsapp-claves.sh; do
    [ -f "$SISTEMA/scripts/hosting/$guion" ] || { echo "Falta scripts/hosting/$guion: actualiza el sistema primero." >&2; exit 1; }
done

# El lanzador de cada guion, por la salida. Las rutas quedan escritas enteras: una tarea programada puede correr
# sin $HOME y desde cualquier carpeta
lanzador() {
    local guion="$SISTEMA/scripts/hosting/$1"

    case $1 in
        actualizar-encarbox.sh) cat <<LANZADOR ;;
#!/bin/bash
# $MARCA: lo puso scripts/hosting/instalar-guiones.sh el $HOY.
# El guion de verdad está en el repositorio y se actualiza con el sistema: este archivo no hace falta tocarlo.
GUION="$guion"
[ -f "\$GUION" ] && exec bash "\$GUION" "\$@"

# Si el sistema está en una versión que todavía no trae el guion: lo de siempre, para poder actualizar igual
set -e
cd "$SISTEMA"
echo "== Antes: \$(git log --oneline -1)"
git pull --ff-only
php /usr/local/bin/composer2 install --no-dev --optimize-autoloader --no-interaction --no-scripts
php artisan package:discover --ansi
php artisan filament:upgrade
php artisan migrate --force
php artisan optimize
echo "== Ahora: \$(git log --oneline -1)"
LANZADOR
        cola-encarbox.sh) cat <<LANZADOR ;;
#!/bin/sh
# $MARCA: lo puso scripts/hosting/instalar-guiones.sh el $HOY.
# El guion de verdad está en el repositorio y se actualiza con el sistema: este archivo no hace falta tocarlo.
GUION="$guion"
[ -f "\$GUION" ] && exec /bin/sh "\$GUION"

# Si el sistema está en una versión que todavía no trae el guion: la cola se atiende igual, como siempre
PHP=\${ENCARBOX_PHP:-/opt/alt/php83/usr/bin/php}
[ -x "\$PHP" ] || PHP=/usr/bin/php
cd "$SISTEMA" || exit 1
TZ=America/La_Paz date '+%d/%m/%Y %H:%M:%S' > "$CASA/cola-encarbox.ultima"
exec "\$PHP" artisan queue:work --stop-when-empty --max-time=50 >> "$CASA/cola-encarbox.log" 2>&1
LANZADOR
        whatsapp-claves.sh) cat <<LANZADOR ;;
#!/bin/bash
# $MARCA: lo puso scripts/hosting/instalar-guiones.sh el $HOY.
# El guion de verdad está en el repositorio y se actualiza con el sistema: este archivo no hace falta tocarlo.
GUION="$guion"
[ -f "\$GUION" ] || { echo "No encuentro \$GUION: actualiza el sistema primero (~/actualizar-encarbox.sh)."; exit 1; }
exec bash "\$GUION" "\$@"
LANZADOR
    esac
}

echo "Guiones de Encarbox en $CASA"

for guion in actualizar-encarbox.sh cola-encarbox.sh whatsapp-claves.sh; do
    destino="$CASA/$guion"
    permisos=755

    if [ -f "$destino" ]; then
        permisos=$(stat -c '%a' "$destino")

        # Lo que había, si no es ya un lanzador, se guarda: con eso se puede volver. Si es igual a uno que ya está
        # guardado (se volvió a los de antes y se instala de nuevo), no se guarda otra vez; si es otro, va con la fecha
        if ! grep -q "$MARCA" "$destino"; then
            mkdir -p "$ANTES"
            guardado=""

            for copia in "$ANTES/$guion" "$ANTES/$guion".*; do
                if [ -f "$copia" ] && cmp -s "$destino" "$copia"; then
                    guardado=$copia
                    break
                fi
            done

            if [ -n "$guardado" ]; then
                echo "  $guion: el de antes ya estaba guardado en ~${guardado#"$CASA"}"
            else
                copia="$ANTES/$guion"
                [ -e "$copia" ] && copia="$copia.$(date '+%Y%m%d-%H%M%S')"
                cp -p "$destino" "$copia"
                echo "  $guion: el de antes quedó en ~${copia#"$CASA"}"
            fi
        fi
    fi

    # Se escribe aparte y se cambia de una vez: la tarea programada de cada minuto nunca lo encuentra a medias
    lanzador "$guion" > "$destino.nuevo"
    bash -n "$destino.nuevo"
    chmod "$permisos" "$destino.nuevo"
    mv -f "$destino.nuevo" "$destino"
    echo "  $guion: ahora llama a scripts/hosting/$guion"
done

echo
echo "Listo. Para comprobarlo:"
echo "  ~/actualizar-encarbox.sh        tiene que actualizar como siempre"
echo "  cat ~/cola-encarbox.ultima      en un minuto, tiene que decir la hora de ahora"
# El comando para volver no se muestra como un paso más: el 21 de noviembre de 2026, escrito al lado de los otros,
# se corrió después de instalar y deshizo la instalación
if [ -d "$ANTES" ]; then
    echo
    echo "Los de antes quedaron guardados en ~/guiones-antes/, por si un día hubiera que volver a ellos."
    echo "Si todo anda, no hay que hacer nada más."
fi
