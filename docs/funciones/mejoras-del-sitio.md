# Mejoras del sitio

Desde el 22 de diciembre, a pedido de Franz: poner al día el sitio público mientras llegan la ubicación y los números de Quillacollo. Eligió hacer primero la corrección y el botón de WhatsApp, y después, una por una y en este orden:

1. «¿Cuánto cuesta llevarlo a mi casa?»: el precio del domicilio en el mapa, sin preguntar por WhatsApp.
2. La página de vendedores al día, con capturas de su app (con datos de ejemplo).
3. Seguir mi paquete desde el inicio.
4. Que se vea que otros confían: paquetes entregados, reseñas y logos de tiendas, con su permiso.
5. «Quillacollo, muy pronto», con un formulario para las tiendas de allá.

## Lo hecho

- **Cobrar en la puerta**: el sitio decía que en la puerta nunca se cobra (Servicios, Tarifas, Cómo funciona y Términos), y desde el 28 de noviembre sí se cobra cuando se coordina (mira "Cobrar en la puerta"). Ahora dice que se paga con QR antes de la entrega o al recibirlo, en efectivo o con QR, si se coordina con la oficina; que a quien ya pagó no se le cobra nada; y que compare con el monto que le llegó por WhatsApp. No promete que sea idéntico: si pasaron más días puede sumar almacenaje (`CobroDomicilio::totalEnLaPuerta`), y por eso dice «si es distinto, escríbenos». Lo prueba `SitioPublicoTest`.
- **WhatsApp en el celular**: era una barra en el medio, abajo, que tapaba textos, botones y campos de «Quiero ser vendedor». Ahora es un botón redondo en la esquina, solo de WhatsApp; Instagram, Facebook y TikTok están en el pie. En la computadora sigue la columna de la derecha (`parciales/redes.blade.php` y `.redes` en `public/css/sitio.css`).

Al cambiar una regla del cobro, revisar también lo que promete el sitio: `resources/views/publico/` (Servicios, Tarifas, Cómo funciona y Términos).
