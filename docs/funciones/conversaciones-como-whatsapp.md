# Conversaciones como WhatsApp

Desde el 28 de noviembre, a pedido de Franz (Franz1002/encarbox#55): WhatsApp → Conversaciones se ve y se usa como WhatsApp.

- Lo que mandan los clientes (fotos, stickers, audios, videos y documentos, hasta 16 MB) se baja de Meta en la cola (`App\Jobs\GuardarArchivoWhatsapp`) y se ve dentro del chat. Queda privado en `storage/app/private/whatsapp` (`App\Services\WhatsApp\ArchivosWhatsapp`) y se ve por una ruta con sesión, `filament.admin.whatsapp.archivo` (`WhatsappArchivoController`, con `Permisos::CONVERSACIONES`; lo que no es una imagen, un audio, un video o un PDF se baja como archivo, sin abrirse en el navegador). Se borra solo a los 90 días, no va al Drive (el respaldo lo salta) y la demo lo vacía al reiniciarse.
- Las reacciones pegadas a su mensaje, la cita del mensaje al que responde, «Reenviado» y las palomitas (enviado, entregado y leído en azul); «No llegó» en rojo, con el motivo.
- El texto de verdad de las plantillas (se le pide a Meta una vez por día, `App\Services\WhatsApp\PlantillasTexto`), con su PDF y sus botones; los botones de lo que manda el sistema; la ubicación con Google Maps y los contactos.
- El nombre del cliente en su WhatsApp («en su WhatsApp: Mari 🌸», `whatsapp_mensajes.perfil`; lo manda Meta con cada mensaje), también para buscar. La campana y el aviso al celular usan el nombre de sus paquetes y, sin paquete, el número: Franz lo vio el 30 de noviembre y lo prefirió así.
- Al abrir una conversación, sus mensajes quedan leídos en WhatsApp (las palomitas azules del cliente), una vez por mensaje (`App\Jobs\MarcarLeidoWhatsapp`).
- Mandar una foto (derecha, achicada a 2.048 px y sin los datos de la cámara) o un documento de hasta 10 MB, con el 📎 o la cámara, dentro de las 24 horas.
- La lista (desde el 5 de diciembre, a pedido de Franz: con tantos avisos por día, las 80 más recientes dejaban afuera los chats antiguos): arriba, «Todos», «No leídos» (la regla del número del menú) y «Le escribieron» (los que mandaron algo alguna vez, sin los que solo recibieron avisos), cada uno con cuántos hay; y al final, «Ver más conversaciones», que suma otras 80 (`Conversaciones::lista($buscar, $filtro, $cuantos)` y `cuentas()`). El buscador busca dentro del filtro elegido. Lo prueba `ConversacionesFiltrosTest`.
- **Las respuestas rápidas (⚡) se quitaron el 23 de diciembre**: a Franz le parecieron innecesarias (eligió 1A, la pantalla y el botón del chat). La tabla `respuestas_rapidas` sigue, con los textos que escribieron, sin que nada la use. Si se quieren de vuelta, el código está en git, antes de ese cambio.
- La migración `add_conversacion_whatsapp` suma las columnas del archivo y del perfil a `whatsapp_mensajes`.
- Lo prueba `ConversacionesWhatsappTest`.
