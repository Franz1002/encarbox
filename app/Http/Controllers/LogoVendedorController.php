<?php

namespace App\Http\Controllers;

use App\Models\Acceso;
use App\Models\Vendedor;
use App\Services\LogoVendedor;
use App\Support\Permisos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * El logo del vendedor (App\Services\LogoVendedor), 2 de diciembre: sus íconos para su página y su app, que se piden
 * sin sesión con su enlace como llave, y subirlo o quitarlo desde su página. En el panel, su logo se ve por su número,
 * con la sesión (panel()).
 */
class LogoVendedorController extends Controller
{
    /** Un ícono de su logo de ahora. La dirección lleva su versión: se puede guardar mucho tiempo sin quedar viejo. */
    public function icono(string $enlace, string $archivo): BinaryFileResponse
    {
        $vendedor = $this->vendedor($enlace);
        $ruta = LogoVendedor::archivo($vendedor, $archivo);

        abort_if($ruta === null, 404);

        return $this->imagen($ruta, $archivo);
    }

    /** Su logo, desde el formulario de arriba de su página. Vuelve a su página con lo que pasó. */
    public function subir(Request $request, string $enlace): RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        $archivo = $request->file('logo');

        if (! $archivo instanceof UploadedFile || ! $archivo->isValid()) {
            return $this->volver($vendedor)->withErrors(['logo' => 'Elija la imagen de su logo.'], 'logo');
        }

        try {
            LogoVendedor::guardar($vendedor, $archivo);
        } catch (InvalidArgumentException | RuntimeException $e) {
            return $this->volver($vendedor)->withErrors(['logo' => $e->getMessage()], 'logo');
        }

        return $this->volver($vendedor)->with('logo_aviso', 'Listo: guardamos su logo. Si ya tiene la app en su celular, el ícono puede tardar un día en cambiar; para verlo enseguida, desinstálela e instálela de nuevo.');
    }

    public function quitar(string $enlace): RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);

        return $this->volver($vendedor)->with('logo_aviso', LogoVendedor::quitar($vendedor)
            ? 'Quitamos su logo: su página vuelve a llevar el de Encarbox.'
            : 'Su página ya no tenía logo.');
    }

    /** Su logo en el panel (la lista de Vendedores): el ícono de 192, con la sesión. */
    public function panel(int $vendedor): BinaryFileResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $ruta = LogoVendedor::archivo(Vendedor::query()->findOrFail($vendedor), 'icono-192');

        abort_if($ruta === null, 404);

        return $this->imagen($ruta, 'icono-192');
    }

    /** El vendedor de ese enlace. Uno que no existe da 404 y, sin la sesión del panel, va al registro de accesos. */
    private function vendedor(string $enlace): Vendedor
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            abort(404);
        }

        return $vendedor;
    }

    private function volver(Vendedor $vendedor): RedirectResponse
    {
        return redirect()->to($vendedor->url());
    }

    private function imagen(string $ruta, string $nombre): BinaryFileResponse
    {
        $respuesta = response()->file($ruta, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="' . $nombre . '.png"',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);

        // Cada logo nuevo va en otra dirección (su versión): el navegador lo puede guardar una semana, solo para él
        $respuesta->setPrivate();
        $respuesta->setMaxAge(604800);

        return $respuesta;
    }
}
