<x-filament-widgets::widget>
    <x-filament::section heading="Mejores remitentes" :description="$etiqueta">
        @if ($filas->isEmpty())
            <p style="opacity:.6; font-size:.9rem;">Sin paquetes en este período.</p>
        @else
            <table style="width:100%; border-collapse:collapse; font-size:.9rem;">
                <thead>
                    <tr style="opacity:.6; font-size:.75rem; text-transform:uppercase;">
                        <th style="text-align:left; padding:.3rem 0;">Remitente</th>
                        <th style="text-align:right; padding:.3rem 0;">Paquetes</th>
                        <th style="text-align:right; padding:.3rem 0;">Costo registrado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($filas as $fila)
                        <tr style="border-top:1px solid rgba(255,255,255,.08);">
                            <td style="padding:.4rem 0;">
                                {{ $fila->nombre }}
                                <span style="opacity:.5; font-size:.8rem; font-family:monospace;">{{ $fila->remitente_telefono }}</span>
                            </td>
                            <td style="padding:.4rem 0; text-align:right;">{{ $fila->paquetes }}</td>
                            <td style="padding:.4rem 0; text-align:right; font-family:monospace;">Bs {{ number_format((float) $fila->costo, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>