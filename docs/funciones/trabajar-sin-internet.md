# Trabajar sin internet

Desde el 4 de diciembre, a pedido de Franz («¿qué pasaría si se nos va el internet? ¿o si el sistema cae del servidor?»). Hasta ese día no había copia local que sirviera: la PC de la oficina tiene la base de antes del 13 de noviembre y su MySQL no arranca desde el 18; el respaldo de cada noche, en el Drive, sirve para no perder datos, no para seguir atendiendo. Lo lleva `App\Services\Contingencia`.

Lo que eligió Franz (la opción recomendada): una lista de los paquetes que esperan, que la PC de la oficina guarda sola y se abre sin internet, una hoja impresa para anotar mientras dura y una guía corta. Descartadas: una copia local que trabaje sola y se sincronice (mucho trabajo y riesgosa: dos lugares registrando a la vez repiten números y descuadran la caja) y arreglar el XAMPP de la oficina para cargarle el respaldo cada noche.

## Qué hacer en cada caso

- **Se cae el internet de la oficina** (lo más probable): el sistema sigue en el hosting. Los celulares con datos móviles siguen registrando, entregando, cobrando y repartiendo. La impresora se corta porque la PC pregunta al hosting: compartiendo los datos de un celular con la PC (cable USB o Wi-Fi), vuelve a imprimir sola.
- **Se cae el hosting** (o los dos): nadie abre el sistema; Better Stack avisa por correo. En la PC de la oficina se abre la lista sin internet: se busca el paquete (número, #talón, nombre o celular), se compara el celular con el que dice el cliente, se ve el casillero y cuánto cobrar. Cada entrega y cada paquete recibido se anotan en la hoja («Imprimir hoja para anotar»); a lo recibido se le pega un papel con el nombre y el celular. No se cobran domicilios nuevos. Los botones que los clientes tocan en WhatsApp quedan sin respuesta: Meta los reintenta un tiempo y el sistema los atiende al volver.
- **Al volver**: lo recibido se registra en «Registrar paquete» (salen sus talones) y lo entregado se marca en «Entregar paquete», con lo anotado en la hoja. La entrega queda con la hora en que se carga, no con la de verdad.

La misma guía va dentro de la página («Qué hacer si se cae internet o el sistema»).

## La lista

- **Quién la arma**: el servidor, en `POST /api/impresion/contingencia` (`ImpresionController::contingencia`, ruta `impresion.contingencia`), con la misma clave que los tickets (`IMPRESION_TOKEN`) y solo con la impresión en espera encendida (si no, 404). Solo los paquetes `pendiente`: el talón (#), el número, el nombre, el celular (`Telefono::corto`), el remitente, el casillero, los bultos, cuándo llegó, cuánto cobrar y lo que hay que saber (`notas`: domicilio pagado o en camino, devolución pendiente, pago del remitente). Va sin guardarse (`no-store`).
- **Cuánto cobrar**: lo mismo que «A cobrar hoy» (`Package::periodosEntre` por la tarifa, menos `almacenaje_pagado`), para hoy y los 6 días siguientes (`DIAS_DE_COBRO`): un corte puede durar más de un día, y la página elige la columna con la fecha de la PC. Pasada la semana, dice que la lista es vieja.
- **Quién la guarda**: la ventana de la impresora (`ImpresionAtender::bajarLista`), cada 5 minutos (`SEGUNDOS_ENTRE_BAJADAS`) y solo con la conexión andando, en `storage/app/private/contingencia/encarbox-sin-internet.html` (en la oficina, `C:\xampp\htdocs\encarbox\storage\app\private\contingencia\encarbox-sin-internet.html`). Se escribe aparte y se cambia de una vez. Si falla, queda la de antes, lo dice una vez en la ventana y lo intenta en un minuto; nunca frena la impresión. Una ventana abierta antes del `git pull` no la guarda: hay que cerrarla y abrirla de nuevo.
- **La página** (`resources/views/contingencia/lista.blade.php`): todo adentro, sin nada de afuera (estilos, guion y datos), así abre sin internet. Los datos van como JSON escapado y se ponen con `textContent`: lo que escribió un cliente nunca pasa a HTML. Dice de cuándo es y, con más de 30 minutos, que lo de después no está. El buscador no distingue acentos. Al imprimir sale la hoja: «Entregas sin sistema» y «Paquetes recibidos sin sistema», 18 renglones cada una.
- **En la página «Impresora»**: «Lista para trabajar sin internet: la guardó la PC de la oficina hoy a las 14:05» (`Contingencia::ultimaBajada`, en la caché); si nunca la guardó, que cierre y abra la ventana.
- **Los datos**: lleva nombres y celulares de clientes. Queda en la PC de la oficina, la misma que atiende a los clientes, fuera de la carpeta pública y de git.

Sin migraciones. Lo prueba `ContingenciaTest`.
