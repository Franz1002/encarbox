# Navidad y Año Nuevo en el sitio

Desde el 22 de diciembre, a pedido de Franz: adornos en el sitio público que se encienden, cambian y se apagan solos (`App\Support\Fiestas`). Las fechas y los saludos están en `config/encarbox.php`, `fiestas`, en días de Bolivia: Navidad hasta el 26 de diciembre y Año Nuevo del 27 de diciembre al 4 de enero. **Para el año que viene**, cambiar ahí las fechas y los saludos.

- Lo que eligió Franz (1A y 2A): la nieve (Navidad) y los fuegos artificiales (Año Nuevo), solo en la portada del inicio; las luces debajo de la cabecera y el gorrito del logo, en todo el sitio; y el saludo, en el inicio y en lo que abren los clientes y las vendedoras (el seguimiento y su enlace, de «usted»).
- Donde se marca la entrega y se paga (`ubicacion.blade.php`) no va nada: `@section('sin_fiesta', '1')`.
- **Mirar la otra antes de su fecha**: `https://encarbox.org/?fiesta=ano-nuevo` (o `navidad`). Pasado el último día no enciende nada.
- No tapa textos ni recibe toques: la nieve y los fuegos van en un lienzo detrás del texto (`public/js/fiestas.js`, que solo se carga en el inicio). Los fuegos son 18 al abrir la página y el lienzo se quita. Se detiene si la portada no está a la vista o se cambia de pestaña, y no hace nada con «reducir movimiento» o el ahorro de datos encendido. Medido con el procesador cuatro veces más lento: igual de fluido que sin adornos.
- `public/css/fiestas.css` y los dibujos (`public/img/fiestas/`, menos de 6 KB en total) solo se cargan en esas fechas.
- En las pruebas van apagados (`TestCase::setUp`), porque dependen del día en que corren. Lo prueba `FiestasTest`.
- **La imagen del aviso de WhatsApp** (23 de diciembre, a pedido de Franz, 1A; `App\Services\TicketImagen`): en las mismas fechas lleva luces, gorrito y nieve, o fuegos artificiales. Meta no tiene que aprobar nada: la plantilla aprobada son el texto y los botones, y la imagen se sube con cada aviso.
  - **Sin ningún saludo escrito**: la plantilla está aprobada como aviso de servicio, y Meta cuenta los saludos de fiestas como publicidad. No conviene arriesgar la categoría de todos los avisos.
  - Los adornos van detrás de todo: el número y el QR quedan iguales punto por punto (lo prueba `TicketImagenFiestasTest`). El QR se leyó con `qr-scanner` desde 1200 hasta 280 px de ancho, comprimido como en el chat.
  - La imagen de ejemplo que mira Meta al crear una plantilla va sin adornos (`conFiestas: false`). El simulador del chat sí los muestra.
