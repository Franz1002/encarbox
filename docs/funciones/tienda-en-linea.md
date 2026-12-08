# Tienda en línea

Desde el 8 de diciembre (etapa 2 de la tienda). La tienda en línea es un sistema aparte (`Franz1002/tienda`, en `tienda.encarbox.org`), con su propia base: vende productos de Encarbox y de vendedoras. Desde aquí, la tienda trae a sus vendedoras para no cargarlas dos veces: su nombre, su celular y su logo. Lo lleva `App\Http\Controllers\TiendaApiController` (`routes/api.php`).

- Lo que eligió Franz (8 de diciembre, con las opciones recomendadas): la tienda consulta a Encarbox (Encarbox no manda nada por su cuenta); solo se lee; en la tienda, el personal busca y elige al vendedor («Traer de Encarbox» o «Unir con Encarbox»), y cada hora la tienda se pone al día sola. El nombre comercial, la página, la mercadería y la comisión siguen siendo de la tienda.
- **Qué sale de aquí**: el número del vendedor (`id`), su nombre, su celular (`+591…`) y la versión de su logo, y el logo mismo (el ícono cuadrado de 512, `LogoVendedor::archivo`). **Nunca** el enlace privado (`/v/…`), los paquetes, los pedidos ni los recojos.
- **La clave**: `TIENDA_TOKEN` en el `.env` del hosting (en la tienda, la misma en `ENCARBOX_TOKEN`). Sin clave, las direcciones no existen (404). Viaja en `Authorization: Bearer …` o en `X-Encarbox-Clave`, como en la impresión. Sin clave en la consulta: 403. Con otra clave: 403 y queda en el registro de accesos como sospechoso («Consulta de la tienda con otra clave», tipo `tienda_clave`), sin la clave.
- **Las direcciones** (POST, para que ninguna caché guarde la respuesta; 60 por minuto, `Cache-Control: no-store`):
  - `POST /api/tienda/vendedores/buscar` con `q`: hasta 20, por el nombre o por 4 o más números del celular. Con menos de 2 letras, ninguno.
  - `POST /api/tienda/vendedores` con `ids` (hasta 200): los que la tienda ya trajo, para ponerse al día. Los que no existen no vienen.
  - `POST /api/tienda/vendedores/{id}/logo`: el PNG; sin logo, 404. La clave se revisa antes de buscar al vendedor: sin ella no se sabe qué números existen.
- Cada vendedor va como `{"id", "nombre", "telefono", "logo", "actualizado"}`; `logo` es la versión (`vendedores.logo`) o `null`: si cambia, la tienda lo vuelve a bajar.
- Sin migraciones: no cambia ninguna tabla.
- Pruebas: `TiendaApiTest`.
