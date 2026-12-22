# Enviado a otro lugar

Desde el 22 de diciembre, a pedido de Franz: vino una señora a preguntar por un paquete que se había mandado a Quillacollo, y no había ningún registro. Ahora lo que se despacha por una flota o una encomienda, a Quillacollo (mientras no abra) o a otro departamento, queda anotado. Lo lleva `App\Services\EnvioAOtroLugar`.

- Lo que eligió Franz (1A y 2A): al que ya esperaba, el sistema propone cobrarle el almacenaje que debe, y se puede dejar sin cobro; el recién llegado se marca al registrarlo, en cada paquete, sin costo. **Al destinatario no se le avisa nada.**
- **Es solo la constancia**: a dónde fue, con qué flota, el número de guía, qué día salió (puede ser de antes, si se registra después) y quién lo mandó. Estado propio, `enviado`, que no cuenta como entregado.
- **No es un traslado** (mira "Traslados"): allá nadie de Encarbox lo recibe. Cuando abra Quillacollo, lo que va para allá se manda con «¿Dónde lo recoge?», y esto queda para los otros lugares.
- **Al registrar**: la casilla «Se envía a otro lugar (por flota o encomienda)». Se esconden el casillero, la tarifa y el pago del remitente: se guarda en Bs 0 y sin casillero (`CasillerosDelRegistro` lo saltea). Va en el mismo recibo que los demás. El aviso de WhatsApp sale solo para los que se quedan.
- **«Enviar a otro lugar»**, en Paquetes → los tres puntos, para uno que espera en la oficina. Viene con lo que debe; el que llegó hoy, en «Sin cobro». Lo cobrado entra a la caja como almacenaje («Almacenaje de un paquete enviado a Oruro (3 días)»). No se envía uno a domicilio (primero se le quita), una devolución a la vendedora ni uno al que hay que devolverle el domicilio que pagó.
- **Dónde se ve**: Paquetes → Entregados, con «Enviado a Oruro» y el filtro «Solo enviados a otro lugar»; el buscador; Entregar paquete, que dice a dónde fue; el inventario; la página de la vendedora, su reporte y el resumen del mes; el seguimiento web, que le dice al cliente con quién averiguar; y el recibo del remitente. El talón lleva el destino en grande, en el lugar del casillero.
- Los campos ofrecen los lugares de siempre y las flotas que ya se usaron (`<datalist>`).
- En Editar no se le cambia el estado: tiene su fecha y su cobro. Todavía no hay un botón para deshacerlo.
- Lo hacen administradores y caja (`Permisos::REGISTRAR`), y queda en la bitácora («paquetes»).
- La migración `add_enviado_to_packages_table` suma `enviado` al estado y siete columnas vacías. Probada en MariaDB con paquetes guardados, de ida y de vuelta. Lo prueba `EnvioAOtroLugarTest`.
