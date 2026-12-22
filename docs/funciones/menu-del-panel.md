# El menú del panel

Desde el 21 de diciembre de 2026, a pedido de Franz («arriba lo que más se usa y abajo lo que casi no»). Eligió la propuesta A, con WhatsApp arriba y Caja abajo.

- **Arriba, sin grupo, lo de todos los días**: Inicio, Entregar paquete, Paquetes (con Retiro en oficina, A domicilio, En ruta, Entregados, Recojo grande y Ayudar a registrar), Mapa de domicilios (salió del grupo Domicilios, que ya no existe), Vendedores (con Solicitudes y Etiquetas en blanco) y Mi ruta.
- **Después, los grupos, en este orden**: WhatsApp (Conversaciones, Respuestas rápidas, No quieren avisos, desde el 22 de diciembre y solo para administradores, Costos y límite y, solo en la demo, Simular cliente), Caja (Caja ahora, Cierre de caja y el Libro de caja, que estaba en Reportes) y Reportes (Resultado del mes, desde el 22 de diciembre y solo para administradores, Reporte de domicilios, Calificaciones, Visitas del sitio e Incidencias, que todavía no se usaba).
- **Abajo, cerrados al abrir**: Configuración (lo que se arma una vez y se cambia cuando hace falta: Casilleros con Inventario, Impresora, Zonas y precios, Promociones, QR de cobro, Uso de mapas, Sucursales y Usuarios) y Seguridad (Accesos, Bitácora y Errores, del superusuario). Se abren con un toque; Filament recuerda en cada navegador si se dejaron abiertos.
- Cambió el orden, no los permisos: cada uno sigue viendo solo lo suyo (el repartidor, Mi ruta).
- Dónde está: el orden de los grupos y cuáles empiezan cerrados, en `AdminPanelProvider` (`navigationGroups`); el de cada entrada, en su `$navigationGroup` y `$navigationSort`. `Mi ruta` hereda del Mapa: va con su propio orden (5) para que al administrador Inicio le quede primero, que es lo que abre al entrar.
- `MenuPanelTest` fija el orden; `CajaAhoraTest`, el grupo Caja.
