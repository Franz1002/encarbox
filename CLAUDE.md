# Encarbox

Sistema de Encarbox (Cochabamba, Bolivia), un negocio de custodia de encomiendas: el remitente deja un paquete y el destinatario lo retira en la oficina o pide que se lo lleven a domicilio. También recibe y entrega pedidos de otros negocios.

- Laravel 12 + Filament 3.3 + MySQL, en XAMPP sobre Windows. La terminal es Git Bash. Usa la API de Filament 3, no la de la versión 4.
- Desde el 13 de noviembre de 2026 el sistema de verdad es el del hosting (Hostinger): `https://encarbox.org`, con el panel en `/admin`. Mira "Hosting".
- Panel en `/admin`, en español. Tiene tres temas (claro, oscuro y el del equipo) y arranca en oscuro. Roles (Spatie): `admin` y `cajero`; se pregunta con `auth()->user()?->hasRole('admin')`.
- Zona horaria `America/La_Paz`. Los montos se escriben `Bs 18` o `Bs 18.50` (`CobroDomicilio::bs`).
- Lo desarrolla Franz, que además atiende en la oficina. Lo usan cuatro personas: Franz y tres socios.

## Cómo trabajar con Franz

- Siempre en español, paso a paso, con instrucciones cortas y directas. Antes de un cambio grande, di en una línea qué vas a tocar.
- Una función por commit, con mensaje en español: `feat: …`, `fix: …`, `docs: …`.
- No hagas `git commit` ni `git push`, ni cambies o unas ramas, sin que Franz lo pida. Al terminar un cambio dile qué cambió, cómo probarlo y qué commit propones (archivos y mensaje).
- Franz prueba a mano, en el navegador y con WhatsApp real. No hay pruebas automáticas de estos flujos. Antes de darle algo por terminado pasa `php -l` por cada archivo PHP que tocaste y `node --check` por cada `.js`.
- El servidor, la cola y el túnel suelen estar abiertos en ventanas de Franz. Pregunta antes de arrancar otros.
- Rama de trabajo: `feature/mapa-domicilios` (la V2). Es la que usan el hosting y la PC de la oficina desde el 13 de noviembre de 2026. La V1 quedó en `release/v1` y en `main`.
- Textos para clientes: de "usted", cortos y corteses. Textos del panel, para el personal: de "tú", claros y sin tecnicismos.
- Fechas escritas "11 de noviembre" (`App\Support\Domicilio::fechaLegible`) y horas en 24 h ("14:52").
- Comentarios del código en español y explicando el porqué, como en el resto del proyecto.

## Seguridad (no negociable)

- No leas, muestres ni copies el `.env`. `.claude/settings.json` bloquea su lectura: no quites esa regla ni la rodees.
- No imprimas valores secretos de la configuración: el token de WhatsApp, la clave secreta de la app, el token de verificación, contraseñas. No van a una conversación, a una captura ni a git.
- Los nombres de las variables se ven en `config/services.php` y `config/encarbox.php` (cada `env('…')`). Para saber si una está puesta sin ver su valor: `php artisan tinker --execute="echo filled(config('services.whatsapp.token')) ? 'ok' : 'falta';"`
- Del log (`storage/logs/laravel.log`) lee solo lo necesario, con `tail` o `grep`.
- La base de la laptop tiene los paquetes de prueba de Franz. Nada de `migrate:fresh`, `migrate:refresh`, `db:wipe` ni borrados masivos sin que lo pida.
- La PC de la oficina es la que atiende a los clientes: ahí solo se hace `git pull`, nunca commits, y antes de actualizarla se respalda la base de datos.
- El QR de cobro y los comprobantes de pago se guardan en `storage/app` (disco `local`), fuera de git y de la carpeta pública. Que sigan así.
- No vuelques en la conversación celulares ni nombres de clientes más allá de lo que haga falta para el problema.

## Comandos

```bash
php artisan serve --port=8001                        # el sistema: http://127.0.0.1:8001/admin
php artisan queue:work                               # la cola (base de datos); sin ella no salen los avisos al registrar
php artisan optimize:clear                           # después de tocar el .env o config/
php artisan migrate                                  # migraciones pendientes
php artisan db:seed --class=DomiciliosPruebaSeeder   # 20 domicilios de prueba para el mapa
php artisan whatsapp:aviso ENB-XXXXXX                # envía el aviso de un paquete sin pasar por la cola
php artisan whatsapp:comprobante ENB-XXXXXX          # envía al remitente el comprobante de su recibo (sirve cualquier paquete del recibo)
php artisan whatsapp:prueba 591XXXXXXXX              # mensaje de prueba por la API
php artisan ticket:prueba                            # prueba de la impresora térmica (en el hosting queda en espera y sale en la oficina)
php artisan impresion:atender                        # en la PC de la oficina: imprime lo que pide el sistema del hosting
php artisan usuario:superusuario correo@…            # marca la cuenta que nadie más puede cambiar (--quitar la desmarca; sin correo, lista las cuentas)
php artisan ruta:prueba                              # prueba la distancia por calle (openrouteservice) y la clave ORS_API_KEY, sin mostrarla
~/actualizar-encarbox.sh                             # en el hosting, por SSH: baja lo último de GitHub, migra y optimiza
cloudflared tunnel --url http://127.0.0.1:8001       # túnel para que Meta llegue al webhook
```

Si `php` no aparece en la terminal de la sesión, prueba con `/c/xampp/php/php.exe`.

## Reglas del negocio

- Al registrar no se cobra nada. El destinatario paga el almacenaje al retirar: la tarifa del paquete (Bs 3 por defecto, editable) por cada período de 7 días que empezó (`config('encarbox.periodo_dias')`).
- Entrega en oficina: se verifica con el código del paquete (`ENB-XXXXXX`) y el celular del destinatario. Queda anotado quién entregó.
- Domicilio: se paga por adelantado con QR, el domicilio y el almacenaje juntos. El monto lo fija el personal; el sistema le sugiere uno por la distancia por calle (mira "Precio del domicilio por la distancia por calle"). En la puerta no se cobra.
- Al cliente se le dice solo el total a pagar: sin el detalle (domicilio + almacenaje), sin fecha límite y sin prometerle un día de entrega. El plazo de pago sigue siendo de 24 horas, pero es interno: sirve para ordenar el trabajo. A las 23 horas sin pago el sistema le avisa al personal.
- El día de entrega se elige al confirmar el pago, y ese es el que se le avisa al cliente. Lo normal es el siguiente día hábil, de lunes a sábado (`Domicilio::siguienteDiaHabil`); también puede ser hoy u otra fecha.
- Si el cliente no está, no hay segundo intento: el paquete vuelve a la oficina y un nuevo domicilio se paga de nuevo.
- El sistema no lee el comprobante: quien confirma el pago mira antes el banco.
- El libro de caja (`movimientos`) y los cierres de caja no se editan ni se borran. Una corrección es un movimiento de tipo `ajuste`.
- Horario (desde el 16 de noviembre de 2026): lunes a viernes de 8:00 a 19:00 y sábados de 7:00 a 17:00. Está en `config/encarbox.php`: `negocio.horario` (corto, para el ticket y los PDF) y `sitio.horario` y `sitio.horarios` (el sitio y el WhatsApp de "Retiro en oficina"). Números para consultas: 62208746 y 67547583.

## Dónde está cada cosa

- `app/Models/Package.php`: el paquete. `estado` es `pendiente`, `entregado` o `abandonado`; lo del domicilio va en las columnas `domicilio_*`.
- `app/Filament/Resources/PackageResource.php` y `PackageResource/Pages/CreatePackage.php`: registro (varios paquetes por recibo; `lote` = `R-00123`), impresión y aviso por WhatsApp.
- `app/Support/VistaPaquetes.php`: las secciones de la lista de paquetes (Todos, Retiro en oficina, A domicilio, En ruta y Entregados). Son los submenús de "Paquetes": cada una es una página de `PackageResource/Pages/` que hereda de `ListPackages`, y su tabla sale de `PackageResource::tabla()`. En el celular esa misma lista se muestra como tarjetas: mira "La app en el celular".
- `app/Filament/Pages/EntregaPaquete.php`: entrega en oficina o a domicilio, y su cobro. En un domicilio guarda también dónde se entregó (mira "Ubicación en vivo").
- `app/Filament/Pages/MapaDomicilios.php`, con `resources/views/filament/pages/mapa-domicilios.blade.php`, `public/js/mapa-domicilios.js` y `public/css/mapa-domicilios.css`: el mapa del día. Cobrar, enviar el cobro, confirmar el pago, asignar repartidor.
- `app/Filament/Pages/MiRuta.php` (hereda del mapa) y `public/js/mi-ruta.js`: vista del repartidor en el celular. Abre en hoy. Con el botón "Mañana" (dice cuántas entregas pagadas tiene) o el campo de fecha mira otro día, solo para prepararse y sacar su lista para firmar: salir a ruta, entregar y "no estaba" son solo de hoy. La casilla "Ver ruta sugerida" quita del mapa la línea que une las paradas, para quien prefiere armar su propio recorrido; los números de las paradas quedan. En Mi ruta se recuerda en el celular (`localStorage`, `encarbox-ver-ruta`); el Mapa de domicilios tiene la misma casilla, sin recordarla, como sus otras casillas.
- `app/Services/UbicacionEnVivo.php`, `app/Models/PosicionRepartidor.php` (tabla `posiciones_repartidor`), `app/Http/Controllers/UbicacionController.php` y `public/js/ubicacion-en-vivo.js`: la ubicación en vivo de quien está en ruta. `app/Support/LugarDeEntrega.php`: dónde se entregó cada domicilio. Mira "Ubicación en vivo".
- `app/Filament/Pages/ZonasDomicilio.php` y `app/Services/TarifaDomicilio.php`: la tarifa del domicilio (base + por km por calle) y el precio sugerido. `app/Services/RutaPorCalle.php` (tabla `distancias_calle`) y `app/Jobs/CalcularRutaCalle.php`: la distancia por calle con openrouteservice. Mira "Precio del domicilio por la distancia por calle".
- `app/Filament/Pages/QrDeCobro.php` y `app/Services/QrCobro.php`: subir y reemplazar el QR de cobro.
- `app/Services/CobroDomicilio.php`: reglas del cobro, textos para el cliente y movimientos de caja.
- `app/Services/ComprobantePago.php`: el comprobante de pago que envía el cliente.
- `app/Services/ComprobanteRemitente.php` y `resources/views/pdf/comprobante-remitente.blade.php`: el comprobante del remitente, un PDF por recibo con el destinatario, el celular y el código de cada paquete. Se abre desde la lista de paquetes ("Ver comprobante") y se envía por WhatsApp. Como lo recibe el cliente, lleva el logo (`public/img/logo-documentos.png`) y los colores de la marca, igual que el sitio web.
- `resources/views/pdf/ticket.blade.php`: el ticket de un paquete para su destinatario (va con el aviso de WhatsApp y se abre con "Ver ticket"). Mismo logo y colores. Cambiar el diseño de estos PDF no toca las plantillas de Meta: el PDF que se sube al crear una plantilla es solo un ejemplo.
- `app/Services/ListaEntregas.php`, `app/Http/Controllers/ListaEntregasController.php` y `resources/views/pdf/lista-entregas.blade.php`: la lista de entregas a domicilio de un día, en PDF (hoja carta acostada), para imprimir y que quien recibe anote su nombre y su carnet y firme. Se abre con "Lista para firmar" en el Mapa de domicilios (con el día y el repartidor del filtro) y en Mi ruta (con el día que se está mirando). Sale una lista por repartidor, con los paquetes ya pagados ("Por entregar" y "En ruta") en el orden de la ruta. Cada paquete va con el número de su adhesivo (`#0457`) y no con su código de retiro, porque la hoja pasa por las manos de todos los clientes de la ruta. Solo lee datos.
- `app/Support/EstadoDomicilio.php`: estados del domicilio, con etiqueta y color. `app/Support/Ruta.php`: orden de las paradas.
- El módulo **WhatsApp** del panel (grupo "WhatsApp" del menú, estilos en `public/css/whatsapp-panel.css`):
  - `app/Filament/Pages/Conversaciones.php` y `App\Services\WhatsApp\Conversaciones`: las conversaciones del número, como WhatsApp Web (admin y cajero). Lee `whatsapp_mensajes`, se actualiza cada 10 segundos y deja responder con texto solo dentro de las 24 horas desde el último mensaje del cliente (gratis). Lo escrito en el panel lleva `enviado_por`. Abrir una conversación la marca como leída para todos (`whatsapp_vistos`); el número del menú cuenta las que tienen textos sin leer (los botones y ubicaciones no cuentan: los atiende el sistema).
  - `app/Filament/Pages/CostosWhatsapp.php` y `App\Services\WhatsApp\CostosWhatsapp`: "Costos y límite" (solo admin). El gasto del mes sale de Meta (`CloudApi::costosDeMeta`, campo `pricing_analytics`) cuando ya tiene al menos lo que el sistema vio entregarse; si no, lo calcula el sistema con `whatsapp_mensajes.cobrado` (lo avisa Meta en el webhook de estados, `pricing.billable`) y `encarbox.whatsapp_tarifas`. También el límite diario de personas (`whatsapp_business_manager_messaging_limit`), el estado del número y de las plantillas, los fallidos de 7 días y el tipo de cambio (`Ajuste` `whatsapp.tipo_cambio`). Lo de Meta se guarda 10 minutos en caché; "Actualizar" lo borra. Si Meta no responde, la pantalla sigue con lo del sistema.
- `app/Services/WhatsApp/`: `CloudApi` (llamadas a Meta), `AvisosWhatsapp` (plantillas: el aviso al destinatario y el comprobante del remitente), `CobroWhatsapp` (cobro y pago confirmado) y `ProcesadorWebhook` (todo lo que llega).
- `app/Http/Controllers/WhatsappWebhookController.php`: `GET` y `POST /webhook/whatsapp`.
- `app/Models/Movimiento.php`, `app/Models/CierreCaja.php`, `app/Services/InformeCaja.php` y `app/Exports/`: libro de caja, cierre e informe para el contador.
- `app/Services/TicketTermico.php`: tickets y talones en la térmica de 80 mm (impresora compartida de Windows).
- `app/Services/ColaImpresion.php`, `app/Models/Impresion.php`, `app/Http/Controllers/ImpresionController.php` (`routes/api.php`) y `app/Console/Commands/ImpresionAtender.php`: impresión con el sistema en el hosting. El hosting arma el ticket y lo deja en espera; la PC de la oficina lo pide y lo imprime. Mira "Hosting".
- `app/Models/Ajuste.php`: ajustes clave-valor con caché (`Ajuste::obtener`, `Ajuste::guardar`).
- `config/encarbox.php`: datos del negocio, oficina, plantillas e interruptores. `config/services.php`, clave `whatsapp`: credenciales.
- `public/js/mapa-encarbox.js`, `public/mapa/cochabamba.json` y `public/vendor/leaflet/`: mapa propio con datos de OpenStreetMap, sin servicio externo.
- **Mapa de Mapbox**, desde el 16 de noviembre, opcional: con `MAPBOX_TOKEN` en el `.env` (clave pública `pk.…`; la cuenta `encarboxcbba` se creó sin tarjeta, así que usa el token público predeterminado, de "uso limitado" y sin restricción de dirección: no puede generar una factura), el Mapa de domicilios, Mi ruta y Zonas y precios dibujan un mapa de Mapbox debajo de todo lo demás (marcadores, ruta, zonas, repartidores). Lo hace `mapa-encarbox.js` con `public/vendor/mapbox/` (Mapbox GL JS 2.15 y `leaflet-mapbox-gl`), que se cargan solo si hace falta; la configuración llega en `window.EncarboxMapbox` (`PwaServiceProvider`).
  - **Tipos de mapa.** El botón de capas (arriba a la derecha) abre "Calles", "Oscuro", "Satélite" y "Simple" (el mapa propio). Los estilos están en `config/services.php` (`mapbox.estilos`). Lo que se elige se recuerda en ese navegador (`localStorage`, `encarbox-mapa-base`); quien no eligió sigue al tema del panel (claro → calles, oscuro → oscuro). Cambiar entre estilos de Mapbox usa el mismo mapa (`setStyle`) y no cuenta como otra carga; "Simple" lo destruye, y volver de ahí crea uno nuevo, que sí cuenta.
  - **Nunca sin mapa.** El mapa propio queda a la vista hasta que Mapbox termina de cargar (su capa va oculta mientras tanto) y vuelve solo, con un aviso sobre el mapa, si Mapbox tarda más de 30 segundos, falla antes de cargar o rechaza la clave o un límite después (errores 401, 403 y 429; un 404 suelto se ignora). Tras un rechazo, ese navegador no lo intenta solo durante 30 minutos (`encarbox-mapbox-pausa`), para no fallar y avisar en cada pantalla; elegir un tipo en el menú lo intenta igual, y si carga bien la pausa se levanta.
  - El menú se abre hacia la izquierda en una fila (de a dos en celulares angostos): en Mi ruta a pantalla completa, arriba está la barra de salir y abajo la hoja de la parada. La marca de Mapbox, obligatoria, la dibuja su biblioteca dentro de su lienzo, que queda fuera de la vista: `mostrarMarca()` la pasa a un control de Leaflet encima de la atribución.
- **Giro del mapa**, desde el 16 de noviembre (lo pidió Franz al ver Mapbox): el mapa del Mapa de domicilios, Mi ruta y Zonas y precios se puede girar. En el celular, con dos dedos; en la computadora, con Shift + la rueda o arrastrando con el botón derecho (gira alrededor del centro, siguiendo al puntero). Mientras está girado aparece una brújula debajo del botón de capas: marca el norte y con un toque lo endereza. A menos de 8° del norte se endereza solo al soltar. El giro no se recuerda: cada pantalla abre con el norte arriba.
  - Lo hace el complemento `leaflet-rotate` 0.2.8 (`public/vendor/leaflet-rotate/`, copiado tal cual de npm; licencia GPL-3.0, cuyo texto va al lado: el uso interno no pide nada más, pero si algún día el sistema se entrega o se vende a terceros hay que revisarla antes). Cambia por dentro cómo dibuja Leaflet, por eso tiene su interruptor en "Uso de mapas" (`Ajuste` `mapa.giro`, `UsoMapas::giroActivo()`): apagado, las tres pantallas ni lo cargan y `mapa-encarbox.js` queda como antes (`GIRA` es falso). La versión 0.6.2 (noviembre de 2026) no sirve: rompe la creación del mapa con "Set map center and zoom first".
  - Los paneles propios van dentro de los del complemento: `base`, `limites` y `zonas` en el que gira; `etiquetas` y `marcas` en el que no, así los textos y las marcas quedan derechos (el complemento los reubica en cada paso). Los nombres de calles toman el ángulo de su calle más el giro, sin quedar de cabeza (`anguloDe`, `girarEtiquetas`).
  - Mapbox no se gira como una imagen: su panel queda fuera del que gira y `capaMapbox()` usa una subclase de `L.MapboxGL` que le pasa el giro a Mapbox (`transform.bearing`, con el signo al revés), coloca su caja sin contar el giro y rehace el acercamiento animado, que en `leaflet-mapbox-gl` supone el norte arriba. Girar no suma cargas.
  - Del complemento se usa solo el giro con dos dedos, con un umbral propio de 12° (`UMBRAL_DEDOS`): sin él, cada acercamiento con los dedos apenas torcidos dejaría el mapa girado. Su Shift + rueda no gira en Chrome de Windows (ahí la rueda con Shift llega como movimiento horizontal) y su brújula cambia de modo con cada toque: esas dos cosas, y el botón derecho, son de `mapa-encarbox.js` (bloque "giro del mapa"). Con el botón derecho, un clic que se mueve menos de 5 píxeles no gira, y a menos de 30 píxeles del centro (`CERCA_DEL_CENTRO`) el giro espera: ahí un píxel cambia el ángulo de golpe y el mapa daría un latigazo.
  - Los lienzos de calles y de límites no se redibujan en cada paso del giro (el mapa propio tiene decenas de miles de calles: redibujando en cada paso, el giro iba a unos 8 cuadros por segundo en una computadora rápida y a 2 con el procesador frenado a la cuarta parte): giran con su panel y se redibujan cuando el giro se queda quieto (`calmarAlGirar`), como hace Leaflet al arrastrar. En una pantalla alargada pueden verse esquinas vacías un instante.
- `app/Services/UsoMapas.php` (tabla `uso_servicios`) y `app/Filament/Pages/UsoMapas.php` ("Uso de mapas", solo admin): cuentan por día las cargas de Mapbox (la página avisa a `POST /admin/mapa/carga` al crear el mapa de Mapbox, que es cuando Mapbox la cuenta) y las consultas de rutas por calle (`RutaPorCalle::pedir`). Mapbox regala 50.000 cargas al mes: a las 45.000 (`CORTE_MAPBOX`) el sistema deja de usarlo hasta el mes siguiente. El panel tiene el interruptor para apagarlo (`Ajuste` `mapbox.encendido`) y, aparte, el del giro del mapa (`mapa.giro`), con la explicación de cómo se gira.
- `resources/views/publico/`: sitio web público, de varias páginas desde el 16 de noviembre: inicio, `/servicios`, `/vendedores`, `/como-funciona` (con las preguntas frecuentes), `/tarifas` y `/como-llegar`, más términos y privacidad. Son `Route::view`, sin datos de clientes. Los estilos base están en `public/css/sitio.css` y lo de las páginas nuevas en `public/css/sitio-paginas.css` y `public/js/sitio-paginas.js`. Los precios salen de `config('encarbox.sitio')`: `tarifas` (Bs 3, 5 y 7 por tamaño), `domicilio_desde_bs` (18) y `recojo_gratis_desde` (10 pedidos). El recorrido animado de un paquete es `parciales/recorrido.blade.php` (teléfono con el WhatsApp, ticket y mapa; avanza con `data-desde`). El video de cómo llegar está en `public/video/` (ya comprimido a 720 px) y se carga recién al tocarlo (`parciales/video.blade.php`).
- `app/Providers/PwaServiceProvider.php`, `resources/views/pwa/`, `app/Support/BarraMovil.php`, `public/css/app-movil.css`, `public/js/app-movil.js`, `public/manifest.json` y `public/sw.js`: el panel como app en el celular. Mira "La app en el celular".
- `app/Support/Pantalla.php` y `resources/views/filament/tables/tarjeta-paquete.blade.php`: la lista de Paquetes como tarjetas en el celular.
- `app/Filament/Pages/Auth/MiCuenta.php`: "Mi cuenta" (`/admin/mi-cuenta`), donde cada persona cambia su contraseña.
- `app/Filament/Resources/UserResource.php`: Usuarios, solo para el administrador. Las cuentas no se borran, se desactivan. En el celular la lista es de tarjetas, como Paquetes (`ListUsers::comoTarjetas`, `resources/views/filament/tables/tarjeta-usuario.blade.php`).
- **Superusuario** (`users.superusuario`, pedido de Franz el 14 de noviembre para su cuenta "Administrador"): solo él cambia su cuenta. Ningún otro usuario, ni otro administrador, puede editarla (su contraseña, su correo, su rol), desactivarla ni borrarla: en Usuarios no tiene "Editar" ni "Desactivar" para los demás, su página de edición les da 403 (`UserResource::canEdit`) y el modelo rechaza cualquier cambio que no haga él (`User::booted()`). La marca no se pone ni se quita desde el panel, solo en el servidor: `php artisan usuario:superusuario correo` (`--quitar` la saca).

## Domicilio: estados y cobro por QR

Estados en `packages.domicilio_estado`: `esperando_ubicacion` → `esperando_referencia` (los pone el webhook mientras el cliente pide el domicilio) → `solicitado` (Por cobrar) → `esperando_pago` → `programado` (Por entregar) → `en_ruta` → paquete `entregado`. Aparte: `vencido` (24 horas sin pago) y `no_estaba`.

- "Pago por confirmar" (`por_confirmar`) no se guarda: es un `esperando_pago` o `vencido` con `domicilio_comprobante_at` puesto. Para mostrar usa `EstadoDomicilio::enMapa()`; para decidir, `EstadoDomicilio::de()`.
- Recorrido: el cliente toca "Quiero domicilio" en el aviso, comparte su ubicación y escribe una referencia. El personal pulsa **Cobrar** en el mapa y el sistema le envía el QR con el total a pagar. El cliente responde con la foto o el PDF del comprobante. El personal pulsa **Confirmar pago** y elige el día de entrega ("Mañana, sábado 14", "Hoy, viernes 13" u "Otra fecha"): entra al libro de caja con método `qr` y al cliente le llega ese día.
- Los textos que recibe el cliente están en `CobroDomicilio` (`mensaje`, `mensajePagoConfirmado`, `diaDeEntrega`) y en `ProcesadorWebhook`. `CobroDomicilio::texto()` y `detalle()` son para el personal: ahí sí va el detalle del monto y cuándo vence.
- Cobros sin pagar: `CobroDomicilio::alerta()` devuelve `por_vencer` (23 horas o más sin pago, `HORAS_PARA_AVISAR`) o `vencido`; si el cliente ya mandó su comprobante no hay aviso. Se ve en tres lugares: un número al lado de "Mapa de domicilios" en el menú (`cuantosEnAlerta()`, se calcula al cargar cada página), el aviso "Cobros sin pagar" arriba del mapa y la línea del cobro destacada en la ficha. Un vencido sigue en aviso hasta que se resuelve: volver a cobrar, confirmar un pago que llegó tarde o quitar el domicilio.
- Los cobros se vencen al cargar el mapa (`CobroDomicilio::vencer()`). Todavía no hay tarea programada.
- Si el cliente vuelve a tocar "Quiero domicilio", un domicilio cobrado, pagado o entregado no se reinicia (`ProcesadorWebhook::domicilioEnMarcha`). Con `vencido` o `no_estaba` vuelve a `solicitado`.

## Precio del domicilio por la distancia por calle

Desde el 14 de noviembre el precio sugerido sale del recorrido por las calles desde la oficina, como en una app de viajes (Yango), y no de anillos en línea recta. Lo pidió Franz; eligió openrouteservice, la tarifa base + por km y que el precio solo se le sugiera al personal.

- **Tarifa** (`TarifaDomicilio`, en Domicilios > Zonas y precios): base + km por calle × precio por km, al boliviano más cercano y nunca menos que el mínimo. Más lejos que la cobertura (en km por calle) no hay precio: "a coordinar" o "sin cobertura". Se guarda en el ajuste `domicilio.zonas`. Una tarifa guardada con los anillos de antes se muestra convertida (`desdeAnillos()`: mínimo = primer anillo, cobertura = último anillo por el factor, base y por km = la recta entre los dos) hasta que la guarden; la página lo avisa.
- **Distancia por calle** (`RutaPorCalle`): la pide a openrouteservice (`POST https://api.heigit.org/openrouteservice/v2/directions/driving-car`, coordenadas en orden longitud, latitud; clave en el encabezado `Authorization`; la dirección vieja, `api.openrouteservice.org`, se apagó en noviembre de 2026) y la guarda en `distancias_calle`, por destino redondeado a 5 decimales y por ubicación de la oficina. Sin clave o si el servicio falla, devuelve null y se usa la estimación: línea recta × factor de calle. Los fallos quedan en el registro con "Rutas:" (sin la clave).
- **Cuándo se calcula**: al llegar la ubicación del cliente por WhatsApp o al corregirla el personal en el mapa, en la cola (`CalcularRutaCalle`, un reintento a los 5 minutos), solo si hay clave. Cobrar y la vista previa de Zonas la piden en el momento si todavía no está. El mapa, que se actualiza cada 20 segundos, nunca pide rutas: usa las guardadas.
- **Dónde se ve**: en Cobrar, el monto viene con el precio sugerido y debajo dice de dónde sale ("Sugerido por la distancia, 4,1 km por calle: Bs 10", o que es estimado y por qué, o que queda fuera de la cobertura). En el mapa y en Mi ruta, "4,1 km por calle" cuando la ruta ya está; si no, la distancia en línea recta, como antes. "Ver zonas de precio" dibuja anillos de referencia con el precio aproximado ("Hasta Bs 12 aprox.") y la cobertura por calle.
- El cliente sigue recibiendo solo el total al cobrar; el precio no se le dice al mandar la ubicación.

## La app en el celular (PWA)

El panel se instala como app desde `https://encarbox.org/admin` (solo funciona con HTTPS) y abre en Mi ruta.

- En pantallas de menos de 1024 px, donde el panel esconde su menú lateral, hay una barra fija abajo. La arma `BarraMovil::botones()` según el rol. Administrador: Mi ruta, Mapa (con el número de cobros sin pagar), Entregar, Paquetes y "Más", que abre el menú completo. Cajero, que es quien reparte: Mi ruta, Entregar, Paquetes y Mi cuenta. Un acceso que la persona no puede abrir no se muestra. El cajero conserva Inicio, Mapa de domicilios y Cierre de caja en el menú de arriba.
- La barra y el aviso para instalar los agrega `PwaServiceProvider` al final de cada página (`resources/views/pwa/barra.blade.php`), solo con la sesión iniciada. El `<head>` (`pwa/head.blade.php`) lleva el manifiesto, el service worker y tres guiones cortos: uno hace que en el celular el menú lateral arranque cerrado, otro anota si la pantalla es de celular (para las tarjetas de Paquetes) y el tercero guarda el aviso del navegador de que la app se puede instalar. También carga `js/ubicacion-en-vivo.js`, que `PwaServiceProvider::ubicacion()` arranca al final de cada página (mira "Ubicación en vivo").
- La barra va con `z-index: 20`: el menú lateral (30), las ventanas (40) y el mapa a pantalla completa de Mi ruta (40) la tapan. `.fi-main-ctn` lleva un margen abajo para que la barra no tape el final de las páginas. En la computadora no hay barra ni margen.
- Aviso para instalar: en Android aparece cuando el navegador lo permite (`beforeinstallprompt`) y tiene el botón "Instalar"; en iPhone explica el paso de Compartir. No se muestra con la app ya abierta desde su ícono, y "Ahora no" lo esconde 30 días.
- El service worker es mínimo a propósito: no guarda páginas del sistema, solo muestra `public/sin-conexion.html` cuando no hay red.
- "Mi cuenta" reemplaza al perfil de Filament: muestra el nombre, el rol y el correo (los cambia un administrador en Usuarios) y cambia la contraseña pidiendo la actual. Al cambiarla se cierran las otras sesiones de esa persona.
- **Paquetes como tarjetas.** En el celular (pantalla de hasta 767 px de ancho) las cinco listas de Paquetes muestran una tarjeta por paquete en vez de la tabla. Arriba va el código y una insignia: el estado; en "Retiro en oficina", los días que lleva guardado; en "Entregados", dónde se entregó. Debajo, el destinatario, el casillero, los datos propios de la sección y qué es el paquete. Al tocar la tarjeta se abre el detalle; "Entregar" es un botón a todo el ancho y las demás acciones están en los tres puntos. Los filtros, la búsqueda y las acciones son los de la tabla. En la computadora, en una tableta o con el celular acostado, la lista es la tabla de siempre.
- El servidor no ve el ancho de la pantalla. El `<head>` lo anota en la cookie `eb_movil` y `App\Support\Pantalla::esCelular()` la lee; si todavía no existe (la primera visita), se guía por el tipo de navegador. `ListPackages` lo decide una sola vez al abrir la página (`$comoTarjetas`): si la persona gira el celular, la lista no cambia de forma a medio usar. Con tarjetas, `PackageResource::tabla()` cambia las columnas por una sola (`tarjeta()`): los textos los arma `datosDeTarjeta()` y los acomoda `tarjeta-paquete.blade.php`. El estilo está en `css/app-movil.css` (`.eb-paquetes-tarjetas` en el `<body>`, `.eb-tarjeta` en cada paquete y `.eb-tj-…` adentro).
- **Usuarios como tarjetas** (14 de noviembre): igual que Paquetes, con la marca `.eb-usuarios-tarjetas` en el `<body>`. Cada tarjeta lleva el nombre, el rol, el correo, si la cuenta está activa y, si es el caso, que es el superusuario. "Editar" va a todo el ancho y "Desactivar", en los tres puntos. Al tocar la tarjeta se edita la cuenta.

## Ubicación en vivo

Mientras una persona tiene paquetes "En ruta" a su nombre, su celular comparte dónde está, en cualquier pantalla de la app, y el administrador la ve en el Mapa de domicilios. Lo pidió Franz el 13 de noviembre; el 14 pidió que no dependa de tener Mi ruta abierta y que al entregar un domicilio quede guardado dónde se entregó.

- Lo hace `public/js/ubicacion-en-vivo.js` (`window.EncarboxUbicacion`). Se carga en el `<head>` de cada página del panel y lo arranca, al final de la página, `PwaServiceProvider::ubicacion()`, que le dice si la persona está en ruta (`UbicacionEnVivo::estaEnRuta()`). Mi ruta se lo vuelve a decir en cada actualización (`MiRuta::estoyEnRuta()` → `ponerEnRuta()`): así se entera al salir a ruta o al terminar.
- Sigue el GPS (`watchPosition`) y manda la ubicación a `POST /admin/ubicacion` (`UbicacionController`, ruta `filament.admin.ubicacion`, con la sesión y el CSRF de la página) cada 20 segundos, o antes si se movió 50 metros, pero no más de una vez cada 10 segundos (`UbicacionEnVivo::CADA_SEGUNDOS` y `METROS_PARA_AVISAR`). Cuando ya no le queda nada en ruta, el servidor responde `seguir: false` y la página deja de mandar.
- Solo comparte un celular (se reconoce por el navegador): una computadora daría la ubicación de su conexión, no la de la persona. Y solo con HTTPS (o en `localhost`).
- El permiso del navegador se pide solo en Mi ruta, con el botón "Compartir mi ubicación" o al tocar "Salir a ruta", para que se entienda para qué es. Si ya estaba dado, empieza sola en cualquier pantalla. Bloqueado, Mi ruta explica cómo permitirlo; con el mapa grande abierto aparece "Sin ubicación".
- Mientras comparte, "Mi ruta" lleva un punto verde en la barra de abajo, en cualquier pantalla. En Mi ruta se ve además el punto propio en el mapa, un botón para ir hasta él y el aviso "Compartiendo tu ubicación" o qué falta (el permiso, la señal del GPS).
- "Pantalla siempre encendida": un interruptor en Mi ruta, a la vista mientras se comparte y si el celular lo permite. Con él la pantalla no se apaga sola mientras dura la ruta, en cualquier pantalla de la app (Wake Lock del navegador). Queda guardado en ese celular (`localStorage`, `encarbox-pantalla-encendida`).
- El administrador ve a cada repartidor en el Mapa de domicilios, solo mirando hoy y según el filtro de repartidor: una marca con sus iniciales y "Nombre · hace 2 min", y la lista "En ruta ahora", donde también sale quien está en ruta sin compartir. A los 5 minutos sin noticias se ve en gris (`MINUTOS_SIN_SENAL`). `MapaDomicilios::repartidoresEnRuta()` le devuelve una lista vacía a quien no es administrador.
- Se guarda una fila por persona con su última ubicación, sin el recorrido. Se borra cuando ya no le queda nada en ruta: lo revisan `estoyEnRuta()`, `UbicacionEnVivo::repartidores()` y cada envío. Una ubicación fuera de Bolivia (`UbicacionEnVivo::enBolivia()`) es un error del celular y no se guarda.
- El navegador da la ubicación solo con la app abierta en la pantalla y con el permiso concedido. Con la pantalla apagada o en otra app (Google Maps, WhatsApp), en el mapa queda el último punto con la hora.

### Dónde se entregó un domicilio

- En Entregar paquete, con un paquete a domicilio, la pantalla va tomando la ubicación del celular (`lugarDeEntrega()`, en `ubicacion-en-vivo.js`) y lo dice debajo de "Confirmar entrega": "Se guardará dónde lo entregas." Si ya está compartiendo usa esa misma; si no, el navegador puede pedir el permiso ahí.
- La ubicación viaja con el pedido de "Confirmar entrega" (`$wire.$set(…, false)`, sin un pedido aparte) y se guarda en `packages.entrega_lat`, `entrega_lng` y `entrega_exactitud` (metros). Sin ubicación (bloqueada, sin señal o desde una computadora) la entrega se guarda igual, sin el lugar: nunca frena una entrega. En la oficina no se guarda.
- `App\Support\LugarDeEntrega::de($paquete)` lo prepara para mostrar: la distancia a la ubicación que mandó el cliente y, a más de 250 metros (`METROS_LEJOS`), en rojo. Se ve en el resumen después de entregar, en el detalle del paquete (sección Entrega) y en la ficha del Mapa de domicilios, con un rombo en el lugar de la entrega y una línea punteada desde la ubicación del cliente.

## WhatsApp (API oficial de Meta)

- Hay dos interruptores en `config/encarbox.php`. `whatsapp_api_enabled` (`WHATSAPP_API_ENABLED`) es la API oficial, la que se usa. `whatsapp_enabled` es el servicio viejo en Node (puerto 3001), que ya no se usa: su código sigue en `Package.php` y en `CreatePackage.php`; no lo amplíes.
- Solo una plantilla aprobada puede iniciar una conversación. El texto libre, la imagen del QR y el pedido de ubicación solo salen si el cliente escribió en las últimas 24 horas (`CobroWhatsapp::puedeResponder`). Si no se puede, el personal usa **Enviar a mano** (enlace `wa.me`).
- El aviso de paquete lleva tres botones; su respuesta llega como `ACCION:ID_DEL_PAQUETE`, con `OFICINA`, `DOMICILIO` o `BAJA`.
- Todo mensaje que entra o sale queda en `whatsapp_mensajes` (`direccion` `entrante` o `saliente`, `wamid`, `estado`). Ahí los teléfonos van solo con dígitos (`591…`); en `packages` van en E.164 (`+591…`, `App\Support\Telefono`).
- Quien pidió la baja está en `whatsapp_bajas`: no recibe avisos, cobros automáticos ni comprobantes.
- El comprobante del remitente usa la plantilla `comprobante_remitente`: encabezado con PDF y las variables `nombre_remitente`, `cantidad_paquetes` y `numero_recibo`, sin botones. Es un mensaje por recibo (no por paquete) y queda anotado en el primer paquete del recibo. Cada envío se paga (USD 0,013 como plantilla de utilidad; comprobado el 16 de noviembre que Meta la cobra aunque el cliente haya escrito en las 24 horas anteriores, al revés de lo que dice su documentación), así que no sale solo: al registrar se elige en "Comprobante del remitente" con dos casillas, "Imprimir el comprobante en la oficina" y "Enviar el comprobante al remitente por WhatsApp" (los talones se imprimen siempre). Lo que se elige se recuerda por persona (`users.opciones_registro`, `App\Support\OpcionesRegistro`): la primera vez, imprimir sí y WhatsApp no. `WHATSAPP_COMPROBANTE_REMITENTE=true`, además de `WHATSAPP_API_ENABLED`, es el permiso general: sin él la casilla de WhatsApp no aparece. "Enviar comprobante", en la lista de paquetes, lo manda después.
- Si el aviso al destinatario no llega, también se avisa arriba en grande, y va primero: sin ese mensaje no se entera de su paquete. Lo lleva `App\Services\AvisoDestinatario` (`pedir()`, `sinEntregar()`, `cerrarAviso()`; columnas `aviso_pedido_at` y `aviso_cerrado_at`), solo para paquetes que siguen en la oficina. "Enviar otra vez" usa `AvisosWhatsapp::enviarAviso()`. Los motivos en palabras del personal salen de `App\Support\MotivoWhatsapp`.
- Si un comprobante pedido por WhatsApp no llega, se avisa arriba en todas las pantallas del panel, en grande, hasta que alguien lo resuelve: `ComprobanteRemitente::pedir()` anota el pedido en el primer paquete del recibo (`comprobante_pedido_at`) y `sinEntregar()` lista los que fallaron (el último mensaje quedó en `failed`, también si Meta lo rechaza más tarde) o nunca salieron (10 minutos sin mensaje). El aviso es `App\Livewire\AvisoComprobantes` (lo agrega `PwaServiceProvider`, estilos en `public/css/avisos-panel.css`), se revisa solo cada minuto y ofrece "Enviar otra vez", "Imprimirlo" y "Quitar aviso" (`comprobante_aviso_cerrado_at`). Deja de avisar a los 7 días.
- En el texto de una plantilla no va la palabra "código": Meta la toma por un código de verificación, recomienda la categoría Autenticación (que no admite PDF ni texto propio) y rechaza la plantilla como Utilidad. En las plantillas se dice "número de paquete" o "número de recibo".
- El webhook valida la firma `X-Hub-Signature-256` con la clave secreta de la app. Si no coincide, anota "WhatsApp webhook: firma inválida" en el log y responde 401.
- En la laptop, Meta llega por un túnel de Cloudflare cuya dirección cambia cada vez. Franz pega `https://….trycloudflare.com/webhook/whatsapp` en Meta (WhatsApp → Configuración → Webhook) y pulsa "Verificar y guardar".
- Por ahora se usa el número de prueba de Meta: solo escribe a los celulares de su lista (máximo 5).
- Límites de Meta: el texto bajo una imagen, 1024 caracteres; las imágenes, JPG o PNG de 8 bits en RGB y hasta 5 MB.

## Hosting (Hostinger)

El detalle de cómo se subió está en el documento del proyecto `claude/hosting-hostinger.md`. Lo que hay que tener presente al programar:

- El proyecto está en `~/domains/encarbox.org/sistema` y `public_html` es un enlace a `sistema/public`. El `.env` del hosting se armó allá y no está en ningún otro lado.
- Para publicar un cambio: Franz lo sube a GitHub y en el hosting corre `~/actualizar-encarbox.sh`. Si el cambio trae una migración, tiene que poder correr sola y sin preguntar.
- La configuración queda en caché (`php artisan optimize`). Después de tocar el `.env` del hosting hay que volver a correr `php artisan optimize`; un `env()` fuera de `config/` devolvería vacío.
- `proc_open` está desactivado: no sirve nada que lance otro proceso (los comandos que Composer corre al final, `queue:listen`, tareas programadas con `->command()`). Composer se usa con `--no-scripts`.
- No hay procesos que queden corriendo: lo que haga falta repetir va con una tarea programada (cron) de Hostinger.
- **WhatsApp.** La cola la atiende una tarea programada que corre cada minuto `~/cola-encarbox.sh` (`queue:work --stop-when-empty --max-time=50`): por eso el aviso al registrar un paquete puede tardar hasta un minuto. Lo que responde el webhook (botones, ubicación, comprobante) sale al instante. Meta llama a `https://encarbox.org/webhook/whatsapp`. Las claves de Meta se ponen con `bash ~/whatsapp-claves.sh`, que las pide sin mostrarlas y deja la configuración en caché.
- **Distancia por calle.** La clave de openrouteservice (`ORS_API_KEY`) va solo en el `.env` del hosting, puesta sin mostrarla. Las rutas de las ubicaciones nuevas las calcula la misma cola de cada minuto (`CalcularRutaCalle`). Para probar la clave: `php artisan ruta:prueba`.
- Los guiones `~/actualizar-encarbox.sh`, `~/cola-encarbox.sh` y `~/whatsapp-claves.sh` están solo en el hosting, fuera del repositorio.
- **Impresión.** El hosting no llega a la térmica de la oficina. Con `IMPRESION=cola`, `TicketTermico` arma el ticket igual que siempre (los mismos bytes) y `ColaImpresion` lo guarda en la tabla `impresiones`. En la PC de la oficina, `php artisan impresion:atender` (o doble clic en `impresora-encarbox.bat`) pregunta cada 3 segundos a `/api/impresion/pendientes`, imprime y avisa. Las dos partes comparten la clave `IMPRESION_TOKEN`; la PC de la oficina además tiene `IMPRESION_URL`. Sin `IMPRESION=cola` todo imprime directo, como siempre.
- Un ticket que espera más de 3 horas vence y ya no sale solo. Lo que lleva talones es la excepción (`impresiones.sin_vencer`): espera hasta 7 días (`ColaImpresion::DIAS_DE_ESPERA_TALONES`), porque un paquete registrado desde la calle con la oficina cerrada necesita sus talones al abrir. Si la PC de la oficina no está preguntando, el panel lo avisa al pedir la impresión.
- La ventana de la oficina usa una sola conexión para todas sus consultas y, si una consulta suelta falla, la repite sin avisar. Lo que muestra queda también en el registro de esa PC (`storage/logs/laravel.log`, líneas con `Impresora:`): ahí se ve cuándo se cortó la conexión y qué se imprimió.
- El talón se dibuja en el hosting con Liberation Sans (`resources/fuentes/`), que mide lo mismo que Arial.
- Solo una PC atiende la impresora. Dos ventanas a la vez en la misma PC no se puede; dos PC distintas imprimirían repetido.

## Trampas conocidas

- Las columnas nuevas de `packages` (`domicilio_cobrado_at`, `domicilio_vence_at`, `domicilio_pagado_at`, `domicilio_pago_ref`, `domicilio_almacenaje`, `almacenaje_pagado`, `domicilio_cobro_*`, `domicilio_comprobante*`, `entrega_lat`, `entrega_lng`, `entrega_exactitud`) no están en `$fillable` ni en `$casts`. Se guardan con `forceFill([...])->save()` y sus fechas se leen con `Carbon::parse()`. `update()` las ignora sin avisar.
- `Movimiento` y `CierreCaja` rechazan `update` y `delete`.
- `Ajuste::obtener` guarda en caché para siempre: los ajustes se cambian solo con `Ajuste::guardar`.
- `FileUpload` de Filament: no uses `->validationMessages()`, porque pone el mismo texto en todas sus reglas internas. Para un archivo que no va a la carpeta pública: `->storeFiles(false)` y una regla propia con closure (mira `QrDeCobro.php`).
- Las páginas con mapa llaman a métodos Livewire marcados con `#[Renderless]`, que devuelven arreglos. El dibujo lo hace el JavaScript de `public/js/` sobre un bloque `wire:ignore`.
- El JavaScript y el CSS de `public/js/` y `public/css/` se sirven tal cual, con `?v=` según la fecha del archivo: no hay que compilar nada. El tema del panel ya está compilado, así que una pantalla nueva lleva su propio CSS en `public/css/` en vez de clases nuevas de Tailwind.
- Los colores propios del panel son variables `--eb-…`, definidas dos veces en `resources/css/filament/admin/theme.css`: en `:root` para el tema claro y en `.dark` para el oscuro. En las vistas no se escriben colores fijos (`#e8a33d`, `rgba(255,255,255,…)`): se usan esas variables. Lo que se cambie en ese archivo hay que repetirlo en el compilado, `public/css/filament/admin/theme.css`.
- Los archivos privados se ven por rutas con sesión, definidas en `AdminPanelProvider` con `authenticatedRoutes()`: `filament.admin.qr-cobro.imagen` y `filament.admin.domicilio.comprobante`. Igual los PDF con datos de clientes: `filament.admin.paquete.comprobante-remitente` y `filament.admin.domicilios.lista-entregas`.
- La lista de entregas elige los paquetes de un día con la misma regla que el mapa (`ListaEntregas::paquetes()` repite la de `MapaDomicilios::cargar()` para lo que va en la ruta). Si cambia una, hay que cambiar la otra.
- El botón de Filament (`<x-filament::button tag="a">`) solo escribe `target="_blank"` cuando recibe el `href` desde PHP. Si el enlace lo pone Alpine (`x-bind:href`), el `target` se pierde sin avisar: hay que ponerlo también con Alpine, `x-bind:target="'_blank'"`.
- dompdf necesita la extensión GD de PHP para poner un PNG en un PDF (el logo, el QR del ticket). Sin GD falla con "The PHP GD extension is required".
- La migración `add_activo_to_users_table` crea los roles `admin` y `cajero`. Al llevar usuarios a una base nueva se importan `users` y `model_has_roles`; `roles` ya está y choca.
- En un archivo de configuración no se pregunta por rutas de Windows con `is_file()`: se usa `PHP_OS_FAMILY`. En un hosting con carpetas restringidas esa pregunta puede tumbar todo el sistema.
- Hay archivos con fin de línea CRLF y otros con LF. Respeta el de cada archivo; no los conviertas.
- Un color propio para una columna no se arma con `[...Color::Cyan, 600 => '…']`: los tonos tienen claves numéricas (50, 100… 950) y `...` las cambia por 0, 1, 2…, con lo que la tabla no encuentra el tono y la página entera falla. Se usa `array_replace(Color::Cyan, [600 => '…'])`.
- Los mensajes de validación de Laravel salen en inglés (no hay carpeta `lang/es`). En un formulario nuevo, cada campo lleva sus textos con `->validationMessages([...])`, como en `MiCuenta.php`.
- En el celular, un `<input>` dentro de una fila `flex` no se achica solo: su ancho mínimo es el de unas 20 letras y empuja lo demás fuera de la pantalla. Necesita `min-width: 0`, y también su contenedor si va centrado con `mx-auto` (mira `.eb-entrega` en `css/app-movil.css`).
- El tema oscuro del panel pone su borde a los botones grises con `!important` (`.dark .fi-btn-color-gray`). Para marcar uno de esos botones hace falta una regla más específica y también con `!important` (mira `.mr-dia-elegido` en `css/mi-ruta.css`).
- La lista de Paquetes se arma de dos formas: tabla y tarjetas. Un dato que se agregue a la tabla hay que ponerlo también en la tarjeta (`datosDeTarjeta()`), y una columna nueva que se pueda buscar, en la lista `$buscar` de `tarjeta()`. Los filtros y las acciones se escriben una sola vez y valen para las dos.
- Una cookie puesta desde JavaScript no llega por `request()->cookie()`: Laravel descarta las que no cifró él mismo. Se lee con `$_COOKIE`, como en `Pantalla::esCelular()`. Esa marca la puede cambiar cualquiera desde su navegador: sirve para decidir cómo se dibuja algo, nunca para un permiso.
- openrouteservice da un número limitado de rutas por día (2.000 en el plan gratuito). Nada que se repita solo (el mapa cada 20 segundos, una lista) puede pedir rutas: se usa `RutaPorCalle::guardada()` o `TarifaDomicilio::sugerir()` sin `$consultar`. Pedirla (`calcular()`) es solo para una acción de una persona: Cobrar, la vista previa de Zonas, la cola al llegar una ubicación.
- La cuenta del superusuario la cuida también el modelo: con alguien en la sesión, todo cambio a esa cuenta que no haga ella misma, y todo cambio a la marca `superusuario`, lanza `AuthorizationException` (403). Desde la consola no hay sesión, y por eso ahí sí se puede. Una pantalla nueva que toque usuarios tiene que esconder lo que no se puede hacer con esa cuenta (`$usuario->protegidaPara(auth()->user())`), no esperar el 403.
- `public/js/ubicacion-en-vivo.js` se carga en todas las páginas del panel, también en la computadora. Lo que se le agregue tiene que fallar en silencio, sin romper la página, y no hacer nada fuera del celular.
- Un dato que el JavaScript le pasa a Livewire sin necesidad de respuesta (la ubicación de Entregar paquete) va con `$wire.$set(propiedad, valor, false)`. Sin el `false`, cada ubicación nueva sería un pedido al servidor que vuelve a dibujar la página.
- La ubicación en vivo no funciona abriendo el sistema por `http://` con la IP de la red (por ejemplo, la laptop desde un celular en la misma wifi): el navegador da la ubicación solo con HTTPS o en `localhost`. Para probarla, el hosting.
- El panel deja iniciar sesión 5 veces por minuto desde una misma conexión. Al probar con varios usuarios seguidos, el sexto intento se queda en la pantalla de inicio sin entrar.
- La cola usa el código que cargó `queue:work` al arrancar: después de cambiar algo de los avisos hay que reiniciarla.
- Con el mapa girado, "abajo en la pantalla" no es "abajo en el mapa". Para llevar un punto a un lugar de la pantalla sumando píxeles a `map.project()` (como `verArriba` en el Mapa de domicilios o `centrarEn` en Mi ruta), el corrimiento pasa antes por `mapa.enMapa()`. `latLngToContainerPoint` y `containerPointToLatLng` ya cuentan el giro. `map.fitBounds` también: girado, encuadra el círculo que contiene a los puntos (un poco más alejado de lo justo).
- Un panel nuevo del mapa (`map.createPane`) se crea dentro de `rotatePane` (dibujos) o de `norotatePane` (textos y marcas) cuando hay giro. Suelto, se queda quieto mientras lo demás gira. El de Mapbox va suelto a propósito.
- `leaflet-rotate` solo enciende el giro si `rotate: true` va en las opciones al crear el mapa: ponerlo después (`mergeOptions`, `map.options`) no hace nada. Y deja trabado el gesto de dos dedos si se levantan sin moverlos; `mapa-encarbox.js` lo destraba en su `_onTouchEnd`.

## Estado al 14 de noviembre de 2026

Hecho y probado en la laptop: registro con ticket térmico, entrega con cobro, libro y cierre de caja, informe para el contador, usuarios, sitio web público, mapa de domicilios, zonas y precios y Mi ruta. Con WhatsApp real (número de prueba de Meta): aviso de paquete por plantilla, pedido de domicilio (botón, ubicación y referencia), cobro por QR con envío automático, comprobante del cliente y confirmación del pago con aviso.

La rama `feature/mapa-domicilios` está en GitHub (repositorio privado desde el 13 de noviembre). Ese día el sistema se subió a Hostinger con una base nueva: solo los usuarios. Los paquetes y la caja que había en la PC de la oficina eran de prueba y quedaron allá, sin borrar.

WhatsApp quedó funcionando en el hosting ese mismo día, con el número de prueba de Meta: aviso con PDF, botón, ubicación, cobro con QR, comprobante y confirmación. El número propio de Encarbox (69769192) ya está agregado y verificado en Meta, con la app publicada; falta que Meta apruebe las plantillas copiadas a esa cuenta y que se cargue el medio de pago. Después se cambia de número en el hosting con `bash ~/whatsapp-claves.sh`.

También ese día, a pedido de los socios: los mensajes al cliente ya no llevan fecha de entrega al pedir el domicilio ni detalle ni fecha límite en el cobro; el día de entrega se elige al confirmar el pago; Mi ruta deja mirar mañana u otra fecha; y el sistema avisa los cobros que llevan 23 horas o más sin pago. Probado con WhatsApp real en el hosting, menos el aviso de cobros, que se probó solo con datos de prueba.

Y la app en el celular: la barra de abajo según el rol, "Mi cuenta" para cambiar la contraseña, el aviso para instalarla, "Entregar paquete" ajustado al ancho del celular y las listas de Paquetes como tarjetas. Probado en un celular simulado (Android y iPhone), con los dos roles y los temas claro y oscuro. Franz la instaló en su celular ese mismo día y le funcionó, y las tarjetas las probó el 14 de noviembre; falta que la pruebe alguien con usuario de cajero. De paso se corrigió un error que tumbaba la lista de Paquetes cuando había un pago por confirmar.

El 14 de noviembre, la ubicación en vivo de quien está en ruta (mira "Ubicación en vivo"): Franz la probó en el hosting con su celular ese mismo día. Después, que se comparta desde cualquier pantalla de la app, la pantalla siempre encendida y dónde se entregó cada domicilio: probados con datos de prueba y un celular simulado; falta probarlos en el hosting con un celular de verdad y en una ruta real.

También el 14 de noviembre: el precio sugerido del domicilio sale de la distancia por calle (openrouteservice) con una tarifa base + por km; falta poner la clave en el hosting y que los socios revisen los montos en Zonas y precios. Probado con openrouteservice simulado y datos de prueba.

Y ese mismo día: la línea de la ruta sugerida se puede quitar ("Ver ruta sugerida"), la cuenta de Franz pasa a ser superusuario (hay que marcarla en el hosting con `usuario:superusuario`) y la lista de Usuarios se ve como tarjetas en el celular. Probado con datos de prueba y un celular simulado.

La impresión desde el hosting quedó funcionando ese mismo día con la térmica de la oficina: ticket de prueba, recibo con talón, comprobante de entrega y cierre de caja. En la PC de la oficina tiene que estar abierta la ventana "Impresora de Encarbox".

Al retomar, mira `git status`. Del 11 de noviembre quedó por comprobar en WhatsApp real que "Quiero domicilio" no reinicie un domicilio ya cobrado.

Pendiente para usarlo de verdad:

- Unir la rama a `main`. Franz decide cuándo.
- Antes de atender de verdad: vaciar los paquetes, la caja y los mensajes de prueba del hosting (las contraseñas, el QR de cobro y las zonas ya están).
- Guardar en el repositorio los guiones que hoy están solo en el hosting.
- Sacar `encarbox.sql` del repositorio: es un respaldo viejo con usuarios y paquetes.
- Número propio de Encarbox en Meta: esperar la aprobación de las plantillas, cargar el medio de pago y cambiar el número en el hosting. La verificación del negocio queda para después (sin ella Meta permite hasta 2 números).
- Número propio de WhatsApp (16 de noviembre): el sistema ya envía desde el +591 69769192 con las tres plantillas aprobadas y la tarjeta cargada en Meta. Franz probó en el hosting el aviso al destinatario y el comprobante del remitente, y `WHATSAPP_COMPROBANTE_REMITENTE` quedó encendido. Ese día también se probaron en el hosting las casillas del registro y el aviso grande de mensajes sin entregar. El módulo WhatsApp del panel (Conversaciones y Costos y límite) se probó con datos de prueba y respuestas de Meta simuladas: falta verlo en el hosting con Meta de verdad.
- Giro del mapa (16 de noviembre): probado en las tres pantallas con un celular simulado (gestos de dos dedos) y en computadora, con el mapa propio y con Mapbox dibujando fondos lisos; con el giro apagado todo queda como antes. Falta verlo en el hosting con las calles reales de Mapbox y en un celular de verdad.
- Lista de entregas para firmar (13 de noviembre, pedido de un socio): hecha y probada con datos de prueba. Falta que los socios la usen en una ruta real y digan si quieren cambiar algo (por ejemplo, quitar el celular o agregar una columna).

Mejoras anotadas:

- Ubicación en vivo: que siga mandándola con la pantalla apagada o desde otra app pide una app nativa.
- Dónde se entregó: los 250 metros para marcar en rojo una entrega lejos del cliente son una primera idea; ajustarlos con rutas reales.
- La app en el celular: en iPhone falta revisar los márgenes de la barra con la app instalada (zona del gesto de inicio). En las tarjetas de Paquetes no se elige el orden (siempre lo más nuevo primero); si hace falta, agregar un "Ordenar por".
- Si algún día reparte alguien que no es socio: quitarle de verdad el Mapa de domicilios y el Cierre de caja. Mi ruta hereda del mapa, así que hay que cerrar también las acciones heredadas (cobrar, confirmar pago, asignar), no solo esconder el menú.
- Mensajes de validación en español para todo el panel (hoy salen en inglés, salvo en "Mi cuenta").
- Plantilla de cobro aprobada por Meta, para clientes que no escribieron en las últimas 24 horas.
- Vencer los cobros con una tarea programada. El aviso al personal a las 23 horas ya está; falta decidir si además se le recuerda al cliente.
- El número de cobros sin pagar del menú se actualiza al cambiar de página, no solo: si hace falta, un aviso que llegue al celular.
- Decidir qué pasa si un cliente con la entrega pagada toca "Retiro en oficina". Hoy solo recibe la dirección y el domicilio sigue igual.
- Aviso al remitente cuando se entrega, y recordatorio si el paquete no se recoge.
- El enlace "Enviar cobro" se ve aunque el sistema no pueda enviarlo; lo explica al pulsarlo.
- En celulares de 360 px de ancho, la ventana de confirmar pago pide un pequeño desplazamiento.
- Mapa: las etiquetas de los anillos se pisan con el mapa alejado, y falta cuidar el doble toque en "Salir a ruta".
- Impresión desde el hosting: mostrar en el panel si la PC de la oficina está conectada y los tickets que fallaron (hoy solo avisa al pedir una impresión con la oficina desconectada; los fallos se ven en la ventana de la oficina).
- Impresión desde el hosting: el primer día la ventana de la oficina perdió la conexión 2 veces en 45 minutos (unos segundos una, un minuto y medio la otra) y volvió sola. Si sigue pasando, contar los cortes en el registro de esa PC antes de cambiar algo. También falta que la ventana se abra sola al encender la PC.
- Mapa y Mi ruta: "Abrir la ruta en Google Maps", "Cómo llegar" y "WhatsApp" abren en la misma pestaña, porque su `target="_blank"` se pierde (mira Trampas conocidas). En el celular casi no se nota: se abre la aplicación.
- Lista de entregas: si la piden, la misma lista en Excel (`app/Exports/`).
- Precio del domicilio: si los socios lo quieren, decirle al cliente el costo apenas manda su ubicación (como Yango), con un botón para confirmar. Hoy el precio por calle solo se le sugiere al personal en Cobrar.

Cuando algo de esta lista se termine o se decida, actualiza esta sección.
