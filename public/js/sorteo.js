/*
 * La ruleta del sorteo (App\Http\Controllers\SorteoController). El ganador lo elige el servidor entre todos los que se
 * ven; esto solo gira y para en él. «Probar la ruleta» usa nombres inventados y no le pide nada al servidor.
 */
(() => {
    'use strict';

    const $ = (id) => document.getElementById(id);
    const datos = document.body.dataset;
    const token = document.querySelector('meta[name=csrf-token]').content;
    const lienzo = $('ruleta');
    const dibujo = lienzo.getContext('2d');
    const COLORES = ['#e5283c', '#00805c', '#0b5fa5', '#b77900', '#7a2ea0', '#00718a'];
    const VUELTA = Math.PI * 2;
    const DURA = 8000;

    let lista = [];
    let ganadores = [];
    // Por el canastón van todos, también los que ya ganaron un vaso: cuántos son, y en la prueba, quiénes
    let paraCanaston = 0;
    let todosPrueba = [];
    let angulo = 0;
    let girando = false;
    let prueba = false;
    let sonido = null;
    // Quien salió y todavía no se confirmó, y su reloj
    const SEGUNDOS = 10;
    let salioAhora = null;
    let reloj = null;

    const pedir = async (url, cuerpo) => {
        const respuesta = await fetch(url, {
            method: cuerpo === undefined ? 'GET' : 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
            body: cuerpo === undefined ? undefined : JSON.stringify(cuerpo),
        });
        const json = await respuesta.json().catch(() => ({}));

        if (!respuesta.ok) {
            throw new Error(json.error || (respuesta.status === 401 || respuesta.status === 419
                ? 'Se cerró tu sesión: entra de nuevo al panel y recarga esta página.' : 'No se pudo. Prueba de nuevo.'));
        }

        return json;
    };

    function dibujar() {
        const lado = lienzo.width;
        const centro = lado / 2;
        const radio = centro - 14;
        const n = lista.length;

        dibujo.clearRect(0, 0, lado, lado);
        dibujo.save();
        dibujo.translate(centro, centro);
        dibujo.rotate(angulo);

        if (n === 0) {
            dibujo.fillStyle = '#12256a';
            dibujo.beginPath();
            dibujo.arc(0, 0, radio, 0, VUELTA);
            dibujo.fill();
        }

        const paso = VUELTA / (n || 1);
        // Con muchos, el nombre no entra en su tajada: se lee en el recuadro grande («pasa»)
        const letra = Math.min(46, paso * radio * 0.62);

        lista.forEach((p, i) => {
            dibujo.beginPath();
            dibujo.moveTo(0, 0);
            dibujo.arc(0, 0, radio, i * paso, (i + 1) * paso);
            // La última no repite el color de la primera
            dibujo.fillStyle = COLORES[i === n - 1 && n > 1 && i % COLORES.length === 0 ? 1 : i % COLORES.length];
            dibujo.fill();

            if (letra >= 11) {
                dibujo.save();
                dibujo.rotate((i + 0.5) * paso);
                dibujo.fillStyle = '#fff';
                dibujo.font = '700 ' + letra + 'px system-ui, sans-serif';
                dibujo.textAlign = 'right';
                dibujo.textBaseline = 'middle';
                dibujo.fillText(p.nombre, radio - 30, 0, radio * 0.66);
                dibujo.restore();
            }
        });

        dibujo.restore();
        dibujo.lineWidth = 14;
        dibujo.strokeStyle = '#fff';
        dibujo.beginPath();
        dibujo.arc(centro, centro, radio, 0, VUELTA);
        dibujo.stroke();
    }

    /** Cuál está en la flecha (a la derecha, el ángulo 0). */
    const enLaFlecha = () => Math.floor((((-angulo % VUELTA) + VUELTA) % VUELTA) / (VUELTA / lista.length)) % lista.length;

    function tic() {
        try {
            sonido = sonido || new AudioContext();
            const nota = sonido.createOscillator();
            const volumen = sonido.createGain();
            nota.frequency.value = 900;
            volumen.gain.setValueAtTime(0.12, sonido.currentTime);
            volumen.gain.exponentialRampToValueAtTime(0.001, sonido.currentTime + 0.05);
            nota.connect(volumen).connect(sonido.destination);
            nota.start();
            nota.stop(sonido.currentTime + 0.06);
        } catch { /* sin sonido, igual gira */ }
    }

    function girar(id) {
        const paso = VUELTA / lista.length;
        const cual = lista.findIndex((p) => p.id === id);
        // Para en cualquier parte de su tajada, no siempre en el medio, y lejos de la raya
        const meta = -(cual + 0.2 + Math.random() * 0.6) * paso;
        const desde = angulo % VUELTA;
        const hasta = meta - VUELTA * Math.ceil((meta - desde) / VUELTA) + VUELTA * 8;
        const inicio = performance.now();
        let antes = -1;
        let ultimoTic = 0;

        return new Promise((listo) => {
            const cuadro = (ahora) => {
                const t = Math.min(1, (ahora - inicio) / DURA);
                angulo = desde + (hasta - desde) * (1 - Math.pow(1 - t, 4));
                dibujar();
                const i = enLaFlecha();

                if (i !== antes) {
                    antes = i;
                    $('pasa').textContent = lista[i].nombre;

                    if (ahora - ultimoTic > 45) {
                        ultimoTic = ahora;
                        tic();
                    }
                }

                t < 1 ? requestAnimationFrame(cuadro) : listo();
            };
            requestAnimationFrame(cuadro);
        });
    }

    function papelitos() {
        const c = $('papelitos');
        const d = c.getContext('2d');
        c.width = innerWidth;
        c.height = innerHeight;
        const trozos = Array.from({ length: 160 }, () => ({
            x: Math.random() * c.width, y: -Math.random() * c.height, v: 3 + Math.random() * 5, g: Math.random() * 6,
            color: ['#ff4d5e', '#ffd24a', '#00e0a0', '#4db3ff', '#fff'][Math.floor(Math.random() * 5)],
        }));
        const cuadro = () => {
            if ($('gano').hidden) {
                return;
            }

            d.clearRect(0, 0, c.width, c.height);
            trozos.forEach((t) => {
                t.y += t.v;
                t.g += 0.08;
                d.save();
                d.translate(t.x + Math.sin(t.g) * 20, t.y > c.height ? (t.y = -20) : t.y);
                d.rotate(t.g);
                d.fillStyle = t.color;
                d.fillRect(-6, -9, 12, 18);
                d.restore();
            });
            requestAnimationFrame(cuadro);
        };
        cuadro();
    }

    function pintar() {
        $('cuantos').textContent = lista.length;
        $('palabra').textContent = lista.length === 1 ? 'participante' : 'participantes';
        $('ganadores').replaceChildren(...ganadores.map((g) => {
            const fila = document.createElement('li');
            [['b', g.premio], ['span', g.nombre], ['em', g.celular]].forEach(([que, texto]) => {
                const e = document.createElement(que);
                e.textContent = texto;
                fila.append(e);
            });

            return fila;
        }));
        $('vaso').disabled = girando || lista.length === 0;
        $('canaston').disabled = girando || paraCanaston === 0 || ganadores.some((g) => g.premio.endsWith('Canastón'));
        $('probar').disabled = girando;
        $('probar').textContent = prueba ? 'Salir de la prueba' : 'Probar la ruleta';
        $('prueba').hidden = !prueba;
        dibujar();
    }

    async function traer() {
        if (girando || prueba || !$('gano').hidden) {
            return;
        }

        try {
            const e = await pedir(datos.estado);

            // Mientras contestaba, alguien tocó «Sortear» o «Probar»: esa lista ya no es la de la ruleta
            if (girando || prueba || !$('gano').hidden) {
                return;
            }

            lista = e.participantes;
            ganadores = e.ganadores;
            paraCanaston = e.para_canaston;
            $('como').style.visibility = e.abierto ? 'visible' : 'hidden';
            pintar();
        } catch (error) {
            $('pasa').textContent = error.message;
        }
    }

    /** Salió: 10 segundos para contestar en el chat. Al terminar no pasa nada solo: decide el personal. */
    function preguntar(ganador) {
        salioAhora = ganador;
        $('gano-premio').textContent = 'Salió · ' + ganador.premio;
        $('gano-nombre').textContent = ganador.nombre;
        $('gano-celular').textContent = ganador.celular;
        $('decidir').hidden = false;
        $('seguir').hidden = true;
        $('gano').hidden = false;
        contar();
    }

    function contar() {
        const fin = performance.now() + SEGUNDOS * 1000;
        clearInterval(reloj);
        $('gano-reloj').hidden = false;
        $('gano-pide').textContent = '¡Escribe en el chat del live para confirmar!';
        let antes = SEGUNDOS;
        $('gano-reloj').textContent = antes;
        reloj = setInterval(() => {
            const quedan = Math.max(0, Math.ceil((fin - performance.now()) / 1000));

            if (quedan !== antes) {
                antes = quedan;
                $('gano-reloj').textContent = quedan;
                tic();
            }

            if (quedan === 0) {
                clearInterval(reloj);
                $('gano-pide').textContent = '¡Tiempo!';
            }
        }, 100);
    }

    const botones = (si) => ['confirmar', 'no-respondio', 'mas-tiempo'].forEach((id) => { $(id).disabled = !si; });

    async function confirmar() {
        botones(false);
        clearInterval(reloj);

        try {
            // Recién aquí se le escribe: hasta este toque, el ganador no recibe nada
            const r = prueba ? { avisado: true } : await pedir(datos.avisar + '/' + salioAhora.id, {});
            ganadores = [salioAhora, ...ganadores];
            lista = lista.filter((p) => p.id !== salioAhora.id);
            $('gano-premio').textContent = '🎉 ¡Ganó! · ' + salioAhora.premio;
            $('gano-reloj').hidden = true;
            $('gano-pide').textContent = r.avisado ? (prueba ? 'Prueba: no se envió nada' : '¡Confirmado! Ya le escribimos por WhatsApp')
                : '¡Confirmado! WhatsApp no aceptó el mensaje: escríbele a mano';
            $('decidir').hidden = true;
            $('seguir').hidden = false;
            papelitos();
        } catch (error) {
            $('gano-pide').textContent = error.message;
        }

        botones(true);
    }

    async function noRespondio() {
        botones(false);
        clearInterval(reloj);

        try {
            if (!prueba) {
                await pedir(datos.devolver + '/' + salioAhora.id, {});
            }

            cerrar();
        } catch (error) {
            $('gano-pide').textContent = error.message;
        }

        botones(true);
    }

    function cerrar() {
        $('gano').hidden = true;
        $('pasa').textContent = '\u00a0';
        pintar();
        traer();
    }

    async function sortear(premio) {
        if (girando) {
            return;
        }

        girando = true;
        pintar();

        try {
            let salio;

            if (prueba) {
                const van = premio === 'canaston' ? todosPrueba : lista;
                const g = van[Math.floor(Math.random() * van.length)];
                const vasos = ganadores.filter((x) => x.premio.startsWith('Vaso')).length;
                salio = { participantes: van, ganador: { ...g, premio: premio === 'canaston' ? 'Canastón' : 'Vaso ' + (vasos + 1) } };
            } else {
                salio = await pedir(datos.sortear, { premio });
            }

            lista = salio.participantes;
            $('cuantos').textContent = lista.length;
            await girar(salio.ganador.id);
            preguntar(salio.ganador);
        } catch (error) {
            $('pasa').textContent = error.message;
        }

        girando = false;

        // La ruleta se queda en el ganador hasta «Seguir»
        if ($('gano').hidden) {
            pintar();
        }
    }

    $('vaso').addEventListener('click', () => sortear('vaso'));
    $('canaston').addEventListener('click', () => sortear('canaston'));
    $('seguir').addEventListener('click', cerrar);
    $('confirmar').addEventListener('click', confirmar);
    $('no-respondio').addEventListener('click', noRespondio);
    $('mas-tiempo').addEventListener('click', contar);
    $('completa').addEventListener('click', () => (document.fullscreenElement ? document.exitFullscreen() : document.documentElement.requestFullscreen()));
    $('probar').addEventListener('click', () => {
        prueba = !prueba;
        ganadores = [];
        lista = [];
        $('pasa').textContent = '\u00a0';

        if (prueba) {
            const n = ['Ana', 'Luis', 'Carla', 'Jorge', 'Marta', 'Pedro', 'Rosa', 'Hugo'];
            const a = ['Prueba', 'Ejemplo', 'Demo', 'Ensayo', 'Muestra'];
            todosPrueba = lista = Array.from({ length: 40 }, (_, i) => ({ id: i + 1, nombre: n[i % 8] + ' ' + a[i % 5], celular: '7000' + String(1000 + i) }));
            paraCanaston = lista.length;
        }

        pintar();
        traer();
    });

    pintar();
    traer();
    setInterval(traer, 4000);
})();
