# Hoja de recojo

Desde el 22 de diciembre de 2026, a pedido de Franz: una hoja en blanco para llevar a los recojos y que la vendedora firme cuántos paquetes se le recogieron. Antes tenían unas hojas así, pero no estaban en el sistema (se buscaron ese día en el código, su historia y los documentos).

- Vendedores → **«Hoja de recojo»** (`HojaRecojoController`, `resources/views/pdf/hoja-recojo.blade.php`, ruta `filament.admin.vendedores.hoja-recojo`; administradores y caja, `Permisos::REGISTRAR`). Abre el PDF en otra pestaña; cuántas se imprimen se elige en «Copias».
- Lo que eligió Franz: carta acostada, que se parte en dos por la línea del medio: el **original**, para la oficina, y la **copia**, para la vendedora, como constancia. Datos simples y todo en blanco, para llenar a mano: la fecha, «Nombre o tienda», el total de paquetes y las dos firmas, en las dos mitades.
- En la hoja no dice «vendedora»: también se les recoge a vendedores y a tiendas. Franz eligió «Nombre o tienda» entre varias.
- No lleva datos de nadie y no guarda nada en el sistema: el recojo se marca como siempre, con «Recogido» en Mi ruta (mira "Recojos de los vendedores").
- Sin fondos de color: en la impresora de tinta no salen bien (mira "Etiquetas en blanco").
- Sin migraciones. `HojaRecojoTest`.
