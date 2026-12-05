#!/usr/bin/env bash
# Respaldo de Encarbox (parte 4 del plan de seguridad del 17 de noviembre de 2026): cada noche, la base de
# datos y los archivos privados (el QR de cobro, los comprobantes de pago y las fotos de las incidencias) van
# al Google Drive de Encarbox, fuera del hosting. En el Drive, dentro de la carpeta "Respaldos Encarbox":
#
#   diarios/      la base de datos de cada noche; quedan los últimos 14 días
#   quincenales/  la del 1 y la del 15 de cada mes; quedan un año
#   archivos/     los archivos privados: cada noche se suben solo los nuevos y nunca se borran. Sin los de
#                 Conversaciones (storage/app/private/whatsapp): se guardan solo 90 días, y el Drive los guardaría
#                 para siempre (lo eligió Franz el 28 de noviembre). Ni las fotos de las etiquetas que se toman con
#                 el celular al registrar (storage/app/private/capturas): se borran al registrar o al día siguiente
#                 (lo eligió Franz el 2 de diciembre: «solo mientras se registra»)
#   archivos-cambiados/AAAA-MM-DD/  lo que había en "archivos" antes de que un archivo cambiara
#
# Lo corre una tarea programada de Hostinger (hPanel → Avanzado → Cron Jobs), una vez por noche:
#     bash /home/<usuario>/domains/encarbox.org/sistema/scripts/hosting/respaldo-encarbox.sh
#
# Necesita, una sola vez (mira docs/funciones/respaldos.md):
#   - rclone en ~/bin/rclone, conectado al Drive con el nombre "drive-encarbox" (solo ve lo que él mismo creó);
#   - ~/.encarbox-respaldo.cnf con el usuario y la contraseña de MySQL: lo arma `php artisan respaldo:preparar`.
#
# No muestra ni guarda ninguna contraseña. Cómo le fue queda en storage/app/respaldo.json (con eso el panel le
# avisa al superusuario si falla o si pasa más de un día sin respaldo) y en ~/respaldos.log.
#
# Las variables ENCARBOX_… solo existen para las pruebas automáticas (tests/Feature/RespaldoTest.php).

set -Eeuo pipefail
umask 077
export TZ=America/La_Paz

SISTEMA="${ENCARBOX_SISTEMA:-$HOME/domains/encarbox.org/sistema}"
CREDENCIALES="${ENCARBOX_CREDENCIALES:-$HOME/.encarbox-respaldo.cnf}"
RCLONE="${ENCARBOX_RCLONE:-$HOME/bin/rclone}"
MYSQLDUMP="${ENCARBOX_MYSQLDUMP:-mysqldump}"
DESTINO="${ENCARBOX_DESTINO:-drive-encarbox:Respaldos Encarbox}"
REGISTRO="${ENCARBOX_REGISTRO:-$HOME/respaldos.log}"
HOY="${ENCARBOX_HOY:-$(date +%F)}"
ESTADO="$SISTEMA/storage/app/respaldo.json"

DIAS_DIARIOS=14
DIAS_QUINCENALES=366

AHORA=$(date +%Y-%m-%dT%H:%M:%S%:z)
PASO="empezar"

anotar() {
    printf '%s %s\n' "$(date '+%F %T')" "$1" >> "$REGISTRO"
}

# El último respaldo bueno, de la vez anterior: si este falla, el panel sigue sabiendo de cuándo es el último
ULTIMO_BUENO=$(sed -n 's/.*"ultimo_bueno":"\([^"]*\)".*/\1/p' "$ESTADO" 2>/dev/null | head -n 1 || true)

# storage/app/respaldo.json, de una vez (se escribe aparte y se reemplaza: nunca queda a medias)
guardar_estado() {
    printf '{"ok":%s,"fecha":"%s","paso":"%s","ultimo_bueno":"%s"%s}\n' "$1" "$AHORA" "$2" "$ULTIMO_BUENO" "${3:-}" > "$ESTADO.tmp"
    mv -f "$ESTADO.tmp" "$ESTADO"
}

fallo() {
    trap - ERR
    guardar_estado false "$PASO" || true
    anotar "FALLÓ al $PASO" || true
    echo "El respaldo de Encarbox falló al $PASO. Mira $REGISTRO" >&2
}

TEMPORAL=$(mktemp -d "${TMPDIR:-/tmp}/respaldo-encarbox.XXXXXX")
trap 'rm -rf "$TEMPORAL"' EXIT
trap fallo ERR

# Dos a la vez no: si la tarea anterior sigue (una noche lenta), esta no hace nada
if command -v flock > /dev/null; then
    exec 9> "$REGISTRO.candado"
    flock -n 9 || { echo "Ya hay un respaldo en marcha" >&2; exit 0; }
fi

PASO="leer la configuración"
if [ ! -r "$CREDENCIALES" ]; then
    echo "Falta $CREDENCIALES: córrelo una vez con php artisan respaldo:preparar" >&2
    false
fi
BASE=$(sed -n 's/^base=//p' "$CREDENCIALES" | head -n 1)
[ -n "$BASE" ]
if [ ! -x "$RCLONE" ]; then
    echo "Falta rclone en $RCLONE" >&2
    false
fi

PASO="copiar la base de datos"
COPIA="$TEMPORAL/encarbox-base-$HOY.sql.gz"
OPCIONES=(--single-transaction --quick --no-tablespaces --routines --triggers --hex-blob --default-character-set=utf8mb4)
# MySQL 8 con GTID escribe una línea que no se puede cargar en otro servidor; MariaDB no conoce la opción
AYUDA=$("$MYSQLDUMP" --help 2> /dev/null || true)
if [[ $AYUDA == *--set-gtid-purged* ]]; then
    OPCIONES+=(--set-gtid-purged=OFF)
fi
"$MYSQLDUMP" --defaults-extra-file="$CREDENCIALES" "${OPCIONES[@]}" "$BASE" | gzip -9 > "$COPIA"

PASO="revisar la copia de la base de datos"
# mysqldump termina con "-- Dump completed": sin esa línea, la copia quedó cortada
gzip -dc "$COPIA" | tail -n 1 | grep -q 'Dump completed'

PASO="subir la base de datos al Drive"
SUBIR=(--retries 3 --low-level-retries 10 --stats 0 -q)
"$RCLONE" mkdir "$DESTINO/diarios" -q
"$RCLONE" mkdir "$DESTINO/quincenales" -q
"$RCLONE" copy "$COPIA" "$DESTINO/diarios" "${SUBIR[@]}"
case "${HOY:8:2}" in
    01 | 15) "$RCLONE" copy "$COPIA" "$DESTINO/quincenales" "${SUBIR[@]}" ;;
esac

PASO="subir los archivos privados al Drive"
ARCHIVOS="$SISTEMA/storage/app/private"
CANTIDAD=0
if [ -d "$ARCHIVOS" ]; then
    CANTIDAD=$(find "$ARCHIVOS" -type f -not -path '*/livewire-tmp/*' -not -path "$ARCHIVOS/whatsapp/*" -not -path "$ARCHIVOS/capturas/*" | wc -l | tr -d ' ')
    "$RCLONE" copy "$ARCHIVOS" "$DESTINO/archivos" --exclude 'livewire-tmp/**' --exclude '/whatsapp/**' --exclude '/capturas/**' \
        --backup-dir "$DESTINO/archivos-cambiados/$HOY" "${SUBIR[@]}"
fi

PASO="borrar del Drive los respaldos viejos"
"$RCLONE" delete "$DESTINO/diarios" --min-age "${DIAS_DIARIOS}d" -q
"$RCLONE" delete "$DESTINO/quincenales" --min-age "${DIAS_QUINCENALES}d" -q

PASO="terminar"
TAMANO_KB=$(( $(wc -c < "$COPIA") / 1024 ))
ULTIMO_BUENO="$AHORA"
guardar_estado true "listo" ",\"base_kb\":$TAMANO_KB,\"archivos\":$CANTIDAD"
anotar "listo: base de datos $TAMANO_KB KB, $CANTIDAD archivos privados"
