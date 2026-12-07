# Mapa liviano

Desde el 7 de diciembre, a pedido de Franz: en su celular (Honor X7b, pantalla muy fina y gráficos modestos), el mapa de Mapbox a veces no llegaba a cargar («No se pudo cargar el mapa de Mapbox. Se muestra el mapa simple.»). También se trababa al acercar o alejar, incluso el simple. En otro celular más simple andaba bien. Lo lleva `public/js/mapa-encarbox.js` (el bloque «mapa liviano»), en todos los mapas.

- Por qué: los dos mapas se dibujan con más puntos que los de la pantalla. El propio va al doble (lo hace Leaflet en las pantallas finas) y el de Mapbox a la finura de la pantalla, casi el triple en ese celular.
- El mapa mide los primeros dibujos del mapa propio. Si dos tardan más de 60 ms (en una computadora son unos pocos), pasa a liviano. También pasa a liviano si Mapbox tarda más de 12 segundos en cargar o no carga en 30.
- En liviano, el mapa propio va a un punto por punto y Mapbox a 1,5. Se ve apenas menos nítido y dibuja de 2 a 4 veces menos. El mapa abierto se vuelve a dibujar en el momento.
- Ese navegador lo recuerda (`localStorage`, `encarbox-mapa-liviano`): la próxima vez abre liviano. Para volver a medir, se borran los datos del sitio. Donde anda bien, no cambia nada.
- Mapbox no tiene una opción para la finura: la lee de `window.devicePixelRatio`, que en liviano se le cambia a 1,5. Leaflet la leyó al cargar, así que al resto no le afecta. Los lienzos de Leaflet llevan su `_update` (el de Leaflet 1.9) con la escala del modo liviano.
- Los dos dedos sobre el mapa son del mapa desde que dice «Cargando el mapa…» (`touch-action: none` en `.mapa-encarbox`, en `mapa-encarbox.css`). Antes, Leaflet lo ponía recién al terminar de armarlo. En el celular lento, un gesto de dos dedos en ese rato agrandaba la página entera y dejaba los botones fuera de la pantalla.
- Probado en un celular simulado (pantalla de 2,75) con el procesador 20 veces más lento: pasó solo a liviano, con la mitad de puntos. Sin hacerlo más lento, no cambió nada. Lo cuida `MapaLivianoTest`.
