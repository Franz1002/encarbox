# Simulador de la página de una vendedora

Desde el 22 de diciembre, a pedido de Franz, para grabar un video de TikTok sobre cómo trabajan con las tiendas virtuales: `encarbox.org/simulador/vendedora`, con la sesión de administradores y caja (`Permisos::REGISTRAR`), como el simulador del chat (mira "Simulador del chat para grabar videos"). Lo lleva `App\Services\SimuladorVendedora`.

- **Es la página de verdad** (`publico/vendedor.blade.php`) con «Tienda Luna», su logo y 11 paquetes inventados: 3 en la oficina, 2 a domicilio y 6 entregados. El de Luis Vargas lleva siempre 7 días: es el del aviso ámbar. Las fechas se cuentan desde hoy, así que sirve cualquier día. Si la página de las vendedoras cambia, esta también.
- **No guarda ni manda nada**: los paquetes se arman en memoria, con números negativos, y la base no se toca. `public/js/simulador-vendedora.js` no deja salir de la página, abrir WhatsApp ni mandar formularios: los celulares son inventados, pero podrían ser de alguien. La pantalla no se apaga mientras se graba.
- Sin lo que estorba al grabar: ni la franja de la demo (por eso no se usa la demo), ni «Instalar», ni la campanita. Los adornos de Navidad y Año Nuevo salen en su fecha, como en la de verdad (a pedido de Franz, para el video de Navidad); con `?sin-fiesta` no salen, para un video que sirva todo el año.
- Las pestañas Pedidos y Recojo se ven, pero no guardan. Desde el menú del navegador se puede agregar a la pantalla de inicio, y así abre sin la barra de direcciones (su propio manifiesto).
- Lo prueba `SimuladorVendedoraTest`.
