<x-filament-widgets::widget>
    <x-filament::section heading="Ranking de usuarios" :description="$etiqueta">
        @if ($filas->isEmpty())
            <p style="opacity:.6; font-size:.9rem;">Sin movimientos en este período.</p>
        @else
            <table style="width:100%; border-collapse:collapse; font-size:.9rem;">
                <thead>
                    <tr style="opacity:.6; font-size:.75rem; text-transform:uppercase;">
                        <th style="text-align:left; padding:.3rem 0;">Usuario</th>
                        <th style="text-align:right; padding:.3rem 0;">Cobrado</th>
                        <th style="text-align:right; padding:.3rem 0;">Registró</th>
                        <th style="text-align:right; padding:.3rem 0;">Entregó</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($filas as $fila)
                        <tr style="border-top:1px solid rgba(255,255,255,.08);">
                            <td style="padding:.4rem 0;">{{ $fila['usuario'] }}</td>
                            <td style="padding:.4rem 0; text-align:right; font-family:monospace;">Bs {{ number_format($fila['cobrado'], 2) }}</td>
                            <td style="padding:.4rem 0; text-align:right;">{{ $fila['registrados'] }}</td>
                            <td style="padding:.4rem 0; text-align:right;">{{ $fila['entregas'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>