<x-filament-widgets::widget>
    <x-filament::section heading="Paquetes en custodia ahora" :description="$c['total'] . ' paquete(s) esperando ser retirados'">
        @php
            $maximo = max(1, collect($c['tramos'])->max('n'));
            $colores = ['#7fae87', '#e8a33d', '#d9822b', '#c9736f'];
        @endphp

        @foreach ($c['tramos'] as $i => $tramo)
            <div style="margin-bottom:.6rem;">
                <div style="display:flex; justify-content:space-between; font-size:.85rem; margin-bottom:.2rem;">
                    <span>{{ $tramo['etiqueta'] }}</span>
                    <span style="font-family:monospace; font-weight:600;">{{ $tramo['n'] }}</span>
                </div>
                <div style="height:.5rem; border-radius:.25rem; background:rgba(255,255,255,.08); overflow:hidden;">
                    <div style="height:100%; width:{{ round($tramo['n'] / $maximo * 100) }}%; background:{{ $colores[$i] }};"></div>
                </div>
            </div>
        @endforeach

        <div style="margin-top:1rem; padding:.75rem 1rem; border-radius:.5rem; border:1px solid rgba(232,163,61,.45); background:rgba(232,163,61,.10);">
            <div style="font-size:.75rem; opacity:.7; text-transform:uppercase; letter-spacing:.05em;">Recargos acumulados por cobrar</div>
            <div style="font-family:monospace; font-size:1.4rem; font-weight:700; color:#e8a33d;">Bs {{ number_format($c['recargo_por_cobrar'], 2) }}</div>
            <div style="font-size:.75rem; opacity:.6;">Lo que se cobraría hoy si todos retiraran ahora</div>
        </div>

        @if ($c['mas_viejos']->count() > 0)
            <div style="margin-top:1rem; font-size:.75rem; opacity:.7; text-transform:uppercase; letter-spacing:.05em;">Los más antiguos</div>
            <table style="width:100%; border-collapse:collapse; font-size:.85rem; margin-top:.25rem;">
                @foreach ($c['mas_viejos'] as $p)
                    <tr style="border-bottom:1px solid rgba(255,255,255,.08);">
                        <td style="padding:.3rem 0; font-family:monospace;">{{ $p['codigo'] }}</td>
                        <td style="padding:.3rem .5rem;">{{ $p['destinatario'] }}</td>
                        <td style="padding:.3rem .5rem; font-family:monospace;">{{ $p['casillero'] ?: '—' }}</td>
                        <td style="padding:.3rem 0; text-align:right;">{{ $p['dias'] }} d</td>
                        <td style="padding:.3rem 0; text-align:right; font-family:monospace; color:#e8a33d;">
                            {{ $p['recargo'] > 0 ? 'Bs ' . number_format($p['recargo'], 2) : '' }}
                        </td>
                    </tr>
                @endforeach
            </table>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>