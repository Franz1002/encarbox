# Sorteo con ruleta

Desde el 24 de diciembre, a pedido de Franz, para el live de TikTok (@encarbox.cbba): vasos con diseño y, al final, un canastón.

## Lo que se decidió

- **Participan solo los clientes** (1A): quien envió o recibió un paquete con ese celular. A quien no lo es se le contesta con amabilidad que el sorteo es para clientes, y no aparece en la ruleta.
- **También para todos, con una casilla** (el mismo día, a pedido de Franz: había muchos que no eran clientes): «Participan también los que no son clientes». Entran con el nombre de su WhatsApp y ganan con la misma probabilidad. Al marcarla entran los que ese día recibieron «es para clientes», con su confirmación (`ConfirmarInscripcionSorteo`, en la cola). En el panel dice quién «no es cliente».
- **Quien gana un vaso sale de los vasos, pero va por el canastón** (lo pidió Franz durante el live): por el canastón participan todos, menos a quien se le anuló su premio. «Preparar canastón» llena la ruleta con todos sin girarla, para mostrarlo en el live; el segundo toque la gira. Si lo gana uno que tenía vaso, queda «Vaso 3 + Canastón» y le llega el mensaje del canastón; al anularlo, conserva su vaso.
- **Todos los de la ruleta pueden ganar, con la misma probabilidad.** Franz preguntó si se podía poner también a quienes no son clientes sin que pudieran ganar: no se hizo, porque se les haría creer en vivo algo que no es verdad.
- **Se entra escribiendo «encarbox» al WhatsApp del sistema** (2A, 69769192). Al corporativo (62208746) no: esos mensajes no llegan al sistema. Para quien escribió ahí, «Agregar a mano».
- El celular sale completo en la pantalla (lo eligió Franz); la respuesta de WhatsApp y la política de privacidad lo dicen. Se puede cambiar a los últimos 4 en el panel.
- **10 segundos para confirmar** (lo pidió Franz durante el live): sale un nombre y el personal mira si contesta en el chat. «Sí, confirmó» lo hace ganador y recién ahí le escribe el sistema; «No respondió» lo devuelve a la ruleta y el premio se sortea de nuevo; «10 segundos más», porque el live llega con atraso. Al terminar el tiempo no pasa nada solo.

## Cómo funciona

- **WhatsApp → Sorteo** (`App\Filament\Pages\Sorteo`, `Permisos::SORTEO`: administradores y caja): abrir y cerrar inscripciones (al abrir entran los que ya escribieron ese día), agregar a mano, quitar, ganadores, «Enviar mensaje» si no salió, «Anular» (el premio se sortea de nuevo y esa persona no vuelve) y «Sorteo nuevo».
- **La ruleta** (`/sorteo`, `SorteoController`, `public/js/sorteo.js`): aparte del panel, para compartir la pantalla. El ganador lo elige el servidor (`Sorteos::sortear`, con `random_int` y el sorteo bloqueado) y la ruleta solo para en él. «Probar la ruleta» usa nombres inventados y no guarda nada. El canastón sale una sola vez.
- `Sorteos::pideParticipar` acepta la palabra en mayúsculas o minúsculas, mal escrita (hasta dos letras), partida («en carbox») o con su nombre (lo pidió Franz el mismo día). No entra quien pregunta algo («Encarbox, ¿dónde está mi paquete?») ni quien solo saluda («Feliz Navidad, Encarbox»): su nombre se ve en vivo. Esos mensajes, y todos con las inscripciones cerradas, siguen su camino de siempre.
- Va antes que la referencia del domicilio en `ProcesadorWebhook`: si el cliente debía una, «encarbox» no se guarda como su dirección.
- Un celular entra una vez por sorteo (índice único). Las respuestas y los avisos son gratis: el cliente escribió en las últimas 24 horas.

Pruebas: `SorteoTest`.
