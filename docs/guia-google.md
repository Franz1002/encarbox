# Aparecer en Google

Guía para Franz (27 de noviembre de 2026). El sitio ya está listo por dentro (mira el final). Faltan dos cosas que se hacen a mano, una sola vez, con la cuenta de Google de Encarbox:

1. Registrar el sitio en **Google Search Console**: así Google lo lee entero y se ve con qué búsquedas aparece.
2. Crear la **ficha de Encarbox en Google Maps** (el «Perfil de Empresa»): es lo que más ayuda cuando alguien busca «encomiendas Cochabamba» desde el celular.

Haz primero la 1 y después la 2. Ninguna toca el sistema.

## 1. Google Search Console

**Registrar el sitio:**

1. Entra a https://search.google.com/search-console con la cuenta de Google de Encarbox.
2. Toca «Agregar propiedad» y elige **Dominio** (el cuadro de la izquierda). Escribe `encarbox.org` y toca «Continuar».
3. Google muestra un texto que empieza con `google-site-verification=`. Cópialo entero y deja esa pestaña abierta.

**Demostrar que el dominio es tuyo, en Hostinger:**

4. En otra pestaña, entra a hPanel y busca la zona DNS de encarbox.org (Dominios → encarbox.org → DNS / Nameservers).
5. Agrega un registro:
   - Tipo: **TXT**
   - Nombre: **@**
   - Valor: el texto que copiaste de Google
   - TTL: el que viene
6. Guarda. No borres ni cambies los otros registros.
7. Vuelve a la pestaña de Search Console y toca «Verificar». Si dice que todavía no lo encuentra, espera unos minutos y vuelve a tocar. A veces tarda unas horas.

**Ya verificado:**

8. En el menú de la izquierda, «Sitemaps»: escribe la dirección entera, `https://encarbox.org/sitemap.xml`, y toca «Enviar». Tiene que decir «Correcto», con 9 páginas descubiertas. Con solo `sitemap.xml` dice «Dirección de sitemap no válida»: en una propiedad de tipo Dominio va la dirección entera (le pasó a Franz el 27 de noviembre). Ya enviado, no hace falta enviarlo de nuevo: Google lo vuelve a leer solo.
9. Arriba, en el buscador de Search Console («Inspeccionar cualquier URL»), escribe `https://encarbox.org` y, cuando cargue, toca «Solicitar indexación».

En unos días, «Rendimiento» empieza a mostrar con qué búsquedas apareció el sitio y cuántas personas entraron.

La demo (`demo.encarbox.org`) entra en la misma propiedad, pero Google no la guarda: el sistema le dice que no la mire.

## 2. La ficha en Google Maps

1. Entra a https://business.google.com con la misma cuenta y toca «Agregar tu empresa» (o «Administrar ahora»).
2. **Nombre:** `Encarbox`. Solo el nombre: Google pide que no lleve palabras de más («Encarbox encomiendas Cochabamba»), y si las lleva puede suspender la ficha.
3. **Categoría principal:** escribe «mensajería» o «paquetería» y elige la que más se parezca. Después, en «Categorías adicionales», agrega otras si aparecen, como «servicio de entrega» o «almacén».
4. **¿Tiene un local que los clientes pueden visitar?** Sí: Calle Colombia #235, entre Baptista y España, Cochabamba. Mueve el pin hasta la puerta de la oficina.
5. **Teléfono:** 62208746. **Sitio web:** `https://encarbox.org`.
6. **Horario:** lunes a viernes de 8:00 a 19:00, y sábados de 7:00 a 17:00.
7. **Verificación:** Google te pide demostrar que el local es tuyo. Según lo que ofrezca, puede ser un video corto que muestre el letrero, el local por dentro y que tienes las llaves, o un código. Haz lo que te pida.
8. Ya verificada, completa la ficha:
   - **Fotos:** el frente con el letrero, el mostrador, el mueble de casilleros y el personal con el polo. Con fotos, la ficha sale más arriba.
   - **Descripción:** puedes usar esta:

     > Encarbox guarda encomiendas y paquetes en Cochabamba. Deje su paquete en nuestra oficina de la calle Colombia #235: avisamos al destinatario por WhatsApp y lo recoge en la oficina, o se lo llevamos a domicilio. Para vendedores de Facebook, Instagram y TikTok: recibimos sus pedidos, los guardamos y los entregamos a cada cliente. Almacenaje desde Bs 3 por 7 días. Entrega a domicilio desde Bs 18.

9. **Reseñas:** es lo que más pesa. Pide a los clientes contentos que dejen una reseña: en la ficha está «Pedir reseñas», que te da un enlace para pasarles por WhatsApp. Responde cada reseña, también las malas, con calma.

**El mismo nombre, dirección y teléfono en todos lados.** La página de Facebook, el Instagram y el TikTok tienen que decir lo mismo que la ficha y el sitio («Encarbox», «Calle Colombia #235, Cochabamba», «62208746»). Así Google se da cuenta de que son el mismo negocio.

## Lo que ya hace el sistema

- `https://encarbox.org/robots.txt` le dice a Google qué no mirar: el panel, la página privada de cada vendedor y la de cada paquete. Al final dice dónde está el mapa del sitio.
- `https://encarbox.org/sitemap.xml` es el mapa del sitio: las 9 páginas públicas, con la fecha de su último cambio. Edge puede mostrarlo sin las fechas (lo traduce y lo cambia): para verlo tal cual, `view-source:https://encarbox.org/sitemap.xml`.
- Cada página tiene su título y su descripción para Google, con las búsquedas de la gente: encomiendas, entrega a domicilio, tiendas en línea y guardar productos.
- Debajo del título de cada página va una línea con esas mismas palabras («Encomiendas, almacenaje y entregas a domicilio en Cochabamba»).
- Por dentro, la ficha del negocio: la dirección, el horario, el teléfono, la ubicación, los servicios con su precio desde y el nombre del sitio. Para revisarla: https://search.google.com/test/rich-results con `https://encarbox.org`. Tiene que decir que encontró una «Empresa local».
- La demo está cerrada entera para los buscadores.
