# Reporte del mes de la vendedora

Desde el 22 de diciembre, a pedido de Franz («la pestaña mes, ¿puede ser como un reporte real, completo?»), con las opciones recomendadas (1A y 2A): «Mi mes», en la página de cada vendedora, es un reporte del mes que elija, y se descarga en PDF y en Excel. Lo lleva `App\Services\ReporteVendedora`.

- **Qué trae**: cuántos dejó y cuántos ya se entregaron, con el porcentaje; la comparación con el mes anterior; recogidos en la oficina, a domicilio, por entregar, los que pasaron el plazo y los devueltos; en cuántos días los recogen sus clientes, en promedio; semana por semana (de lunes a domingo); los que esperan a su cliente, el que más lleva primero, con «Recordarle» desde los 7 días; sus mejores clientes (desde 2 paquetes, hasta 5); lo que pagó ella al dejarlos; y la lista completa.
- **Todo sale de los paquetes que dejó ese mes y de cómo van ahora**: por eso las partes suman lo mismo, y lo mismo que el resumen que le manda la oficina (`ResumenDelMes`, que sigue igual).
- **El mes en curso se compara con el anterior hasta el mismo día** («14 más que en noviembre hasta el día 22»): contra el mes entero saldría siempre perdiendo.
- El promedio de días no cuenta los domicilios (ese día lo ponemos nosotros) y sale con 3 entregas o más. Lo que viajó a otra sucursal cuenta desde que llegó.
- **Sin los celulares de sus clientes**, ni en la pantalla ni en los archivos: se reenvían fácil. «Recordarle» abre el detalle del paquete, donde ya estaba el botón de WhatsApp. **Sin los montos que paga su cliente**. No dice cuánto vendió: el sistema no sabe el precio de sus productos.
- **Elegir el mes**: `?reporte=2026-11#mes`, entre los de «Ver meses anteriores». Sin elegir, el último en que dejó algo.
- **Descargas** (`/v/…/reporte/2026-12.pdf` y `.xlsx`, `ReporteVendedoraController`): con su enlace, sin guardarse en el navegador, 10 por minuto. El PDF lleva su logo y la lista en hoja nueva; con solo las letras que usa (`isFontSubsettingEnabled`) pesa unos 60 KB en vez de casi 1 MB. Con 534 paquetes tarda 1,7 segundos. El Excel tiene una hoja con los números y otra con cada paquete.
- En el Excel, lo escrito es siempre texto (`App\Exports\HojaDeDatos`): un nombre que empieza con «=» sería una fórmula al abrirlo.
- El simulador para grabar también lo muestra; ahí las descargas no hacen nada.
- Lo prueba `ReporteVendedoraTest`.
