# Lo que pide la vendedora sobre un paquete

Desde el 22 de diciembre de 2026, la cuarta de las mejoras de la app de los vendedores que eligió Franz. Desde el detalle de un paquete suyo le pide algo a la oficina, y la oficina le responde. Lo lleva `App\Services\SolicitudesPaquete` (tabla `solicitudes_paquete`, modelo `SolicitudPaquete`).

- **«El celular está mal»**: escribe el correcto. Mientras el paquete no se entregó.
- **«Quiero que me lo devuelvan»**, con por qué si quiere. Mientras espera en la oficina; uno que va a domicilio ya lo pagó su cliente, y eso se habla por WhatsApp.
- **Nada cambia hasta que la oficina lo confirma.** Con el celular se entrega el paquete: quien consiga el enlace de una vendedora podría pedir que se cambie por el suyo. La ventana lo recuerda y da el celular de la vendedora para llamarla si hay duda. No se quita ese paso.
- Lo que eligió Franz: con una devolución pedida, Entregar **avisa pero deja entregar** (1A); responden **administradores y caja** (2A, `Permisos::REGISTRAR`).
- **En la oficina**: un aviso en la campana de los de esa sucursal y los de todas (grupo «vendedores» de `PreferenciasAvisos`; se apaga solo al responder, si ella lo cancela o si se entrega). En Paquetes, en la fila: «Celular mal» y «Pide devolución», que abren la respuesta, y el filtro «La vendedora pidió algo».
  - Al corregir el celular, viene encendido enviarle a su cliente el aviso al número nuevo (tiene costo). El cambio va a la bitácora como con «Editar».
  - Aceptar una devolución solo le dice que puede pasar; al venir se le devuelve con «Devolver al remitente», como siempre (mira "Devolver al remitente"). La fila dice «Se le devuelve a la vendedora: va a pasar por él».
  - Decir que no pide un motivo, que ella lee.
- **En su página**: cómo va lo que pidió, y cancelarlo. La respuesta se ve 7 días (una devolución aceptada, mientras el paquete espera). Si tiene los avisos activados, le llega a su celular, siempre: es la respuesta a algo que pidió (`AvisosVendedor::SIEMPRE`). Una pendiente de cada cosa por paquete: si pide otra vez, vale lo nuevo y la campana no se llena.
- Si alguien corrige el celular con «Editar», o el paquete se entrega, lo pedido se da por resuelto solo (`SolicitudesPaquete::abierta`).
- `POST /v/{enlace}/paquete/{codigo}/pedir` (10 por minuto). Sin JavaScript también sirve.
- La migración `create_solicitudes_paquete_table` crea la tabla vacía. `SolicitudesPaqueteTest`.
