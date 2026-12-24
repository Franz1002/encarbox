<x-filament-panels::page>
    <div wire:poll.5s style="display:grid;gap:1.5rem">
        @if ($sorteo === null)
            <x-filament::section>
                Todavía no hay ningún sorteo. Toca «Abrir inscripciones» para empezar.
            </x-filament::section>
        @else
            <x-filament::section>
                <x-slot name="heading">{{ $sorteo->abierto ? 'Inscripciones abiertas' : 'Inscripciones cerradas' }}</x-slot>
                <x-slot name="description">{{ $enJuego->count() }} en la ruleta · {{ $ganadores->whereNull('anulado_at')->count() }} ganadores. Un celular entra una sola vez.</x-slot>
                <label style="display:flex;gap:.6rem;align-items:center;margin-bottom:.8rem">
                    <x-filament::input.checkbox wire:click="alternarParaTodos" :checked="$sorteo->para_todos" />
                    <span>Participan también los que no son clientes, con la misma probabilidad de ganar</span>
                </label>
                <label style="display:flex;gap:.6rem;align-items:center">
                    <x-filament::input.checkbox wire:click="alternarNumero" :checked="$sorteo->numero_completo" />
                    <span>Mostrar el celular completo en el live (sin marcar, solo los últimos 4)</span>
                </label>
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">Ganadores</x-slot>
                @forelse ($ganadores as $g)
                    <div wire:key="g{{ $g->id }}" style="display:flex;flex-wrap:wrap;gap:.4rem 1rem;align-items:center;padding:.55rem 0;border-top:1px solid rgba(128,128,128,.25)">
                        <strong style="min-width:5.5rem">{{ $g->premio }}</strong>
                        <span style="flex:1;min-width:11rem">{{ $g->nombre }} · {{ $g->celular(true) }}{{ $g->es_cliente ? '' : ' · no es cliente' }}</span>
                        @if ($g->anulado_at)
                            <x-filament::badge color="gray">Anulado</x-filament::badge>
                        @else
                            @if ($g->avisado_at)
                                <x-filament::badge color="success">Avisado {{ $g->avisado_at->format('H:i') }}</x-filament::badge>
                            @else
                                <x-filament::button size="xs" wire:click="avisar({{ $g->id }})">Confirmar y avisar</x-filament::button>
                            @endif
                            <x-filament::button size="xs" color="gray" wire:click="anular({{ $g->id }})" wire:confirm="{{ str_contains($g->premio, ' + ') ? '¿Anular el canastón de ' . $g->nombre . '? Conserva su vaso y el canastón se sortea de nuevo.' : '¿Anular el premio de ' . $g->nombre . '? Se sortea de nuevo.' }}">Anular</x-filament::button>
                        @endif
                    </div>
                @empty
                    <p>Aquí queda la lista, con su celular, para entregar los premios.</p>
                @endforelse
            </x-filament::section>

            <x-filament::section>
                <x-slot name="heading">En la ruleta</x-slot>
                @forelse ($enJuego as $p)
                    <div wire:key="p{{ $p->id }}" style="display:flex;gap:1rem;align-items:center;padding:.4rem 0;border-top:1px solid rgba(128,128,128,.25)">
                        <span style="flex:1">{{ $p->nombre }} · {{ $p->celular(true) }}{{ $p->es_cliente ? '' : ' · no es cliente' }}</span>
                        <x-filament::button size="xs" color="gray" wire:click="quitar({{ $p->id }})" wire:confirm="¿Quitar a {{ $p->nombre }} de la ruleta?">Quitar</x-filament::button>
                    </div>
                @empty
                    <p>Todavía no hay nadie.</p>
                @endforelse
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>
