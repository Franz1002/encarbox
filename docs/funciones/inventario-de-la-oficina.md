# Inventario de la oficina

Desde el 28 de noviembre, a pedido de Franz (Franz1002/encarbox#51): Casilleros → Inventario (`App\Filament\Pages\Inventario`, debajo de Casilleros en el menú). Se elige qué se revisa (toda la oficina, una fila o un casillero), se para frente a cada casillero y se escanean los talones de lo que hay ahí, uno detrás de otro, con la cámara en continuo o con un lector USB. Lo lleva `App\Services\Inventarios`.

- Lo que eligió Franz, con las opciones recomendadas: lo hacen administradores y caja (`Permisos::CASILLEROS`); «Pasar a B4» pregunta antes, con «Reimprimir su talón» marcada, como «Cambiar casillero»; lo que falta solo se muestra (con «Ver el paquete» y «Anotar incidencia»), sin anotar nada solo; y sin recordatorio: la pantalla dice cuándo se revisó cada fila.
- Lo que dice en el momento: bien (en su casillero), en otro casillero («el sistema decía C8», con «Pasar a B4»), qué falta escanear y qué no debería estar en la oficina (entregado, en ruta, un talón que no es de ningún paquete). Lo que va en ruta no se espera: no está en la oficina, aunque su lugar lo espere.
- Nada cambia sin que alguien lo confirme: escanear solo anota lo leído. «Pasar a» es «Cambiar casillero», que ya queda en la bitácora.
- Cada persona tiene a lo sumo uno sin terminar; dos personas pueden hacer filas distintas a la vez. Sin el mueble armado, solo de toda la oficina. Al terminar queda su resumen, con quién lo hizo y cuándo; los terminados se guardan un año.
- La cámara en continuo es la de «Escanear el talón» (`public/js/escanear-talon.js`).
- La migración `create_inventarios_table` crea las tablas vacías. Lo prueba `InventarioTest`.
