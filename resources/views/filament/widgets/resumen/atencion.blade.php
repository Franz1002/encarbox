<x-filament-widgets::widget>
    <x-filament::section heading="Atención" description="Lo que conviene revisar">
        @php
            $colores = ['ok' => '#7fae87', 'info' => '#94a3b8', 'warn' => '#e8a33d'];
        @endphp

        @foreach ($items as $item)
            <div style="display:flex; align-items:flex-start; gap:.6rem; padding:.4rem 0; border-bottom:1px solid var(--eb-border);">
                <span style="flex:none; margin-top:.4rem; width:.6rem; height:.6rem; border-radius:50%; background:{{ $colores[$item['estado']] }};"></span>
                <div style="font-size:.9rem;">
                    {{ $item['texto'] }}
                    @if ($item['url'])
                        <a href="{{ $item['url'] }}" style="margin-left:.4rem; color:var(--eb-accent); font-size:.8rem;">Ver</a>
                    @endif
                </div>
            </div>
        @endforeach
    </x-filament::section>
</x-filament-widgets::widget>