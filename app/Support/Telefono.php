<?php

namespace App\Support;

use Closure;
use Illuminate\Support\HtmlString;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Los celulares: se guardan en E.164 (+59171234567). Los de Bolivia se escriben con sus 8 dígitos; los de otro país, con
 * su código (+54…), que pone solo el botón del país al lado de cada campo (27 de noviembre, a pedido de Franz: botonPais,
 * paises y public/js/celular-pais.js). Qué número es válido lo dice libphonenumber, que sigue el plan de numeración de
 * cada país: en Bolivia, desde 2026, también los 57 (la ATT se los dio a ENTEL, RAR 288/2026); los rangos que la ATT dé
 * después llegan al actualizar la librería (composer update giggsey/libphonenumber-for-php).
 */
class Telefono
{
    // País que se asume cuando el número viene sin código (+...)
    public const REGION_POR_DEFECTO = 'BO';

    /** Arriba en la lista de países, en este orden: Bolivia y sus vecinos, los más probables. */
    public const VECINOS = ['BO', 'AR', 'BR', 'CL', 'PE', 'PY'];

    /**
     * Devuelve el número en formato E.164 (+59171234567) o null si no es válido.
     */
    public static function normalizar(?string $crudo): ?string
    {
        $crudo = trim((string) $crudo);

        if ($crudo === '') {
            return null;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $numero = $util->parse($crudo, self::REGION_POR_DEFECTO);
        } catch (NumberParseException) {
            return null;
        }

        if (! $util->isValidNumber($numero)) {
            return null;
        }

        return $util->format($numero, PhoneNumberFormat::E164);
    }

    /**
     * El número como lo dice el personal: en Bolivia, los 8 dígitos sin el +591.
     * Un número de otro país va con su código, separado como se lee.
     */
    public static function corto(?string $numero): string
    {
        $numero = trim((string) $numero);

        if (preg_match('/^\+591(\d{8})$/', $numero, $partes) === 1) {
            return $partes[1];
        }

        // De otro país, como se lee: «+54 9 11 2345-6789» (guardado va junto: +5491123456789)
        if (preg_match('/^\+\d{8,15}$/', $numero) === 1) {
            try {
                $util = PhoneNumberUtil::getInstance();

                return $util->format($util->parse($numero, self::REGION_POR_DEFECTO), PhoneNumberFormat::INTERNATIONAL);
            } catch (NumberParseException) {
                return $numero;
            }
        }

        return $numero;
    }

    /**
     * Los dígitos para un enlace de WhatsApp (https://wa.me/59171234567): sin el "+" ni espacios.
     * Un número viejo, guardado solo con los 8 dígitos de Bolivia, lleva el 591 adelante. Null si no hay número.
     */
    public static function paraWhatsapp(?string $numero): ?string
    {
        $digitos = (string) preg_replace('/\D+/', '', (string) $numero);

        if (strlen($digitos) === 8) {
            $digitos = '591' . $digitos;
        }

        return $digitos !== '' ? $digitos : null;
    }

    /**
     * Regla de validación reutilizable para los formularios de Filament.
     */
    public static function regla(): Closure
    {
        return fn () => function (string $attribute, $value, Closure $fail) {
            if (filled($value) && self::normalizar($value) === null) {
                $fail('Número inválido. Bolivia: 8 dígitos. De otro país: elige el país a la izquierda y escribe el número.');
            }
        };
    }

    /**
     * Los países de la lista del celular: [[iso, nombre, código, principal]]. Bolivia y sus vecinos primero; después todos los demás,
     * por su nombre en español (de intl, que Filament ya pide; sin intl, el código del país).
     *
     * @return array<int, array{0: string, 1: string, 2: int, 3: int}>
     */
    public static function paises(): array
    {
        static $lista = null;

        if ($lista !== null) {
            return $lista;
        }

        $util = PhoneNumberUtil::getInstance();
        $todos = [];

        foreach ($util->getSupportedRegions() as $iso) {
            $nombre = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $iso, 'es') : '';
            $codigo = $util->getCountryCodeForRegion($iso);
            // El cuarto dato dice si es el país principal de su código (con +1, Estados Unidos; con +7, Rusia)
            $todos[$iso] = [$iso, $nombre !== '' && $nombre !== $iso ? $nombre : $iso, $codigo, $util->getRegionCodeForCountryCode($codigo) === $iso ? 1 : 0];
        }

        $primeros = array_values(array_filter(array_map(fn (string $iso) => $todos[$iso] ?? null, self::VECINOS)));
        $resto = array_values(array_diff_key($todos, array_flip(self::VECINOS)));
        $orden = class_exists(\Collator::class) ? new \Collator('es') : null;
        usort($resto, fn (array $a, array $b): int => $orden?->compare($a[1], $b[1]) ?? strcmp($a[1], $b[1]));

        return $lista = [...$primeros, ...$resto];
    }

    /**
     * El país de un número, para mostrarlo: el de su código (+54… es Argentina; con +1, el que dicen sus primeros
     * dígitos), o Bolivia si va sin código o está vacío.
     */
    public static function pais(?string $numero): string
    {
        $numero = trim((string) $numero);

        if (! str_starts_with($numero, '+')) {
            return self::REGION_POR_DEFECTO;
        }

        $util = PhoneNumberUtil::getInstance();

        try {
            $region = $util->getRegionCodeForNumber($util->parse($numero, self::REGION_POR_DEFECTO));

            if ($region !== null && $region !== 'ZZ' && $region !== '001') {
                return $region;
            }
        } catch (NumberParseException) {
            // Todavía a medio escribir: se mira solo el código
        }

        // Los códigos de país no empiezan uno con otro: el primero que existe, de 1 a 3 cifras, es el suyo
        $digitos = (string) preg_replace('/\D+/', '', $numero);

        for ($largo = 1; $largo <= 3 && $largo <= strlen($digitos); $largo++) {
            $region = $util->getRegionCodeForCountryCode((int) substr($digitos, 0, $largo));

            if ($region !== 'ZZ' && $region !== '001') {
                return $region;
            }
        }

        return self::REGION_POR_DEFECTO;
    }

    /** La bandera de un país (BO → 🇧🇴), con las letras de los emojis. En Windows se ve como las dos letras. */
    public static function bandera(string $iso): string
    {
        $iso = strtoupper($iso);

        return preg_match('/^[A-Z]{2}$/', $iso) === 1
            ? mb_chr(0x1F1E6 + ord($iso[0]) - 65) . mb_chr(0x1F1E6 + ord($iso[1]) - 65)
            : '';
    }

    /**
     * El botón del país, al lado de cada campo de celular: la bandera y el código del país del número («🇧🇴 +591»). Al
     * tocarlo, public/js/celular-pais.js abre la lista y pone el código elegido en el campo. Lo dibuja el servidor con lo
     * que dice el número, así queda bien también después de cada pedido de Livewire.
     *
     * Va fuera del orden de Tab (tabindex -1, desde el 28 de noviembre): del nombre, Tab tiene que ir al número. Con el
     * botón en medio, Tab caía en él y lo que se escribía después se perdía (lo vio Franz registrando 45 paquetes). Con
     * el teclado, otro país se pone escribiendo su código («+54 …»): el botón cambia solo.
     */
    public static function botonPais(?string $numero): HtmlString
    {
        $iso = self::pais($numero);
        $codigo = PhoneNumberUtil::getInstance()->getCountryCodeForRegion($iso);
        $nombre = class_exists(\Locale::class) ? (string) \Locale::getDisplayRegion('-' . $iso, 'es') : $iso;

        return new HtmlString('<button type="button" tabindex="-1" class="eb-pais" data-celular-pais data-iso="' . e($iso) . '"'
            . ' data-paises="' . e(route('celular.paises')) . '"'
            . ' aria-label="' . e("País del celular: {$nombre} (+{$codigo}). Toca para cambiarlo") . '"'
            . ' title="País del celular">'
            . '<span class="eb-pais__bandera" aria-hidden="true">' . self::bandera($iso) . '</span>'
            . '<span class="eb-pais__codigo">+' . $codigo . '</span>'
            . '<svg class="eb-pais__flecha" viewBox="0 0 20 20" aria-hidden="true"><path d="M5.5 7.5 10 12l4.5-4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>'
            . '</button>');
    }

    /**
     * Un campo de celular del panel con su país: el botón a la izquierda (Bolivia si va sin código) y la marca que busca
     * public/js/celular-pais.js. El número se guarda como siempre: lo escrito, con el código si es de otro país.
     */
    public static function conPais(\Filament\Forms\Components\TextInput $campo): \Filament\Forms\Components\TextInput
    {
        return $campo
            ->tel()
            ->prefix(fn (?string $state): HtmlString => self::botonPais($state))
            ->extraInputAttributes(['data-celular' => true, 'autocomplete' => 'off']);
    }

    /** Lo que se dice debajo de un campo de celular. */
    public const AYUDA = 'Bolivia: 8 dígitos (71234567). De otro país: elige el país a la izquierda y escribe el número.';
}
