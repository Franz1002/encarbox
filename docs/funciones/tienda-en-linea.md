# Tienda en línea

Desde el 8 de diciembre (etapa 2 de la tienda). La tienda en línea es un sistema aparte (`Franz1002/tienda`, en `tienda.encarbox.org`), con su propia base: vende productos de Encarbox y de vendedoras. Desde aquí, la tienda trae a sus vendedoras para no cargarlas dos veces: su nombre, su celular y su logo. Lo lleva `App\Http\Controllers\TiendaApiController` (`routes/api.php`). Desde la etapa 3 de la tienda, también le llegan sus pedidos (abajo, «Pedidos de la tienda»).

- Lo que eligió Franz (8 de diciembre, con las opciones recomendadas): la tienda consulta a Encarbox (Encarbox no manda nada por su cuenta); solo se lee; en la tienda, el personal busca y elige al vendedor («Traer de Encarbox» o «Unir con Encarbox»), y cada hora la tienda se pone al día sola. El nombre comercial, la página, la mercadería y la comisión siguen siendo de la tienda.
- **Qué sale de aquí**: el número del vendedor (`id`), su nombre, su celular (`+591…`) y la versión de su logo, y el logo mismo (el ícono cuadrado de 512, `LogoVendedor::archivo`). **Nunca** el enlace privado (`/v/…`), los paquetes, los pedidos ni los recojos.
- **La clave**: `TIENDA_TOKEN` en el `.env` del hosting (en la tienda, la misma en `ENCARBOX_TOKEN`). Sin clave, las direcciones no existen (404). Viaja en `Authorization: Bearer …` o en `X-Encarbox-Clave`, como en la impresión. Sin clave en la consulta: 403. Con otra clave: 403 y queda en el registro de accesos como sospechoso («Consulta de la tienda con otra clave», tipo `tienda_clave`), sin la clave.
- **Las direcciones** (POST, para que ninguna caché guarde la respuesta; 60 por minuto, `Cache-Control: no-store`):
  - `POST /api/tienda/vendedores/buscar` con `q`: hasta 20, por el nombre o por 4 o más números del celular. Con menos de 2 letras, ninguno.
  - `POST /api/tienda/vendedores` con `ids` (hasta 200): los que la tienda ya trajo, para ponerse al día. Los que no existen no vienen.
  - `POST /api/tienda/vendedores/{id}/logo`: el PNG; sin logo, 404. La clave se revisa antes de buscar al vendedor: sin ella no se sabe qué números existen.
- Cada vendedor va como `{"id", "nombre", "telefono", "logo", "actualizado"}`; `logo` es la versión (`vendedores.logo`) o `null`: si cambia, la tienda lo vuelve a bajar.
- La parte de las vendedoras no tiene migraciones: no cambia ninguna tabla.
- Pruebas: `TiendaApiTest`.

## Pedidos de la tienda (etapa 3)

Desde el 8 de diciembre. Lo lleva `App\Services\PedidosTienda`, sobre los pedidos por traer de siempre (mira "Pedidos del vendedor").

- Lo que eligió Franz (8 de diciembre): pasan **todos** los pedidos de la tienda (para retirar en la oficina y a domicilio); **uno por pedido**, aunque tenga productos de varias vendedoras, con la tienda como remitente; llegan **solos al confirmarlos** allá; y el producto lo sigue cobrando la tienda por WhatsApp: aquí no llegan montos y el domicilio se cobra como siempre.
- **La tienda es un vendedor más**: su nombre y su WhatsApp de pedidos (los de la configuración de la tienda), anotado por su celular con `Vendedor::anotar`. Cada pedido queda por traer de ese vendedor: el cliente es el destinatario y «qué es» trae el número del pedido y los productos («T-0001: 2 Polera roja (M), 1 Funda»), para juntar en la oficina lo que va.
- **En la oficina**: «Traer pedidos de un vendedor» en Registrar paquete, eligiendo a la tienda. Desde ahí es un paquete más (el aviso, el domicilio, la ruta, el seguimiento). La tarifa y el casillero se eligen como siempre.
- **El número de la tienda** (`pedidos_vendedor.tienda_pedido`, único) lo identifica: si la tienda lo manda otra vez (lo reintenta cuando no le llega la respuesta), no se anota dos veces; mientras está por traer se pone al día (y cuenta sus 30 días desde ahí); ya registrado, no se toca.
- **Las direcciones** (POST, con la misma clave y el mismo límite que las de los vendedores):
  - `POST /api/tienda/pedidos` con `numero`, `cliente_nombre`, `cliente_celular`, `que_es`, `remitente_nombre` y `remitente_telefono`. Se revisa como un pedido anotado a mano (`PedidosVendedor::revisar`); con algo mal, 422 con `errores` por campo, en palabras. Con 200 por traer de la tienda (`PedidosVendedor::MAXIMO`), uno nuevo no entra.
  - `POST /api/tienda/pedidos/quitar` con `numero`: la tienda lo canceló o lo entregó sin pasar por aquí. Se quita si sigue por traer (revisa y borra en una sola consulta: uno que justo se registró no se borra).
  - `POST /api/tienda/pedidos/estado` con `numeros` (hasta 200, `PedidosTienda::MAX_NUMEROS`): cómo van, para que la tienda se ponga al día cada 10 minutos (y marque «Entregado» lo que se entregó aquí). Solo por su número de la tienda: nunca se pregunta por el número de un paquete, así que no sale nada de los vendedores.
  - Responden `{"pedido": {…}}` (`{"pedidos": […]}` la de estado) con `numero`, `estado` (`por_traer`, `registrado`, `quitado` o `no_esta`), `codigo` (ENB-…, ya registrado) y `paquete`: ya registrado, `clave` y `titulo` del seguimiento (`SeguimientoPaquete::estado`: «Lo esperamos en la oficina», «En camino», «Entregado»…), `entregado_at` y `seguimiento` (el enlace de la página del paquete, que pide los últimos 4 dígitos del celular). Sin montos, sin la dirección y sin quién lo lleva.
- **Lo registrado de la tienda no se olvida**: `PedidosVendedor::olvidarViejos` borra lo registrado de los vendedores a los 30 días, pero no lo de la tienda (`tienda_pedido`): es cómo la tienda encuentra su paquete. Lo que la tienda mandó y nadie registró en 30 días se borra como siempre (la tienda lo ve como `no_esta`).
- La migración `add_tienda_pedido_to_pedidos_vendedor_table` suma la columna vacía. Lo prueba `TiendaApiTest`.
