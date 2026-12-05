# La tablet del mostrador

Desde el 1 de diciembre, a pedido de Franz (Franz1002/encarbox#67): una tablet que no se usaba, en el mostrador, para que los clientes que esperan vean el domicilio con la promoción, cómo pedirlo y las redes. `encarbox.org/mostrador`, sin sesión. Lo lleva `App\Services\PantallaMostrador`.

- Lo que pidió Franz: que llame la atención, cambiando cada 10 a 15 segundos, y el domicilio entre Bs 10, 15 y 20, como promoción. Pasa sola, una pantalla cada 12 segundos (`SEGUNDOS`) y 15 las de un QR (`SEGUNDOS_QR`), con su barra arriba, como las historias de las redes:
  - el domicilio, con el precio de cada tramo. Con una promoción encendida, el de la promoción, tachando el de siempre, y «Más el almacenaje de su paquete»: la tablet nunca promete un precio que «Cobrar» no sugiere. Con «Sin micros», Bs 10, 15 y 20;
  - cómo pedirlo desde el WhatsApp del aviso, con un celular animado;
  - síganos (TikTok, o la red que haya), con su QR;
  - el video de cómo viaja un paquete, de a 15 segundos por vuelta, siguiendo donde quedó;
  - para vendedores, con el QR a su página del sitio;
  - y la reseña en Google, con su QR. Una red o la reseña sin dirección en `config/encarbox.php` no tiene pantalla.
- Tocarla la detiene 30 segundos («En pausa»), para escanear un QR con calma; otro toque la sigue. La pantalla no se apaga mientras está abierta (si el navegador lo permite). Cada 5 minutos pregunta si cambió algo (`/mostrador/version`: una promoción, los precios o el diseño) y, si cambió, se vuelve a cargar; sin internet sigue con lo que tiene. Si no está instalada como app, ofrece «Pantalla completa».
- Se instala como app en pantalla completa (su manifiesto, `/mostrador/manifiesto`, con `display: fullscreen`). Su service worker (`public/sw-mostrador.js`, alcance `/mostrador`) pide siempre primero la de ahora y guarda una copia de lo que usa: si un día se abre sin internet, muestra la última.
- No muestra datos de nadie, va sin buscadores (robots.txt y `noindex`) y fuera del contador de visitas: es la tablet, no un visitante. Sus QR al sitio llevan `utm_source=mostrador`: en «Visitas del sitio» se ve cuántos escanearon desde la tablet («Tablet del mostrador»).
- Los videos que graben Franz y los socios se suman en `PantallaMostrador::VIDEOS`.
- Lo prueba `PantallaMostradorTest`.
