# Devoluciones a la vendedora

Desde el 5 de diciembre, a pedido de Franz: un cliente deja en la oficina un producto (no todo su paquete) para devolvérselo a su vendedora. Lo lleva `App\Services\DevolucionesVendedora`.

- Lo que eligió Franz: un interruptor en Registrar, «Es una devolución a la vendedora», con su talón y su comprobante impresos; sin costo, sin plantilla de WhatsApp, al lugar DEVOLUCIONES, y el aviso a la vendedora a mano, desde el WhatsApp de la oficina, con un mensaje corto que se puede cambiar.
- Con el interruptor encendido: el remitente se llama «Quien lo deja» y el destinatario «Vendedora (a quien se le devuelve)», con las sugerencias de vendedores al escribir (su celular se llena solo). Se esconden la tarifa, el pago del remitente, el casillero y «Mandarle el comprobante por WhatsApp».
- Al guardar: tarifa Bs 0, lugar DEVOLUCIONES, sin aviso a la vendedora, sin comprobante por WhatsApp, sin anotar a quien lo deja como vendedor y nada a la caja. Se imprimen el talón y el comprobante («DEVOLUCION A LA VENDEDORA», «Sin costo»).
- En Paquetes, en los tres puntos: «Avisar a la vendedora», con el mensaje escrito («Hola, Stiven Store. Le escribimos de Encarbox: su cliente … nos dejó «…» para devolvérselo. Puede recogerlo en nuestra oficina …, con el número ENB-… y su celular. ¡Gracias!»), que se puede cambiar (hasta 600 letras). «Abrir WhatsApp» abre wa.me (gratis) y «Ya le avisé» lo anota, con quién y cuándo, en todas las devoluciones del mismo recibo (el mensaje las nombra a todas). El filtro «Devoluciones a la vendedora» las junta, y el seguimiento dice si ya se le avisó.
- La vendedora la retira como cualquier paquete, con el número y su celular, sin pagar nada.
- No cuentan para los 7 días sin recoger ni para el plazo de custodia, y DEVOLUCIONES no sale entre los paquetes «fuera» de los casilleros.
- La migración `add_devolucion_vendedora_to_packages_table` suma `devolucion_vendedora`, `devolucion_avisada_at` y `devolucion_avisada_por`. Lo prueba `DevolucionesVendedoraTest`.
