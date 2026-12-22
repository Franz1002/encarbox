# Cobrar en la puerta

Desde el 28 de noviembre, a pedido de Franz (Franz1002/encarbox#56): una clienta había corregido su ubicación y dijo que pagaría al recibir. Un domicilio con el cobro enviado y sin pagar (`esperando_pago` o `vencido`, `CobroDomicilio::SE_CONFIRMA`, con su monto) se puede entregar cobrándolo en ese momento.

- Lo que decidió Franz: en efectivo o por QR, con el QR de cobro de siempre (el pago lo verifica él); lo cobra el administrador o el repartidor que lo lleva (caja no reparte); el repartidor cobra el monto que fijó el personal y no lo cambia (`Permisos::puedeCobrarEnLaPuerta`, `CobroDomicilio::seCobraEnLaPuerta` y `totalEnLaPuerta`).
- En Entregar paquete, con «QR» elegido, el QR de cobro aparece grande para que el cliente lo escanee, con el total y qué mirar en su comprobante (`.eb-qr-puerta`, en `css/app-movil.css`). El repartidor ya puede ver el QR de cobro (`QrCobroController`).
- En Mi ruta y en el Mapa de domicilios, la parada dice «Entregar y cobrar Bs 18» (`entregar_texto`, en `datosPaquete()`; en un recojo, null).
- En la caja queda «Entrega a domicilio, cobrada al entregar (lo llevó Juan)», con el método elegido. Entregado, se apagan los avisos del cobro.
- Para que salga en la ruta sin el pago, lo asigna el administrador: caja asigna solo lo pagado.
- El sitio público también lo dice, desde el 22 de diciembre (mira "Mejoras del sitio").
- Lo prueba `CobrarEnLaPuertaTest`.
