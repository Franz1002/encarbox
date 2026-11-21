#!/bin/bash
# Guarda en el .env del hosting los datos de WhatsApp (Meta) y comprueba con Meta que funcionan.
# Lo secreto no se ve al pegarlo ni se muestra despues. Uso: bash ~/whatsapp-claves.sh
#
# Ese archivo de la carpeta de inicio es un lanzador que llama a este: lo pone scripts/hosting/instalar-guiones.sh.
# Hasta el 21 de noviembre de 2026 el guion estaba solo ahí. No lleva ninguna clave: las pide al correrlo.
# Va como estaba en el hosting, con sus textos sin acentos; lo único que cambió es cómo encuentra la carpeta del
# sistema (por la de este archivo, dos niveles arriba). ENCARBOX_PHP solo existe para las pruebas automáticas
# (tests/Feature/GuionesHostingTest.php).
cd "$(dirname "${BASH_SOURCE[0]}")/../.." || { echo "No encuentro la carpeta del sistema."; exit 1; }
[ -f .env ] || { echo "No encuentro el archivo .env."; exit 1; }
LC_ALL=C
PHP=${ENCARBOX_PHP:-/opt/alt/php83/usr/bin/php}
[ -x "$PHP" ] || PHP=php
[ -n "$(tail -c 1 .env)" ] && echo >> .env

tiene() { grep -q "^$1=..*" .env; }
guardar() { sed -i "/^$1=/d" .env && printf '%s=%s\n' "$1" "$2" >> .env; }

# pedir NOMBRE OCULTO(si|no) FORMATO(regex) "que es" "donde se copia" "como se ve"
pedir() {
  local nombre=$1 oculto=$2 formato=$3 valor intento
  echo
  echo "== $4"
  echo "   Donde: $5"
  tiene "$nombre" && echo "   (Ya hay uno guardado: Enter sin pegar nada lo deja como esta.)"
  for intento in 1 2 3; do
    if [ "$oculto" = si ]; then
      IFS= read -r -s -p "   Pegalo aqui (no se ve) y pulsa Enter: " valor; echo
    else
      IFS= read -r -p "   Pegalo aqui y pulsa Enter: " valor
    fi
    valor=$(printf '%s' "$valor" | tr -d ' \t\r\n')
    if [ -z "$valor" ]; then
      tiene "$nombre" && echo "   Queda el que ya estaba." || echo "   Sin dato: queda pendiente."
      return
    fi
    if [[ $valor =~ $formato ]]; then
      guardar "$nombre" "$valor" && echo "   Guardado (${#valor} caracteres)."
      return
    fi
    echo "   Eso no parece: llegaron ${#valor} caracteres y se esperaba $6. Copialo de nuevo."
  done
  echo "   Lo dejamos pendiente."
}

echo "Datos de WhatsApp para Encarbox. Son 4, uno por uno."
pedir WHATSAPP_PHONE_NUMBER_ID no '^[0-9]{8,22}$' "1 de 4: identificador del numero de telefono" \
  "en la app de Meta, WhatsApp > Configuracion de la API, debajo del numero elegido en 'De'" "solo numeros"
pedir WHATSAPP_WABA_ID no '^[0-9]{8,22}$' "2 de 4: identificador de la cuenta de WhatsApp Business" \
  "en esa misma pantalla, al lado del anterior" "solo numeros"
pedir WHATSAPP_APP_SECRET si '^[0-9a-f]{32}$' "3 de 4: clave secreta de la app" \
  "en la app de Meta, Configuracion de la app > Basica > Clave secreta de la app (Restablecer y despues Mostrar)" "32 letras y numeros"
pedir WHATSAPP_TOKEN si '^EAA[A-Za-z0-9]{60,}$' "4 de 4: token del usuario del sistema" \
  "en la configuracion del negocio de Meta, Usuarios del sistema > encarbox-api > Generar token" "un texto largo que empieza con EAA"

echo
faltan=0
for n in WHATSAPP_PHONE_NUMBER_ID WHATSAPP_WABA_ID WHATSAPP_APP_SECRET WHATSAPP_TOKEN; do
  if tiene "$n"; then echo "$n: puesto"; else echo "$n: FALTA"; faltan=1; fi
done
chmod 600 .env
if [ "$faltan" = 1 ]; then
  echo "Falta algun dato: WhatsApp sigue apagado. Corre este guion otra vez cuando lo tengas."
  exit 1
fi

guardar WHATSAPP_API_ENABLED true
"$PHP" artisan optimize > /dev/null 2>&1 || { echo "No se pudo guardar la configuracion (php artisan optimize)."; exit 1; }
echo "Configuracion guardada. Preguntando a Meta..."
"$PHP" <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$c = config('services.whatsapp');
$base = (getenv('GRAPH_PRUEBA') ?: 'https://graph.facebook.com') . '/' . $c['version'] . '/';
$pedir = fn (string $que, array $campos) => Illuminate\Support\Facades\Http::withToken($c['token'])->acceptJson()->timeout(25)->get($base . $que, $campos);
try {
$n = $pedir($c['phone_number_id'], ['fields' => 'display_phone_number,verified_name,quality_rating']);
if ($n->failed()) { echo 'Meta no acepto el token o el identificador del numero: ', $n->json('error.message') ?? $n->status(), PHP_EOL; exit(1); }
echo 'Numero: ', $n->json('display_phone_number'), ' (', $n->json('verified_name'), ')', PHP_EOL;
$p = $pedir($c['waba_id'] . '/message_templates', ['fields' => 'name,status,language', 'limit' => 200]);
if ($p->failed()) { echo 'Meta no dejo leer las plantillas de la cuenta: ', $p->json('error.message') ?? $p->status(), PHP_EOL; exit(1); }
$estado = [];
foreach ($p->json('data') ?? [] as $x) { $estado[$x['name']] = $x['status'] . ' [' . $x['language'] . ']'; }
$mal = 0;
foreach (['aviso_con_pdf', 'aviso_solo_texto', 'comprobante_remitente'] as $k) {
    $nombre = config('encarbox.whatsapp_plantillas.' . $k);
    echo 'Plantilla ', $nombre, ': ', $estado[$nombre] ?? 'NO ESTA en esta cuenta', PHP_EOL;
    if ($k !== 'comprobante_remitente' && ! str_starts_with($estado[$nombre] ?? '', 'APPROVED')) { $mal = 1; }
}
$s = $pedir($c['waba_id'] . '/subscribed_apps', []);
echo 'La app recibe los mensajes de esta cuenta: ', $s->successful() && count($s->json('data') ?? []) > 0 ? 'si' : 'TODAVIA NO', PHP_EOL;
} catch (Throwable $e) {
    echo 'No se pudo preguntar a Meta: ', substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 150), PHP_EOL;
    exit(1);
}
echo $mal ? 'OJO: falta aprobar alguna plantilla del aviso en esta cuenta.' : 'Todo en orden: WhatsApp quedo encendido.', PHP_EOL;
exit($mal);
PHP
