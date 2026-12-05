<!DOCTYPE html>
{{--
    La lista para trabajar sin internet (App\Services\Contingencia). La guarda la ventana de la impresora en la PC de la
    oficina y se abre sin internet: todo va adentro (los estilos, el guion y los datos), sin nada de afuera.
    Lo que escribió un cliente se pone con textContent, nunca como HTML.
--}}
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Encarbox sin internet</title>
<style>
:root{color-scheme:light dark;--bg:#f4f6f8;--card:#fff;--ink:#0f1b2d;--gris:#5b6675;--linea:#d9dee5;--azul:#00266b;--verde:#1d7a3a;--rojo:#b3261e;--ambar:#8a5a00}
@media (prefers-color-scheme:dark){:root{--bg:#0d1520;--card:#17212e;--ink:#e8edf3;--gris:#9aa6b4;--linea:#2a3646;--azul:#8fb4ff;--verde:#7ddc9a;--rojo:#ff8a80;--ambar:#f5c46b}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.envoltura{max-width:1100px;margin:0 auto;padding:20px 16px 40px}
h1{font-size:30px;line-height:1.1;margin:0 0 4px;color:var(--azul)}
.cuando{color:var(--gris);margin:0 0 12px}
.alerta{border:2px solid var(--ambar);color:var(--ambar);border-radius:10px;padding:10px 14px;margin:0 0 12px;font-weight:600}
.buscar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;margin:14px 0}
.buscar input{flex:1 1 280px;font-size:20px;padding:12px 14px;border-radius:10px;border:2px solid var(--linea);background:var(--card);color:var(--ink)}
.buscar input:focus{outline:none;border-color:var(--azul)}
button{font:inherit;font-weight:600;padding:12px 16px;border-radius:10px;border:2px solid var(--azul);background:var(--card);color:var(--azul);cursor:pointer}
.cuenta{color:var(--gris);margin:0 0 10px}
.lista{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:10px}
.paq{background:var(--card);border:1px solid var(--linea);border-radius:12px;padding:12px 14px;display:grid;grid-template-columns:auto 1fr;gap:4px 14px}
.casillero{grid-row:span 3;font-size:30px;font-weight:800;color:var(--azul);min-width:64px;text-align:center;align-self:center}
.nombre{font-weight:700;font-size:18px}
.datos{color:var(--gris);font-size:15px}
.cel{font-variant-numeric:tabular-nums;color:var(--ink);font-weight:600}
.cobrar{font-weight:700;color:var(--verde)}
.notas{grid-column:1/-1;margin:6px 0 0;padding:0;list-style:none}
.notas li{color:var(--rojo);font-size:14px;font-weight:600}
.vacio{color:var(--gris);padding:30px 0;text-align:center}
details{background:var(--card);border:1px solid var(--linea);border-radius:12px;padding:12px 16px;margin:0 0 14px}
summary{font-weight:700;cursor:pointer}
details h3{margin:14px 0 4px;font-size:16px}
details ol{margin:4px 0;padding-left:22px}
.hoja{display:none}
@media print{
  body{background:#fff;color:#000}
  .pantalla{display:none!important}
  .hoja{display:block;font-size:12px}
  .hoja h2{font-size:16px;margin:0 0 4px}
  .hoja p{margin:0 0 8px}
  .hoja table{width:100%;border-collapse:collapse;margin:0 0 14px}
  .hoja th,.hoja td{border:1px solid #000;padding:4px;text-align:left;height:26px}
  .hoja th{background:#eee;height:auto}
  .salto{page-break-before:always}
}
</style>
</head>
<body>
<div class="envoltura pantalla">
    <h1>Encarbox sin internet</h1>
    <p class="cuando">Lista del {{ \App\Support\Domicilio::fechaLegible($generada) }} a las {{ $generada->format('H:i') }}: los paquetes que esperan en la oficina.</p>
    <p class="alerta" id="vieja" hidden></p>

    <details>
        <summary>Qué hacer si se cae internet o el sistema</summary>
        <h3>Se cayó el internet de la oficina (el sistema anda en los celulares con datos)</h3>
        <ol>
            <li>Sigan trabajando en el sistema desde los celulares, con datos móviles.</li>
            <li>Para que vuelva la impresora: compartan los datos de un celular con esta PC (por cable USB o por Wi-Fi). La ventana de la impresora vuelve a imprimir sola.</li>
        </ol>
        <h3>No abre el sistema en ningún lado (se cayó el hosting)</h3>
        <ol>
            <li>Para entregar: busquen el paquete aquí, pidan el número de paquete y comparen el celular con el que dice la lista. Cobren lo que dice «Cobrar hoy».</li>
            <li>Anoten cada entrega y cada paquete que reciban en la hoja (botón «Imprimir hoja para anotar»). A los paquetes que reciban, péguenles un papel con el nombre y el celular.</li>
            <li>No cobren domicilios nuevos: díganle al cliente que se le escribe cuando vuelva el sistema.</li>
            <li>Cuando vuelva: registren lo recibido en «Registrar paquete» y marquen lo entregado en «Entregar paquete», con lo anotado en la hoja.</li>
        </ol>
        <h3>Para revisar</h3>
        <ol>
            <li>Esta lista se pone al día sola cada 5 minutos mientras la ventana de la impresora está abierta y hay internet.</li>
            <li>Si dice que es vieja, lo entregado o registrado después no está en ella.</li>
        </ol>
    </details>

    <div class="buscar">
        <input id="buscar" type="search" autocomplete="off" placeholder="Número de paquete, #talón, nombre o celular" aria-label="Buscar paquete" autofocus>
        <button type="button" id="imprimir">Imprimir hoja para anotar</button>
    </div>
    <p class="cuenta" id="cuenta"></p>
    <div class="lista" id="lista"></div>
</div>

<div class="hoja">
    <h2>Encarbox · Entregas sin sistema</h2>
    <p>Fecha: ____________ · Atendió: ______________________</p>
    <table>
        <thead><tr><th>Número de paquete</th><th>Quién lo retiró</th><th>Carnet (si no es el destinatario)</th><th>Cobrado Bs</th><th>Efectivo / QR</th><th>Hora</th></tr></thead>
        <tbody>@for ($i = 0; $i < 18; $i++)<tr><td></td><td></td><td></td><td></td><td></td><td></td></tr>@endfor</tbody>
    </table>
    <h2 class="salto">Encarbox · Paquetes recibidos sin sistema</h2>
    <p>Fecha: ____________ · Atendió: ______________________</p>
    <table>
        <thead><tr><th>Remitente y celular</th><th>Destinatario</th><th>Celular del destinatario</th><th>Qué es</th><th>Bultos</th><th>Tarifa Bs</th><th>Dónde lo guardé</th></tr></thead>
        <tbody>@for ($i = 0; $i < 18; $i++)<tr><td></td><td></td><td></td><td></td><td></td><td></td><td></td></tr>@endfor</tbody>
    </table>
</div>

{{-- Los acentos tal cual (se lee mejor si alguien abre el archivo) y < > & ' " escapados: un nombre no cierra el script --}}
<script type="application/json" id="datos">{!! json_encode($lista, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script>
{
    const datos = JSON.parse(document.getElementById('datos').textContent);
    const generada = new Date(datos.generada);
    const caja = document.getElementById('lista');
    const cuenta = document.getElementById('cuenta');
    const vieja = document.getElementById('vieja');

    // La fecha de hoy según esta PC, para saber qué columna de «Cobrar» vale
    const ahora = new Date();
    const hoy = ahora.getFullYear() + '-' + String(ahora.getMonth() + 1).padStart(2, '0') + '-' + String(ahora.getDate()).padStart(2, '0');
    const horas = Math.floor((ahora - generada) / 3600000);
    const minutos = Math.floor((ahora - generada) / 60000);

    if (! datos.dias.includes(hoy)) {
        vieja.textContent = 'Esta lista es de hace más de una semana: lo de cobrar ya no vale y faltan los paquetes de después.';
        vieja.hidden = false;
    } else if (minutos > 30) {
        vieja.textContent = 'Esta lista es de hace ' + (horas >= 1 ? horas + (horas === 1 ? ' hora' : ' horas') : minutos + ' minutos')
            + ': lo que se entregó o registró después no está.';
        vieja.hidden = false;
    }

    const sinAcentos = (t) => String(t).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    const bs = (n) => 'Bs ' + (Number.isInteger(n) ? n : n.toFixed(2));

    const paquetes = datos.paquetes.map((p) => ({
        ...p,
        buscar: sinAcentos([p.codigo, p.codigo.replace('-', ''), '#' + p.talon, p.nombre, p.celular.replace(/\s/g, ''), p.remitente, p.casillero].join(' ')),
    })).sort((a, b) => a.nombre.localeCompare(b.nombre, 'es'));

    function tarjeta(p) {
        const div = document.createElement('div');
        div.className = 'paq';

        const agregar = (clase, texto, padre = div) => {
            const el = document.createElement('div');
            el.className = clase;
            el.textContent = texto;
            padre.appendChild(el);
            return el;
        };

        agregar('casillero', p.casillero || '—');
        agregar('nombre', p.nombre);

        const datosEl = agregar('datos', '');
        const cel = document.createElement('span');
        cel.className = 'cel';
        cel.textContent = p.celular;
        datosEl.append('Cel. ', cel, ' · ' + p.codigo + ' · #' + p.talon);

        const cobrar = p.cobrar[hoy];
        const linea = agregar('datos', '');
        const monto = document.createElement('span');
        monto.className = 'cobrar';
        monto.textContent = cobrar === undefined ? 'Cobrar: revisar' : 'Cobrar hoy: ' + bs(cobrar);
        linea.append(monto, ' · recibido el ' + p.recibido + (p.remitente ? ' · de ' + p.remitente : '') + (p.bultos > 1 ? ' · ' + p.bultos + ' bultos' : ''));

        if (p.notas.length) {
            const ul = document.createElement('ul');
            ul.className = 'notas';
            p.notas.forEach((n) => { const li = document.createElement('li'); li.textContent = n; ul.appendChild(li); });
            div.appendChild(ul);
        }

        return div;
    }

    function mostrar() {
        const texto = sinAcentos(document.getElementById('buscar').value.trim()).replace(/\s+/g, ' ');
        const partes = texto.split(' ').filter(Boolean);
        const hallados = paquetes.filter((p) => partes.every((t) => p.buscar.includes(t)));

        caja.replaceChildren(...hallados.slice(0, 200).map(tarjeta));
        cuenta.textContent = texto === ''
            ? paquetes.length + ' paquetes esperan en la oficina.'
            : hallados.length + (hallados.length === 1 ? ' paquete encontrado.' : ' paquetes encontrados.') + (hallados.length > 200 ? ' Se ven los primeros 200.' : '');

        if (! hallados.length) {
            const vacio = document.createElement('p');
            vacio.className = 'vacio';
            vacio.textContent = 'No está en la lista. Si lo registraron después de la hora de arriba, no aparece aquí.';
            caja.appendChild(vacio);
        }
    }

    document.getElementById('buscar').addEventListener('input', mostrar);
    document.getElementById('imprimir').addEventListener('click', () => window.print());
    mostrar();
}
</script>
</body>
</html>
