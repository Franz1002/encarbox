# Recojo grande

Desde el 5 de diciembre, a pedido de Franz: un vendedor trae muchos paquetes (100) y registrarlos en un solo formulario es largo y arriesgado. Lo que eligió Franz: una pantalla aparte, Paquetes → Recojo grande. Lo llevan `App\Services\RecojosGrandes`, `App\Filament\Pages\RecojoGrande` (con `resources/views/filament/pages/recojo-grande.blade.php` y `public/css/recojo-grande.css`) y `CreatePackage` (la tanda).

- «Nuevo recojo grande»: quién los trae (con las sugerencias de vendedores; al elegir uno se llena su celular) y cuántos dice que son (de 1 a 500).
- Cada recojo abierto muestra la cuenta («35 de 100», con los bultos y una barra), los botones «Registrar una tanda de 1 · 5 · 10» y los últimos registrados. Avisa si ya van más de los que dijo. Se pone al día sola cada 10 segundos (si otra persona registra una tanda) y el menú dice cuántos recojos siguen abiertos.
- Una tanda abre Registrar paquete con el remitente del recojo, que no se cambia (el servidor usa el del recojo, mande lo que mande la página), y con 1, 5 o 10 paquetes en blanco. Todo lo de siempre sirve: casillero automático, tarifas de un toque, cámara del celular, pago del remitente. Al guardar: solo sus talones, los avisos de sus destinatarios y vuelve a Recojo grande con «Tanda registrada: 5 paquetes · van 35 de 100».
- Todas las tandas van al mismo recibo (lo pone el primer paquete). Si dos personas guardan tandas a la vez, la fila del recojo queda bloqueada y la segunda espera y usa el mismo recibo. Un recojo terminado no recibe más tandas.
- «Terminar y dar el comprobante» dice cuántos se registraron y cuántos faltan, y deja elegir imprimir el comprobante y mandarlo por WhatsApp. Sale el comprobante con todos los paquetes del recibo, el remitente queda anotado como vendedor y le llega «Recibimos sus paquetes» (si activó los avisos). Sale una sola vez, aunque dos lo toquen a la vez.
- Un recojo sin paquetes se cancela («Cancelar»); uno con paquetes, se termina.
- La migración `create_recojos_grandes_table` crea la tabla `recojos_grandes`. Lo prueba `RecojoGrandeTest`.
