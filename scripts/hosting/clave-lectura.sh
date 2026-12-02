#!/bin/bash
# Guarda en el .env del hosting la clave gratis de OCR.space, que lee las etiquetas que se fotografian con el celular en
# Registrar paquete (App\Services\LecturaEtiquetas, 2 de diciembre de 2026), y prueba que funciona con una etiqueta de
# ejemplo. La clave no se ve al pegarla ni se muestra despues: solo dice cuantos caracteres llegaron.
# Uso, por SSH:  bash ~/domains/encarbox.org/sistema/scripts/hosting/clave-lectura.sh
#
# La clave llega al correo al registrarse gratis en ocr.space/ocrapi/freekey (25.000 fotos al mes, sin tarjeta).
# Encuentra el sistema por la carpeta de este archivo (dos niveles arriba), como los demas guiones del hosting. Los textos
# van sin acentos, como los de whatsapp-claves.sh. ENCARBOX_PHP solo existe para las pruebas automaticas
# (tests/Feature/GuionesHostingTest.php).
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || { echo "No encuentro la carpeta del sistema."; exit 1; }
[ -f .env ] || { echo "No encuentro el archivo .env."; exit 1; }
LC_ALL=C
PHP=${ENCARBOX_PHP:-/opt/alt/php83/usr/bin/php}
[ -x "$PHP" ] || PHP=php
[ -n "$(tail -c 1 .env)" ] && echo >> .env

tiene() { grep -q "^$1=..*" .env; }
guardar() { sed -i "/^$1=/d" .env && printf '%s=%s\n' "$1" "$2" >> .env; }

echo "Clave de OCR.space para leer las etiquetas con la camara del celular."
echo "   Donde: en el correo que llega al registrarse gratis en ocr.space/ocrapi/freekey"
tiene OCR_SPACE_KEY && echo "   (Ya hay una guardada: Enter sin pegar nada la deja como esta.)"

lista=no
for intento in 1 2 3; do
  IFS= read -r -s -p "   Pegala aqui (no se ve) y pulsa Enter: " valor; echo
  valor=$(printf '%s' "$valor" | tr -d ' \t\r\n')
  if [ -z "$valor" ]; then
    if tiene OCR_SPACE_KEY; then echo "   Queda la que ya estaba."; lista=si; fi
    break
  fi
  if [[ $valor =~ ^[A-Za-z0-9]{8,40}$ ]]; then
    guardar OCR_SPACE_KEY "$valor" && echo "   Guardada (${#valor} caracteres)."
    lista=si
    break
  fi
  echo "   Eso no parece: llegaron ${#valor} caracteres y se esperaba una clave de letras y numeros. Copiala de nuevo."
done

chmod 600 .env
if [ "$lista" != si ]; then
  echo "Sin clave: la lectura sigue apagada (las fotos llegan igual a la PC). Corre este guion otra vez cuando la tengas."
  exit 1
fi

"$PHP" artisan optimize > /dev/null 2>&1 || { echo "No se pudo guardar la configuracion (php artisan optimize)."; exit 1; }
echo "Configuracion guardada. Probando la lectura con una etiqueta de ejemplo..."
"$PHP" artisan etiquetas:prueba
