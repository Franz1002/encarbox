# Resultado del mes

Desde el 22 de diciembre de 2026, a pedido de Franz: Reportes → «Resultado del mes» (`/admin/resultado-del-mes`), lo que entró y lo que salió de la caja y del QR. La cuenta es de `App\Services\ResultadoDelMes`; la página, `App\Filament\Pages\ResultadoMes`.

- **No es la ganancia del negocio, y no la llama así**: los sueldos y otros pagos se hacen con plata de afuera y los lleva el contador. Franz: «lo que yo solo quiero en el sistema es el dinero que van a sacar de la caja o del QR bancario nada más». Si más adelante se pagan sueldos con plata de la caja, se anotan como un gasto más. La primera versión, de unas horas antes, decía «Ganancia» y separaba por categoría.
- **Queda**: lo que entró menos los gastos. Los gastos y los retiros se ven uno por uno con «Ver los N» (`SalidasCaja::lista`, ya corregidos).
- **Los retiros van aparte, sin restar** (1A): los anotados con «Anotar salida» y lo que se saca al cerrar la caja («¿Sacas plata al cerrar?»), que va en el cierre y no en el libro.
- **Solo administradores** (2A, `Permisos::VER_REPORTES`): el de una sucursal ve la suya; el general, la que elige arriba o todas, con una tabla «Por sucursal» si hay más de una.
- **El WhatsApp va aparte y no se resta**: lo paga un socio, no sale de la caja ni del banco. Lo que cobró Meta ese mes sale solo de `CostosWhatsapp::delMes`. Es uno para toda la empresa: lo ve el general mirando «Todas».
- **Entró**: el almacenaje, los domicilios (menos los devueltos) y los ajustes de cobros. Va por la fecha de cada movimiento en el libro, como el Excel del contador (su total es lo que queda aquí menos los retiros anotados). Inicio puede dar otro número en un mes con ajustes, porque ahí un ajuste cuenta en el día del cobro que corrige.
- Los gastos y retiros se anotan desde el 21 de diciembre: diciembre y los meses de antes lo avisan.
- Abajo, los últimos 6 meses. Se puede elegir hasta 24 meses atrás (`?mes=2027-01`).
- Sin migraciones. `ResultadoDelMesTest`.
