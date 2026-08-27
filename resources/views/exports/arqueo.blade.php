<table>
    <tr>
        <td colspan="7" style="font-size: 16px; font-weight: bold;">ENCARBOX - Arqueo de caja</td>
    </tr>
    <tr>
        <td colspan="7">Del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}</td>
    </tr>
    <tr></tr>
    <tr style="font-weight: bold; background-color: #14806f; color: white;">
        <td>Código</td>
        <td>Fecha</td>
        <td>Remitente</td>
        <td>Destinatario</td>
        <td>Descripción</td>
        <td>Estado</td>
        <td>Costo (Bs.)</td>
    </tr>
    @foreach ($paquetes as $paquete)
        <tr>
            <td>{{ $paquete->codigo }}</td>
            <td>{{ $paquete->created_at->format('d/m/Y H:i') }}</td>
            <td>{{ $paquete->remitente_nombre }}</td>
            <td>{{ $paquete->destinatario_nombre }}</td>
            <td>{{ $paquete->descripcion }}</td>
            <td>{{ ucfirst($paquete->estado) }}</td>
            <td>{{ number_format($paquete->costo_almacenaje, 2) }}</td>
        </tr>
    @endforeach
    <tr></tr>
    <tr style="font-weight: bold;">
        <td colspan="6">TOTAL</td>
        <td>{{ number_format($total, 2) }}</td>
    </tr>
</table>