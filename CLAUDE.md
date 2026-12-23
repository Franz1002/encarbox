# Encarbox

Sistema de Encarbox (Cochabamba, Bolivia), un negocio de custodia de encomiendas: el remitente deja un paquete y el destinatario lo retira en la oficina o pide que se lo lleven a domicilio. También recibe y entrega pedidos de otros negocios.

- Laravel 12 + Filament 3.3 + MySQL. Usa la API de Filament 3, no la de la versión 4.
- El sistema de verdad es el del hosting (Hostinger): `https://encarbox.org`, con el panel en `/admin`, en español. Arranca en el tema oscuro (hay claro, oscuro y el del equipo).
- Roles (Spatie): `admin` (Administrador), `cajero` (Caja) y `repartidor`. Qué puede cada uno está en `App\Support\Permisos`: una pantalla nueva pregunta `Permisos::puede(Permisos::…)`, no por el nombre del rol.
- Zona horaria `America/La_Paz`. Los montos se escriben `Bs 18` o `Bs 18.50` (`CobroDomicilio::bs`). Fechas «11 de noviembre» (`Domicilio::fechaLegible`) y horas en 24 h («14:52»).
- Lo desarrolla Franz, que además atiende en la oficina. Lo usan Franz y tres socios, todos con Android: lo que sea solo del iPhone no es prioridad.

## Dónde está el detalle

Este archivo tiene solo lo que vale para cualquier cambio. El detalle de cada función está en `docs/`:

- `docs/funciones/`: un archivo por función, con lo que decidió Franz, cómo funciona y dónde está. **Antes de tocar una función, lee su archivo.** Cuando este archivo o un documento dice «mira "Casilleros"», es `docs/funciones/casilleros.md`.
- `docs/mapa-del-codigo.md`: qué archivo hace qué.
- `docs/trampas.md`: errores que ya pasaron con Livewire, Filament, el mapa, la cámara, los guiones y las pruebas. **Antes de tocar una pantalla con Livewire o JavaScript, busca ahí** (`grep -i` con el tema).
- `docs/estado-y-pendientes.md`: lo que se hizo cada día, lo pendiente para usarlo de verdad y las mejoras anotadas.
- `docs/plan-seguridad-pruebas-y-mejoras.md`: el plan del 17 de noviembre y su «Avance».
- `docs/guia-google.md`: Search Console y la ficha de Google Maps.

Al terminar una función: se anota en «Avance» del plan, en su archivo de `docs/funciones/` (o uno nuevo, con su línea en `docs/mapa-del-codigo.md`) y en `docs/estado-y-pendientes.md` si deja algo pendiente. Aquí solo si cambia una regla de este archivo.

## Cómo trabajar con Franz

- Siempre en español, paso a paso, con instrucciones cortas y directas. Antes de un cambio grande, di en una línea qué vas a tocar.
- Antes de programar una función, las preguntas de diseño van con opciones y una marcada «(Recomendado)».
- Una función por commit, con mensaje en español: `feat: …`, `fix: …`, `docs: …`, `test: …`.
- Al terminar un cambio dile qué cambió, cómo probarlo y qué commit propones (archivos y mensaje).
- Antes de darle algo por terminado: `php artisan test` entero (`--parallel` vale), `php -l` de cada archivo PHP que tocaste y `node --check` de cada `.js`. Franz además prueba a mano, en el navegador y con WhatsApp real.
- Textos para clientes: de «usted», cortos y corteses. Textos del panel, para el personal: de «tú», claros y sin tecnicismos.
- Comentarios del código en español y explicando el porqué, como en el resto del proyecto.
- Los comandos que se le pasan a Franz son los que hay que correr, en orden, y los corre todos. Uno que es solo por si algo falla (volver atrás, deshacer) no va entre los pasos: se le da recién si hace falta. Un comando que borra algo comprueba antes lo que tiene que estar bien y, si no, no borra nada y lo dice; y borra sin `-r` (los archivos y después `rmdir`).
- Varios agentes a la vez (una revisión o una crítica con «ultracode»): solo si de verdad hace falta, como en un cambio delicado de cobros, clientes o seguridad. Lo demás, sin ellos.
- El servidor, la cola y el túnel suelen estar abiertos en ventanas de Franz. Pregunta antes de arrancar otros.
- No se vuelve a proponer la verificación en dos pasos (Franz dijo que no el 3 de diciembre).

## Ramas, PR y hosting

- Rama principal: `main`, la que usan el hosting y la PC de la oficina. La V1 quedó en `release/v1`.
- Cada función va en su propia rama, que sale de `main` (en una sesión en la nube, la rama de la sesión). Al terminarla: las pruebas, un commit y push de esa rama.
- Sin que Franz lo pida: nada de `git commit` ni `git push` fuera de la rama de la sesión, ni push directo a `main`.
- Desde el 5 de diciembre, Franz pidió que Claude una él mismo cada PR ("siempre hazlo tú"): al terminar una función, crear el PR hacia `main`, esperar la marca verde de las pruebas de GitHub y unirlo con "Squash and merge" (título "feat: …"). Franz corre después `~/actualizar-encarbox.sh` y borra la rama en GitHub (desde aquí no se puede). Nada de push directo a `main`.
- El PR va hacia `main`. Se espera la marca verde de las pruebas de GitHub y se une con «Squash and merge», con el título cambiado por el «feat: …» (GitHub propone el nombre de la rama). Después se borra la rama («Delete branch») y Franz corre `~/actualizar-encarbox.sh` en el hosting. «Squash» y «Rebase» escriben commits nuevos: nunca para unir una rama que el hosting o la oficina ya tienen bajada (para eso, «Create a merge commit»).
- Una copia que todavía siga a `feature/mapa-domicilios` (borrada de GitHub el 21 de noviembre) se pasa a `main`: `git fetch` y `git checkout -B main --track origin/main`.
- En la nube no hay `.env` de verdad, y así tiene que seguir. Para las pruebas basta `composer install` y un `.env` vacío (`touch .env`). Para levantar el sistema y mirar una pantalla: `cp .env.example .env`, `php artisan key:generate`, `touch database/database.sqlite` y `php artisan migrate`; las cuentas de prueba se crean a mano. Nunca con datos ni claves del hosting. Para mostrar algo con datos de ejemplo, la demo (mira "Demo").
- La PC de la oficina (Git Bash, en `C:\xampp\htdocs\encarbox`, XAMPP sobre Windows) es solo `git pull`. Claude Code ahí es solo para lo que necesita esa máquina, como la impresora térmica; ahí las pruebas tardan más de 3 minutos. Si `php` no aparece, `/c/xampp/php/php.exe`.
- Los documentos `claude/…` (como `claude/hosting-hostinger.md`) están en el proyecto «Sistema Encarbox» de claude.ai, no en el repositorio: si hace falta algo de ahí, pídeselo a Franz. Tienen datos del servidor y no se copian al repositorio.

## Seguridad (no negociable)

- No leas, muestres ni copies el `.env`. `.claude/settings.json` bloquea su lectura: no quites esa regla ni la rodees.
- No imprimas valores secretos de la configuración: el token de WhatsApp, la clave secreta de la app, el token de verificación, contraseñas. No van a una conversación, a una captura ni a git.
- Los nombres de las variables se ven en `config/services.php` y `config/encarbox.php` (cada `env('…')`). Para saber si una está puesta sin ver su valor: `php artisan tinker --execute="echo filled(config('services.whatsapp.token')) ? 'ok' : 'falta';"`
- Del log (`storage/logs/laravel.log`; en el hosting, uno por día: `laravel-AAAA-MM-DD.log`) lee solo lo necesario, con `tail` o `grep`.
- Nada de `migrate:fresh`, `migrate:refresh`, `db:wipe` ni borrados masivos sin que Franz lo pida. En el hosting todo es de verdad desde el 19 de noviembre: ahí no se registran paquetes de prueba.
- La PC de la oficina atiende a los clientes: solo `git pull`, nunca commits, y antes de actualizarla se respalda la base.
- Los archivos privados van en `storage/app` (disco `local`), fuera de git y de la carpeta pública, y se ven por rutas con sesión que preguntan a `Permisos`: el QR de cobro, los comprobantes, los archivos de WhatsApp (`private/whatsapp`), las fotos de las etiquetas (`private/capturas`), las de las incidencias y los logos de los vendedores (`private/vendedores`). Que sigan así.
- Los permisos se revisan en el servidor, no solo escondiendo botones: cada método Livewire que cambia algo, cada acción y cada ruta de archivos privados pregunta a `Permisos`. `PermisosPorRolTest` lo prueba.
- Las cabeceras de seguridad (`App\Http\Middleware\CabecerasSeguridad`) no se quitan: si algo nuevo choca con ellas, se ajustan ahí y en `CabecerasSeguridadTest`.
- Un cambio nuevo en cuentas, cobros o ajustes va a la bitácora: `Bitacora::anotar('ajustes', 'Cambió …', $sujeto, [Bitacora::cambio('Campo', $antes, $despues)])`, solo si de verdad cambió algo y nunca con una contraseña. El registro de accesos y la bitácora no se cambian ni se borran.
- El contador de visitas no usa cookies ni guarda la conexión (IP) ni el navegador: la política de privacidad lo promete.
- Los avisos al celular solo se mandan a los servicios de la lista (`WebPush::SERVICIOS`): la dirección la manda el navegador.
- No vuelques en la conversación celulares ni nombres de clientes más allá de lo que haga falta para el problema.
- El bloqueo de cuentas, el cierre de sesión, el registro de accesos, la bitácora y los errores del sistema: `docs/funciones/seguridad.md`.

## Comandos

```bash
php artisan serve --port=8001                        # el sistema: http://127.0.0.1:8001/admin
php artisan queue:work                               # la cola (base de datos); sin ella no salen los avisos al registrar
php artisan optimize:clear                           # después de tocar el .env o config/
php artisan migrate                                  # migraciones pendientes
php artisan test                                     # las pruebas automáticas (con su propia base, en memoria: no tocan la de verdad)
php artisan test --parallel                          # las mismas, de a varias a la vez (desde el 3 de diciembre): en la nube, 1,5 minutos en vez de 5,5
php artisan db:seed --class=DomiciliosPruebaSeeder   # 20 domicilios de prueba para el mapa
php artisan whatsapp:aviso ENB-XXXXXX                # envía el aviso de un paquete sin pasar por la cola
php artisan whatsapp:comprobante ENB-XXXXXX          # envía al remitente el comprobante de su recibo (sirve cualquier paquete del recibo)
php artisan whatsapp:prueba 591XXXXXXXX              # mensaje de prueba por la API
php artisan whatsapp:crear-plantillas               # en el hosting: crea en Meta las plantillas del aviso que falten y las manda a revisión, sin mostrar la clave (--solo-mostrar: solo las muestra)
php artisan ticket:prueba                            # prueba de la impresora térmica (en el hosting queda en espera y sale en la oficina)
php artisan ticket:recibos-prueba                    # recibos del remitente de ejemplo, de 1, 3 y 10 paquetes, inventados y sin guardar nada (también en el hosting); "4 --sin-pago": uno de 4, sin pagos
php artisan impresion:atender                        # en la PC de la oficina: imprime lo que pide el sistema del hosting
php artisan usuario:superusuario correo@…            # marca la cuenta que nadie más puede cambiar (--quitar la desmarca; sin correo, lista las cuentas)
php artisan ruta:prueba                              # prueba la distancia por calle (openrouteservice) y la clave ORS_API_KEY, sin mostrarla
php artisan etiquetas:prueba                         # prueba la lectura de etiquetas (OCR.space) y la clave OCR_SPACE_KEY, sin mostrarla; con la ruta de una foto, lee esa
bash scripts/hosting/clave-lectura.sh                # en el hosting: guarda la clave gratis de OCR.space sin mostrarla y prueba la lectura
~/actualizar-encarbox.sh                             # en el hosting, por SSH: baja lo último de GitHub, migra y optimiza; al terminar dice qué entró y si el sitio responde
php artisan sitio:revisar                            # comprueba que el sitio responde (/up); lo corre el guion de actualizar al terminar
bash ~/whatsapp-claves.sh                            # en el hosting: guarda las claves de Meta sin mostrarlas y comprueba con Meta que funcionan
cat ~/cola-encarbox.ultima                           # en el hosting: la hora de la última vuelta de la cola (si pasó más de un minuto, la tarea programada no está corriendo)
bash scripts/hosting/instalar-guiones.sh             # en el hosting, una vez: pone en la carpeta de inicio los lanzadores de esos guiones (mira "Hosting")
php artisan respaldo:preparar                        # en el hosting, una vez: el acceso a la base para el respaldo de cada noche (no muestra la contraseña)
bash scripts/hosting/respaldo-encarbox.sh            # en el hosting: el respaldo de cada noche, a mano (mira "Respaldos")
php artisan demo:reiniciar                           # solo en la demo (DEMO=true): borra todo y la deja con los datos de ejemplo (mira "Demo")
php artisan datos:vaciar-pruebas                     # ya se usó en el hosting (19 de noviembre) y no se repite: vació los datos de prueba (mira "Dejarlo listo para atender")
cloudflared tunnel --url http://127.0.0.1:8001       # túnel para que Meta llegue al webhook
```


## Reglas del negocio

- Al registrar no se cobra nada. El destinatario paga el almacenaje al retirar: la tarifa del paquete (Bs 3 por defecto, editable) por cada período de 7 días que empezó (`config('encarbox.periodo_dias')`), desde el registro o, si viaja a otra sucursal desde que se registra, desde que llega (`Package::almacenajeDesde`, nunca `created_at`; uno que ya esperaba y se manda a otra no empieza de cero: mira "Traslados"). Salvo que el remitente pague el de un paquete al dejarlo (desde el 20 de noviembre: mira "Pago del remitente").
- **Paro del transporte** (desde el 3 de diciembre, a pedido de Franz): hasta el sábado 5 de diciembre incluido, el almacenaje es una sola tarifa para todos los paquetes, aunque lleven más semanas, también el que se suma a un domicilio que se entrega hasta ese día. Desde el domingo 6 vuelve la cuenta de siempre, desde el día del registro. Lo lleva `encarbox.almacenaje_una_tarifa_hasta` (`'2026-12-05'`; null, sin tope) con `Package::periodosEntre`, que usan la entrega, «A cobrar hoy», el cobro del domicilio (`CobroDomicilio::almacenajeAl`) y el ticket de entrega. Entregar paquete lo dice («Lleva 8 días, pero por el paro se cobra una sola tarifa hasta el 5 de diciembre.») y «A cobrar hoy», «· por el paro». Las pruebas van sin el tope (`TestCase::setUp`), y `AlmacenajeParoTest` lo prueba. Pasado el paro, se puede volver a null.
- **Enviado a otro lugar** (desde el 22 de diciembre): lo que se despacha por flota a otro departamento, o a Quillacollo mientras no abra, se registra con a dónde y con quién, sin avisarle al destinatario. El recién llegado, sin costo; al que ya esperaba se le puede cobrar el almacenaje (mira "Enviado a otro lugar").
- Entrega en oficina: se verifica con el código del paquete (`ENB-XXXXXX`) y el celular del destinatario. Queda anotado quién entregó.
- A los 7 días sin recoger, el personal le escribe al destinatario desde el WhatsApp de la oficina, una sola vez y sin decirle cuánto lleva de almacenaje (desde el 18 de noviembre; mira "Paquetes sin recoger (7 días)").
- Domicilio: se paga por adelantado con QR, el domicilio y el almacenaje juntos. Desde el 21 de diciembre, como Yango: el cliente ve el precio en el mapa al pedirlo y, si confirma, el sistema le cobra solo con ese precio (mira "Cotizar el domicilio, como Yango"); lo que se pide por otro camino (por teléfono, en persona) lo arma el personal con «Enviar a domicilio» (mira "Enviar a domicilio a mano"), con el precio que le sugiere el sistema por la distancia por calle, por tramos: hasta 4 km Bs 15, de 4 a 8 km Bs 20 y de 8 a 12 km Bs 25; más lejos se coordina (mira "Precio del domicilio por la distancia por calle"). El almacenaje se suma aparte: los socios lo dicen "15 + 3". Desde el 28 de noviembre, un domicilio con el cobro enviado y sin pagar también se puede cobrar en la puerta, en efectivo o por QR (mira "Cobrar en la puerta"). Desde el 30 de noviembre, una promoción encendida baja el precio sugerido (mira "Promociones del domicilio").
- Al cliente se le dice solo el total a pagar: sin el detalle (domicilio + almacenaje), sin fecha límite y sin prometerle un día de entrega. El plazo de pago sigue siendo de 24 horas, pero es interno: sirve para ordenar el trabajo. A las 23 horas sin pago el sistema le avisa al personal.
- El día de entrega se elige al confirmar el pago, y ese es el que se le avisa al cliente. Lo normal es el siguiente día hábil, de lunes a sábado (`Domicilio::siguienteDiaHabil`); también puede ser hoy u otra fecha.
- Si el cliente no está, no hay segundo intento: el paquete vuelve a la oficina y un nuevo domicilio se paga de nuevo.
- El sistema no lee el comprobante: quien confirma el pago mira antes el banco.
- **Cada sucursal tiene su propia caja** (desde el 21 de diciembre): su libro, su «Caja ahora» y su cierre, en un solo paso. Los gastos y retiros se anotan con «Anotar salida» (administradores y caja), en negativo y con la bitácora, y no cuentan como cobros (mira "Caja ahora").
- El libro de caja (`movimientos`) y los cierres de caja no se editan ni se borran. Una corrección es un movimiento de tipo `ajuste`. La única excepción es vaciar los datos de prueba antes de empezar a atender, una sola vez y anotado en la bitácora (mira "Dejarlo listo para atender").
- Horario (desde el 28 de noviembre de 2026, a pedido de Franz; antes, lunes a viernes de 8:00 a 19:00 y sábados de 7:00 a 17:00): lunes a viernes de 9:00 a 19:00, sábados de 9:00 a 17:00 y domingos de 9:00 a 14:00. Llega solo al sitio (con el domingo), a la ficha que lee Google, a los mensajes de WhatsApp, al aviso del destinatario, al ticket (en un renglón de 48 letras) y a lo que mira si la oficina está abierta (`App\Support\Horario`: los avisos al celular y la impresora). Desde el 21 de diciembre se cambia en el panel, en Administración → Sucursales (por tramos; la frase y el texto del ticket, «Lun-Vie 9-19 · Sab 9-17 · Dom 9-14», se arman solos), y no en `config/encarbox.php`, que queda solo como respaldo; lo mismo la dirección, la ubicación y los celulares (mira "Sucursales"). Desde enero de 2027 no se atiende los domingos en ninguna sucursal: el tramo del domingo se quita el lunes 28 de diciembre. Números para consultas: 62208746 y 67547583.

## Roles y permisos

Desde el 17 de noviembre, con la tabla que confirmó Franz ese día (está en `App\Support\Permisos` y en el plan, `docs/plan-seguridad-pruebas-y-mejoras.md`). Quitar bloqueos, el registro de accesos y la bitácora son del superusuario (mira "Seguridad (no negociable)").

- **Administrador**: todo. **Caja**: registra (también con el pago del remitente) y entrega en la oficina, cobra domicilios y confirma pagos, asigna repartidor solo con el pago comprobado, ve la caja (cierre y libro), Conversaciones, y mira sin cambiar Zonas y precios, Promociones, QR de cobro, Uso de mapas y Costos. Devuelve paquetes al remitente y hace el inventario. Ve Incidencias y anota, pero no las resuelve. Usa los Casilleros ("Está lleno", "Tiene lugar", "Cambiar casillero" y las etiquetas), pero no arma el mueble ni cambia sus ajustes (`Permisos::CASILLEROS` y `ARMAR_CASILLEROS`). Usa el simulador del chat para grabar videos, registra con la cámara del celular y ayuda a registrar desde el suyo. No reparte ni ve Usuarios, el reporte de domicilios ni las visitas del sitio. Desde el 2 de diciembre ve Inicio igual que el administrador (`Permisos::VER_RESUMEN`), «Caja ahora» (`Permisos::CAJA_AHORA`), sin anotar el cambio, y los cierres de caja de todos. **Repartidor**: solo Mi ruta y sus entregas a domicilio, donde anota incidencias de sus paquetes y, desde el 28 de noviembre, cobra en la puerta lo que lleva (ve el QR de cobro); no ve Paquetes, el Mapa de domicilios, la caja, Conversaciones ni Incidencias.
- **Sucursales** (V4, desde el 21 de diciembre): cada cuenta tiene su sucursal en Usuarios. «Todas» es el administrador general (solo un administrador); caja y los repartidores siempre son de una. Un paquete puede dejarse en una y recogerse en otra: viaja en el estado `en_camino` y se recibe en Paquetes → Traslados (mira "Traslados"). Un administrador con sucursal es el de esa sucursal: hace todo lo del día a día, pero Usuarios, cambiar Sucursales y los ajustes de empresa (`CAMBIAR_AJUSTES`) son solo del general (`Permisos::SOLO_GENERAL`, `Permisos::esAdminGeneral`). En el panel, cada oficina ve solo sus paquetes: el filtro va en el modelo `Package` (`FILTRO_SUCURSAL`), así que una consulta nueva ya filtra sola; para ver todas a propósito, `Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)`, y una caché con números de paquetes lleva la sucursal en la clave. El repartidor lleva de cualquier sucursal. Cada sucursal tiene su mueble de casilleros, sus ajustes y su inventario (`Sucursales::deLaOficina`; para otra a propósito, `Sucursales::conOficina`), y el talón dice de qué sucursal es. Mira "Sucursales" y "Casilleros".
- Al repartidor se le asigna el rol en Usuarios. La migración `create_rol_repartidor` solo crea el rol: no le cambia el rol a nadie.
- Asignar un domicilio: solo a quien puede repartir (administradores y repartidores activos, `Permisos::repartidores()`). Caja asigna cuando `CobroDomicilio::pagado()` (estado `programado`, `en_ruta` o `no_estaba`, con `domicilio_pagado_at`); el administrador, siempre que esté pendiente.
- Entregar paquete: en la oficina entregan caja y el administrador. Un domicilio lo entrega quien reparte: el repartidor, solo los suyos en `programado` o `en_ruta` (`Permisos::puedeRepartir`); el administrador, cualquiera. Caja, con un domicilio delante, ve por qué no puede y, si el cliente vino a la oficina y el domicilio no está pagado, lo quita y lo entrega como de oficina. El repartidor solo encuentra sus paquetes (`EntregaPaquete::alcance()`) y no cambia el almacenaje.
- Al iniciar sesión, Filament abre el primer acceso del menú de esa persona. Por eso Inicio y Entregar paquete no van en el menú del repartidor (`shouldRegisterNavigation`): así llega a Mi ruta. Si entra a `/admin`, Inicio lo lleva a Mi ruta.
- La app del celular abre en Mi ruta (`public/manifest.json`). A caja, que no reparte, Mi ruta la lleva a Inicio en vez de mostrar 403 (`MiRuta::mountCanAuthorizeAccess`); lo que la página pida después sigue rechazado.
- Mi ruta hereda del Mapa de domicilios, con todos sus métodos. Por eso cada uno revisa su permiso: `cargar()` le da al repartidor solo lo suyo, pida lo que pida, y cobrar, confirmar pago, quitar, enviar el cobro, ubicar, asignar y "no estaba" se rechazan con "Tu rol no puede hacer eso". Lo mismo con los recojos: "Recogido" solo para quien va y el administrador; ubicar al vendedor y cambiar quién va, para administradores y caja. Y con "Anotar incidencia": el repartidor, solo en sus paquetes. Un método nuevo en `MapaDomicilios` tiene que revisar el suyo. Los botones del mapa se arman con lo que dice `datosPaquete()` (`cobrar`, `asignar`, `entregar`, `no_estaba`, `ver`…), según el rol.
- El aviso grande de mensajes de WhatsApp que no llegaron es trabajo de la oficina: al repartidor no le aparece.
- Los avisos al celular (desde el 19 de noviembre) son de quienes cobran: administradores y caja (`Permisos::COBRAR`, que lista `Permisos::quienesPueden`). Al repartidor no se le ofrecen en Mi cuenta, el servidor le rechaza activarlos (403) y, si los tenía de antes (era de caja), no le llegan.
- La campana del panel (desde el 20 de noviembre) es de administradores y caja (`AvisosPanel::puedeVer`). El repartidor no la ve, y si pregunta por ella, 403.
- La página «Impresora», su ícono de arriba y sus avisos (desde el 20 de noviembre) son de administradores y caja (`Permisos::IMPRESORA`), solo con la impresión en espera encendida.

## Hosting (lo que hay que tener presente al programar)

El detalle está en `docs/funciones/hosting.md`, los respaldos en `docs/funciones/respaldos.md` y qué hacer si el sitio no abre en `docs/funciones/si-el-sitio-no-abre.md`.

- El proyecto está en `~/domains/encarbox.org/sistema`. Se actualiza con `~/actualizar-encarbox.sh`, que baja `main`, migra, optimiza y dice qué entró y si el sitio responde. Una migración tiene que poder correr sola y sin preguntar.
- La configuración queda en caché: un `env()` fuera de `config/` devuelve vacío.
- `proc_open` está desactivado (nada que lance otro proceso; Composer con `--no-scripts`) y no hay procesos que queden corriendo: la cola la atiende una tarea programada cada minuto (`queue:work --stop-when-empty`), así que lo que va a la cola puede tardar hasta un minuto.
- Con `IMPRESION=cola` los tickets quedan en espera y los imprime la ventana de la PC de la oficina (mira "Impresora en el panel").
- Los guiones del hosting están en `scripts/hosting/`, con sus pruebas en `GuionesHostingTest`.

## Pruebas automáticas

El detalle (ayudas, trampas de las pruebas de Filament y Livewire) está en `docs/funciones/pruebas-automaticas.md`.

- `php artisan test` o `php artisan test --parallel` (en la nube, 1,5 minutos). En GitHub corren solas con cada cambio (`.github/workflows/pruebas.yml`). En el hosting no se corren.
- Usan su propia base, SQLite en memoria (`phpunit.xml` con `force="true"`): nunca la de verdad. No salen a internet (`Http::preventStrayRequests()`): lo de afuera se simula con `Http::fake`.
- Ayudas de `TestCase`: `usuario('admin'|'cajero'|'repartidor')` y `paquete($datos, $columnas)`. Las fechas, con `Carbon::setTestNow(…)`.
- Un cambio en una regla del negocio va con su prueba. Si Franz pide cambiar una regla, se cambia también la prueba que la fijaba, en el mismo commit. Una prueba que falla no se borra ni se salta para que pase un cambio.

## Librerías

Las librerías de PHP (Laravel, Filament, Livewire y las demás) están en `composer.lock`. El hosting instala esas mismas versiones con el guion de actualizar (`composer install --no-dev`): para cambiarlas basta un PR con `composer.lock` y `~/actualizar-encarbox.sh`.

- **Fallos conocidos** (desde el 3 de diciembre, a pedido de Franz): `.github/workflows/seguridad.yml` corre `composer audit --locked` con cada cambio y cada lunes a las 9:17 de Bolivia, porque un fallo nuevo puede aparecer sin que nadie suba nada. Si sale en rojo (GitHub manda un correo cuando falla la del lunes), se actualizan las librerías. Ese día había 55 avisos (en Filament, uno para saltar el permiso de una acción; en Laravel, un pedido que traba el servidor; en Livewire, uno para meter código en la página; en la librería de Excel, un archivo que traba el servidor), y `composer update` los cerró todos sin cambiar de versión grande: Laravel 12.64 → 12.75, Filament 3.3.54 → 3.3.60, Livewire 3.8.2 → 3.8.13, Guzzle 7.15 → 7.17 y PhpSpreadsheet 1.30.6 → 1.30.9.
- **Un aviso anotado como revisado** (23 de diciembre, lo aprobó Franz): `PKSA-fzw3-cjhk-3239`, de `openspout`, en `config.audit.ignore` de `composer.json`, con su motivo. Es solo ese; los demás siguen saliendo en rojo. Mientras esté, nada del sistema lee un Excel con `OpenSpout\Reader`. Anotar otro se le pregunta antes a Franz.
- **Actualizarlas**: `composer update` en la rama de una función, todas las pruebas y una mirada al panel en el navegador. Nunca un salto de versión grande sin preguntar: `maatwebsite/excel` estaba en `*` y `composer update` la llevaba a la 4 (con PhpSpreadsheet 5); desde el 3 de diciembre va en `^3.1`. En una sesión en la nube, si `composer update` se queja de «uncommitted changes» en `vendor/`, va con `COMPOSER_DISCARD_CHANGES=true` (`vendor/` no está en git).
- La verificación en dos pasos (un código del celular al entrar) se propuso el 3 de diciembre y Franz dijo que no: sería muy tedioso entrar. No se vuelve a proponer salvo que él lo pida.
