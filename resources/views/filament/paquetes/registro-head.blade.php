{{-- Registrar paquetes (PackageResource\Pages\CreatePackage): los colores de cada paquete, la barra fija de abajo,
     "agregar rápido" (pliega los anteriores y lleva el cursor al nombre del nuevo) y que no se pierda lo escrito
     mientras el servidor responde. También en Editar (EditPackage): la barra fija y lo escrito. --}}
@php($v = fn (string $archivo) => asset($archivo) . '?v=' . (@filemtime(public_path($archivo)) ?: 1))
<link rel="stylesheet" href="{{ $v('css/registro.css') }}">
<script src="{{ $v('js/registro.js') }}" defer></script>
{{-- Registrar con la cámara del celular: la barra que pregunta cómo va y trae las fotos (solo en Registrar) --}}
<script src="{{ $v('js/registro-camara.js') }}" defer></script>
