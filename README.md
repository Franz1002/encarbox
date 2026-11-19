# Encarbox — Guía de instalación y arranque

Sistema de registro, entrega y reportes de encomiendas, con envío de comprobantes por WhatsApp (Modo Silencio).

Está formado por **dos proyectos separados**:
- `encarbox` → sistema web (Laravel + Filament + MySQL)
- `encarbox-whatsapp` → servicio de envío de WhatsApp (Node.js + Baileys)

---

## 1. Herramientas que necesita la PC nueva

Antes de instalar el proyecto, la computadora necesita tener instalado:

| Herramienta | Para qué sirve | Dónde descargar |
|---|---|---|
| **XAMPP** (PHP + MySQL) | Corre el sistema web y la base de datos | https://www.apachefriends.org |
| **Composer** | Instala las librerías de PHP/Laravel | https://getcomposer.org/download/ |
| **Node.js (versión LTS)** | Corre el servicio de WhatsApp | https://nodejs.org |
| **Git** | Para clonar y actualizar el proyecto | https://git-scm.com/downloads |

### Verificar que todo quedó instalado

Abre `cmd` y corre:

```cmd
php -v
composer -v
node -v
npm -v
mysql --version
git --version
```

Todos deben responder con un número de versión (no "no se reconoce como comando").

### Extensiones de PHP necesarias

Edita `C:\xampp\php\php.ini` (o la ruta donde esté instalado XAMPP) y quita el `;` de estas líneas:

```ini
extension=zip
extension=gd
extension=mysqli
extension=pdo_mysql
extension=fileinfo
extension=curl
```

Guarda, cierra la terminal, abre una nueva, y verifica:

```cmd
php -m | findstr zip
php -m | findstr gd
```

Ambos deben aparecer en la lista.

---

## 2. Clonar el proyecto

```cmd
cd C:\xampp\htdocs
git clone https://github.com/Franz1002/encarbox.git
git clone https://github.com/Franz1002/encarbox-whatsapp.git
```

(va a pedir usuario y token de GitHub, porque los repos son privados)

---

## 3. Configurar Encarbox (Laravel)

```cmd
cd C:\xampp\htdocs\encarbox
composer install
npm install
copy .env.example .env
php artisan key:generate
```

Edita el archivo `.env` con los datos de MySQL de esta PC:

```env
APP_NAME=Encarbox
APP_URL=http://127.0.0.1:8001

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=encarbox
DB_USERNAME=root
DB_PASSWORD=
```

### Crear la base de datos e importar los datos (si hay un respaldo .sql)

El respaldo no va en el repositorio: tiene datos de clientes. Los de cada noche están en el Drive de Encarbox (mira "Respaldos" en CLAUDE.md).

```cmd
mysql -u root -e "CREATE DATABASE encarbox"
mysql -u root encarbox < respaldo.sql
```

O si se quiere empezar limpio, sin datos de prueba:

```cmd
mysql -u root -e "CREATE DATABASE encarbox"
php artisan migrate
```

### Enlazar carpeta de almacenamiento (para que se vean las imágenes)

```cmd
php artisan storage:link
```

---

## 4. Configurar el servicio de WhatsApp

```cmd
cd C:\xampp\htdocs\encarbox-whatsapp
npm install
```

---

## 5. Cómo hacer correr todo (cada vez que se va a usar el sistema)

Se necesitan **3 cosas corriendo al mismo tiempo**. Lo más simple es abrir 3 ventanas de `cmd` distintas:

### Terminal 1 — Base de datos (MySQL)

```cmd
E:\xampp\mysql_start.bat
```

(ajustar la ruta si XAMPP está instalado en otro disco, ej. `C:\xampp\mysql_start.bat`)

### Terminal 2 — Sistema web (Laravel)

```cmd
cd C:\xampp\htdocs\encarbox
php artisan serve --port=8001
```

El sistema queda disponible en: **http://127.0.0.1:8001/admin**

### Terminal 3 — Servicio de WhatsApp

```cmd
cd C:\xampp\htdocs\encarbox-whatsapp
node index.js
```

La primera vez (o si se desconectó la sesión) va a mostrar un **código QR** en la terminal. Hay que escanearlo desde el celular del negocio:

> WhatsApp → Configuración → Dispositivos vinculados → Vincular un dispositivo

Cuando aparezca el mensaje `WhatsApp conectado y listo.`, ya está funcionando.

---

## 6. Cómo cerrar todo correctamente al terminar el día

1. Cerrar las ventanas de Laravel y WhatsApp (`Ctrl + C` en cada una)
2. Detener MySQL de forma segura:

```cmd
E:\xampp\mysql_stop.bat
```

**Importante:** no apagar la PC ni cerrar de golpe con MySQL corriendo — puede dañar la base de datos y obligar a repararla.

---

## 7. Vincular un número de WhatsApp distinto (borrar sesión y volver a escanear QR)

Si se quiere cambiar el número del negocio, o si WhatsApp restringió/desconectó la cuenta y hay que reconectar desde cero:

```cmd
cd C:\xampp\htdocs\encarbox-whatsapp
```

Detener el servicio si está corriendo (`Ctrl + C`), y luego borrar las carpetas de sesión:

```cmd
rmdir /s /q .baileys_auth
rmdir /s /q .wwebjs_auth
rmdir /s /q .wwebjs_cache
```

> Si alguna carpeta no existe, va a decir "no se pudo encontrar" — es normal, ignorar ese mensaje.

Volver a levantar el servicio:

```cmd
node index.js
```

Va a mostrar un QR nuevo en la terminal. Escanearlo con el número que se quiera usar desde ese momento:

> WhatsApp → Configuración → Dispositivos vinculados → Vincular un dispositivo

---

## 8. Actualizar el proyecto cuando haya cambios nuevos (git pull)

Antes de empezar a trabajar en una PC, siempre traer lo último:

```cmd
cd C:\xampp\htdocs\encarbox
git pull

cd C:\xampp\htdocs\encarbox-whatsapp
git pull
```

Si `encarbox` trajo cambios en `composer.json` o `package.json`, correr de nuevo:

```cmd
composer install
npm install
```

Si trajo una migración nueva:

```cmd
php artisan migrate
```

---

## 9. Problemas comunes

**"mysql no se reconoce como comando"** → agregar `C:\xampp\mysql\bin` a las variables de entorno (PATH) de Windows, o usar la ruta completa: `C:\xampp\mysql\bin\mysql`.

**MySQL se queda colgado en "trying to start"** → probablemente otro MySQL ya está usando el puerto 3306. Verificar con:
```cmd
netstat -ano | findstr :3306
```
Si aparece un proceso, cerrarlo con `taskkill /F /PID <numero>` y volver a intentar.

**El servicio de WhatsApp dice "Conexión cerrada. Reconectando: false"** → la sesión se cerró por completo, no se reconecta sola. Seguir los pasos del punto 7 (borrar sesión y escanear QR de nuevo).

**Los reportes en Excel dan error "Target class [excel] does not exist"** → revisar que en `bootstrap/providers.php` esté agregada la línea `Maatwebsite\Excel\ExcelServiceProvider::class,`.
