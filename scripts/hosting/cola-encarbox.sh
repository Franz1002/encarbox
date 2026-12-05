#!/bin/sh
# Atiende la cola de Encarbox: los avisos de WhatsApp al registrar, los avisos al celular y los del cobro que
# esperan su hora, y las distancias por calle. La corre cada minuto la tarea programada de Hostinger
# (hPanel → Avanzado → Cron Jobs), que llama a ~/cola-encarbox.sh: ese archivo de la carpeta de inicio es un
# lanzador que llama a este (lo pone scripts/hosting/instalar-guiones.sh).
#
# Cada vuelta atiende lo que haya y termina (--stop-when-empty), en menos de un minuto (--max-time=50): en el
# hosting no hay procesos que queden corriendo.
#
# En la carpeta de inicio deja, como siempre:
#   cola-encarbox.ultima   la hora de la última vuelta: así se comprueba que la tarea programada está corriendo
#   cola-encarbox.log      lo que dijo la cola (pasado 1 MB, queda solo lo último: no crece sin fin)
#
# Hasta el 21 de noviembre de 2026 el guion estaba solo en la carpeta de inicio del hosting. No lleva ninguna clave.
# Las variables ENCARBOX_… solo existen para las pruebas automáticas (tests/Feature/GuionesHostingTest.php).

# La carpeta del sistema es la de este archivo, dos niveles arriba (scripts/hosting)
SISTEMA=$(cd "$(dirname "$0")/../.." && pwd) || exit 1

# La carpeta de inicio queda tres niveles arriba del sistema (~/domains/encarbox.org/sistema). No se usa $HOME:
# una tarea programada puede correr sin él
CASA=${ENCARBOX_CASA:-$(cd "$SISTEMA/../../.." && pwd)}

PHP=${ENCARBOX_PHP:-/opt/alt/php83/usr/bin/php}
[ -x "$PHP" ] || PHP=/usr/bin/php

cd "$SISTEMA" || exit 1

# Deja anotada la hora de cada vuelta: así se comprueba que la tarea programada está corriendo
TZ=America/La_Paz date '+%d/%m/%Y %H:%M:%S' > "$CASA/cola-encarbox.ultima"

# El registro no crece sin fin: pasado 1 MB se queda con lo último (unos 200 KB), desde un renglón entero (el
# primero, que puede venir cortado, se descarta). Se arma aparte y se cambia de una vez. Si algo de esto falla,
# el registro queda como estaba y la cola se atiende igual
REGISTRO="$CASA/cola-encarbox.log"
if [ -f "$REGISTRO" ] && [ "$(( $(wc -c < "$REGISTRO") ))" -gt 1048576 ]; then
    tail -c 204800 "$REGISTRO" | tail -n +2 > "$REGISTRO.corto" && mv -f "$REGISTRO.corto" "$REGISTRO"
fi

# Mientras ~/actualizar-encarbox.sh trabaja, esta vuelta se salta (lo que espera sale en la próxima, al minuto): si
# arrancara justo cuando `optimize` rehace los archivos guardados, no los encontraría y anotaría un error. Una marca
# de hace más de 15 minutos es de una actualización que se cortó a la mitad: no se le hace caso
MARCA="$SISTEMA/storage/framework/actualizando-encarbox"
if [ -f "$MARCA" ] && [ -z "$(find "$MARCA" -mmin +15 2>/dev/null)" ]; then
    echo "$(TZ=America/La_Paz date '+%d/%m/%Y %H:%M:%S') Se está actualizando el sistema: esta vuelta se salta" >> "$REGISTRO"
    exit 0
fi

exec "$PHP" artisan queue:work --stop-when-empty --max-time=50 >> "$REGISTRO" 2>&1
