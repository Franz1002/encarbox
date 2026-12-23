# Enviar a domicilio a mano

Desde el 23 de diciembre, a pedido de Franz: un cliente llamó al corporativo y mandó su ubicación para que le lleven el paquete. Antes, el domicilio solo se armaba cuando el cliente tocaba «Quiero domicilio» y mandaba su ubicación por WhatsApp. Ahora el personal lo arma desde el sistema, sin que el cliente lo repita. Lo lleva `App\Services\DomicilioAMano` y la pantalla `App\Filament\Pages\EnviarADomicilio`.

- Lo que eligió Franz: la ubicación por **mapa o enlace** (el precio sugerido sale de la distancia por calle), y **él elige cada vez** entre mandarle el QR o dejarlo para pagar en la puerta.
- **Dónde se abre**: «Enviar a domicilio» en Paquetes (los tres puntos) y en el panel del cliente dentro de Conversaciones («A domicilio»). Solo para un paquete que espera en la oficina, con celular, que todavía no es domicilio (`DomicilioAMano::sePuede`). Administradores y caja (`Permisos::COBRAR`).
- **La pantalla** (`/admin/enviar-a-domicilio?paquete=ID`): un mapa (el propio, `mapa-encarbox.js`; `public/js/enviar-domicilio.js`) donde se marca el punto tocándolo, con el GPS o pegando el enlace de Google Maps que mandó el cliente. Al marcar, el precio sugerido se pide a `CotizarDomicilioPanelController` (`POST enviar-domicilio/cotizar`, `CotizarDomicilio::paraElPanel`): el domicilio por la distancia por calle y el almacenaje, por separado. El monto del domicilio se prellena y se puede cambiar. Debajo, la referencia.
- **Cómo lo arma** (`DomicilioAMano::armar`): pone el paquete en el flujo del domicilio («esperando_ubicacion»), guarda la ubicación (`MarcarUbicacion::guardar`) y arma el cobro (`CobroDomicilio::cobrar` con el monto que puso el personal → «esperando_pago», con domicilio + almacenaje). Después:
  - **QR**: le manda el cobro por WhatsApp (`CobroWhatsapp::enviar`). Si pasaron 24 h sin que escriba, queda para enviarlo a mano desde el Mapa de domicilios.
  - **En la puerta**: marca el cobro como enviado (`domicilio_cobro_enviado_at`) para que se pueda asignar repartidor y cobrar al entregar (`CobroDomicilio::seCobraEnLaPuerta`).
  - Sin costo (raro): queda pagado y listo para programar.
- Queda en la **bitácora** («cobros»). Después sigue como cualquier domicilio: se ve en el **Mapa de domicilios**, se asigna repartidor y se entrega.
- **Reusa** todo lo que ya existe (ubicación, precio por calle, cobro, QR, cobrar en la puerta): no cambia ninguna regla del domicilio. Sin migraciones.
- Lo prueba `DomicilioAManoTest`. En el navegador: el mapa, el precio, el monto prellenado y armar un domicilio para pagar en la puerta.
