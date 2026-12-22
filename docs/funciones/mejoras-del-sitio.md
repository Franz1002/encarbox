# Mejoras del sitio

Desde el 22 de diciembre, a pedido de Franz: poner al día el sitio público mientras llegan la ubicación y los números de Quillacollo. Eligió hacer primero la corrección y el botón de WhatsApp, y después, una por una y en este orden:

1. «¿Cuánto cuesta llevarlo a mi casa?»: el precio del domicilio en el mapa, sin preguntar por WhatsApp. **Hecho.**
2. La página de vendedores al día, con capturas de su app (con datos de ejemplo). **Hecho.**
3. Seguir mi paquete desde el inicio. **Hecho.**
4. Que se vea que otros confían: paquetes entregados, reseñas y logos de tiendas. **Franz dijo que no** (22 de diciembre): no se vuelve a proponer.
5. «Quillacollo, muy pronto», con un formulario para las tiendas de allá. **Hecho.**

## Lo hecho

- **Cobrar en la puerta**: el sitio decía que en la puerta nunca se cobra (Servicios, Tarifas, Cómo funciona y Términos), y desde el 28 de noviembre sí se cobra cuando se coordina (mira "Cobrar en la puerta"). Ahora dice que se paga con QR antes de la entrega o al recibirlo, en efectivo o con QR, si se coordina con la oficina; que a quien ya pagó no se le cobra nada; y que compare con el monto que le llegó por WhatsApp. No promete que sea idéntico: si pasaron más días puede sumar almacenaje (`CobroDomicilio::totalEnLaPuerta`), y por eso dice «si es distinto, escríbenos». Lo prueba `SitioPublicoTest`.
- **WhatsApp en el celular**: era una barra en el medio, abajo, que tapaba textos, botones y campos de «Quiero ser vendedor». Ahora es un botón redondo en la esquina, solo de WhatsApp; Instagram, Facebook y TikTok están en el pie. En la computadora sigue la columna de la derecha (`parciales/redes.blade.php` y `.redes` en `public/css/sitio.css`).
- **«¿Cuánto cuesta llevarlo a mi casa?»** (1A y 2A; Franz precisó que los precios cambian y que se cotice con el mapa): en Tarifas (`parciales/cotizador.blade.php`, `public/js/cotizar-sitio.js`, `public/css/cotizar-sitio.css`), con un enlace en la portada del inicio (`/tarifas#cotizar`). Marca su casa tocando el mapa o con «Usar mi ubicación» y ve el total con la ruta.
  - **El precio** (`CotizarDomicilio::paraElSitio`, ruta `tarifas.cotizar`) sale de Zonas y precios y de la promoción encendida en ese momento, por la distancia por calle, más el almacenaje de un paquete pequeño por un período. La página dice que puede variar por el tamaño o los días.
  - **El «desde Bs 18» de todo el sitio** también sale de ahí (`CotizarDomicilio::desde`): antes era un número fijo de `config/encarbox.php`. El almacenaje sí sigue en `sitio.tarifas`, en la configuración.
  - **No gasta lo de los clientes**: openrouteservice da 2.000 rutas por día para todo el sistema. El sitio deja de pedirlas cuando en el día ya se usaron 1.200, o pasadas 15 en un minuto; ahí muestra un precio aproximado y lo dice. Cada visitante, 20 consultas por minuto. El mapa es el propio, no Mapbox (que tiene un tope por mes), y se baja recién al abrirlo (pesa unos 700 KB).
  - **No guarda el lugar**: se redondea a unos 10 metros y no queda en `distancias_calle` (`RutaPorCalle::conRecorrido(…, guardar: false)`). Lo dice la política de privacidad.
  - Lo prueba `CotizarSitioTest`.
- **La página de vendedores** (1A y 2A; `publico/vendedores.blade.php`): la sección «Tus paquetes, en tu celular», con cuatro capturas de la app (la lista, recordarle a un cliente, «Mis clientes» y pedir un recojo), que en el celular se pasan con el dedo. El botón principal es ahora **«Quiero ser vendedor»**, que lleva al formulario; «Pedir un recojo» (WhatsApp) quedó segundo. La pregunta «¿Cómo sé que mi cliente recibió su paquete?» decía que se preguntara por WhatsApp: ahora dice que lo ve en su página.
  - **Las capturas** (`public/img/sitio/app-*.webp`, 600 × 1200, unos 40 KB cada una) son de la página de verdad, con una tienda y clientes inventados, sin los adornos de fiestas y con los celulares tapados (uno inventado puede ser de alguien). Si la app cambia mucho, se sacan otra vez: nunca con datos del hosting.
  - De paso, en la página de cada vendedor, la campanita tapaba la última letra de «ENCARBOX» en celulares de menos de 400 px: ahí WhatsApp queda solo con su ícono (`.cabecera--privada` en `sitio.css`).
- **«¿Dónde está mi paquete?» en el inicio** (1A): un recuadro en la portada con el número de paquete y los últimos 4 dígitos. Va al mismo lugar que «Seguir mi paquete» (`seguimiento.consultar`), con el mismo freno de intentos; si algo está mal, sigue allá con el número ya escrito. Si la página quedó abierta horas, el formulario lo dice en español en vez del «419 Page Expired» de Laravel (`bootstrap/app.php`). Lo prueba `SeguimientoPaqueteTest`.
- **«Quillacollo, muy pronto»** (`App\Services\ProximaSucursal`): una franja en el inicio y en «Para vendedores», y la página `encarbox.org/quillacollo`, donde una tienda deja su nombre, el de su tienda y su celular para que le avisen. No dice dirección ni fecha.
  - **Se apaga sola** al activar Quillacollo en Administración → Sucursales: la franja desaparece, la página lleva a «Para vendedores» y sale del mapa del sitio. También dejando vacío `sitio.proxima_sucursal` en `config/encarbox.php`.
  - **Llegan a Vendedores → Solicitudes** con el estado «Espera Quillacollo» (`en_espera`) y a la campana de administradores y caja (tres días). No suman al número de las que faltan revisar. «Escribirle» abre WhatsApp con un mensaje que cambia el día que abre: antes agradece y dice que se le avisará; después, «ya abrimos en Quillacollo». Ese día la lista dice «Avísale: ya abrió Quillacollo».
  - Los mismos cuidados que «Quiero ser vendedor»: 5 por hora por conexión, el campo para robots y un celular repetido se pone al día. Hasta 300, aparte de las otras. Las que nadie revisó se borran al año, y la política de privacidad lo dice.
  - La migración `add_sucursal_to_solicitudes_vendedor_table` agrega una columna vacía. Lo prueba `ProximaSucursalTest`.

Al cambiar una regla del cobro, revisar también lo que promete el sitio: `resources/views/publico/` (Servicios, Tarifas, Cómo funciona y Términos).
