# Resultado del mes

Desde el 22 de diciembre de 2026, a pedido de Franz (salió de la revisión general): Reportes → «Resultado del mes» (`/admin/resultado-del-mes`), cuánto entró, cuánto se gastó y cuánto quedó. La cuenta es de `App\Services\ResultadoDelMes`; la página, `App\Filament\Pages\ResultadoMes`.

- **Los retiros no bajan la ganancia** (1A): se muestran aparte. Un socio que se lleva plata no es un gasto del negocio. Se suman los anotados con «Anotar salida» y lo que se saca al cerrar la caja («¿Sacas plata al cerrar?»), que va en el cierre y no en el libro.
- **Solo administradores** (2A, `Permisos::VER_REPORTES`): el de una sucursal ve la suya; el general, la que elige arriba o todas, con una tabla «Por sucursal» si hay más de una.
- **El WhatsApp va aparte y no se resta**: «el dinero de WhatsApp no va con el dinero de la caja o de la banca, eso lo está pagando un socio». Lo que cobró Meta ese mes sale solo de `CostosWhatsapp::delMes`. Es uno para toda la empresa: lo ve el general mirando «Todas».
- **Entró**: el almacenaje, los domicilios (menos los devueltos) y los ajustes de cobros. **Gastos**: por categoría, con sus correcciones (`Movimiento::esSalida`). Va por la fecha de cada movimiento en el libro, como el Excel del contador: los dos dicen lo mismo (el total del Excel es la ganancia menos los retiros anotados). Inicio puede dar otro número en un mes con ajustes, porque ahí un ajuste cuenta en el día del cobro que corrige.
- **Los gastos se anotan desde el 21 de diciembre**: los meses de antes, y diciembre, avisan que la ganancia de verdad fue menor. El primer mes completo es enero de 2027.
- Abajo, los últimos 6 meses para comparar. Se puede elegir hasta 24 meses atrás (`?mes=2027-01`).
- Sin migraciones. `ResultadoDelMesTest`.
