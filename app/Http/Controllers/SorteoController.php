<?php

namespace App\Http\Controllers;

use App\Models\Bitacora;
use App\Models\Sorteo;
use App\Models\SorteoParticipante;
use App\Services\SesionInactiva;
use App\Services\Sorteos;
use App\Services\WhatsApp\CloudApi;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * La pantalla de la ruleta (encarbox.org/sorteo), la que se comparte en el live: aparte del panel, para que no se vea
 * nada más. El ganador lo elige el servidor (App\Services\Sorteos) y la ruleta para en él.
 */
class SorteoController extends Controller
{
    public function pantalla(): Response
    {
        $this->revisar();
        SesionInactiva::marcar();

        return response()
            ->view('sorteo.pantalla', ['numero' => Telefono::corto('+' . config('encarbox.sitio.whatsapp_sistema'))])
            ->header('Cache-Control', 'no-store')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function estado(): JsonResponse
    {
        $this->revisar();

        return response()->json($this->datos(Sorteos::actual()))->header('Cache-Control', 'no-store');
    }

    public function sortear(Request $request): JsonResponse
    {
        $this->revisar();
        SesionInactiva::marcar();

        $premio = $request->validate(['premio' => ['required', 'in:' . Sorteos::VASO . ',' . Sorteos::CANASTON]])['premio'];
        $sorteo = Sorteos::actual();
        $salio = $sorteo ? Sorteos::sortear($sorteo, $premio) : null;

        if ($salio === null) {
            return response()->json(['error' => 'No hay a quién sortear: no quedan participantes o el canastón ya salió.'], 422);
        }

        Bitacora::anotar('ajustes', "Sorteó «{$salio['premio']}» entre {$salio['participantes']->count()} participantes", $salio['ganador']);

        return response()->json([
            // La lista con la que se sorteó: la ruleta gira con esos, ni uno más ni uno menos
            'participantes' => $salio['participantes']->map(fn (SorteoParticipante $p): array => $this->fila($p, $sorteo))->all(),
            'ganador' => $this->fila($salio['ganador'], $sorteo) + ['premio' => $salio['premio']],
        ]);
    }

    /** «No respondió»: vuelve a la ruleta y el premio se sortea de nuevo. */
    public function devolver(SorteoParticipante $participante): JsonResponse
    {
        $this->revisar();
        SesionInactiva::marcar();
        $premio = $participante->premio;

        if (! Sorteos::devolver($participante)) {
            return response()->json(['error' => 'Ya estaba confirmado.'], 422);
        }

        Bitacora::anotar('ajustes', "No respondió en el sorteo: volvió a la ruleta ({$premio})", $participante);

        return response()->json(['listo' => true]);
    }

    /** «Sí, confirmó» (lo toca el personal): recién ahí se le escribe al ganador. */
    public function avisar(SorteoParticipante $participante, CloudApi $api): JsonResponse
    {
        $this->revisar();

        return response()->json(['avisado' => Sorteos::avisar($participante, $api)]);
    }

    private function revisar(): void
    {
        abort_unless(Permisos::puede(Permisos::SORTEO), 403);
    }

    private function fila(SorteoParticipante $p, Sorteo $sorteo): array
    {
        return ['id' => $p->id, 'nombre' => $p->nombre, 'celular' => $p->celular($sorteo->numero_completo)];
    }

    private function datos(?Sorteo $sorteo): array
    {
        if ($sorteo === null) {
            return ['hay' => false, 'abierto' => false, 'para_canaston' => [], 'participantes' => [], 'ganadores' => []];
        }

        return [
            'hay' => true,
            'abierto' => $sorteo->abierto,
            'para_canaston' => $sorteo->participantes()->paraCanaston()->orderBy('id')->get()->map(fn ($p): array => $this->fila($p, $sorteo))->all(),
            'participantes' => $sorteo->participantes()->enJuego()->orderBy('id')->get()->map(fn ($p): array => $this->fila($p, $sorteo))->all(),
            'ganadores' => $sorteo->participantes()->whereNotNull('gano_at')->whereNull('anulado_at')->orderByDesc('gano_at')->orderByDesc('id')->get()
                ->map(fn ($p): array => $this->fila($p, $sorteo) + ['premio' => $p->premio])->all(),
        ];
    }
}
