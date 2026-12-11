# Demo pública gratuita del backend

Guía paso a paso para publicar el backend en Internet, sin costo, y mostrárselo a un cliente. Está pensada para alguien que **nunca administró un servidor**: seguí las etapas en orden y copiá los comandos tal cual.

Usa la **misma infraestructura de producción** del repositorio (`compose.prod.yaml`): NGINX con HTTPS, PHP-FPM, MySQL 8.4, Redis, Reverb (WebSockets), el worker de colas y el scheduler. No se desactiva ninguna funcionalidad del backend.

| Qué | Con qué | Costo |
|---|---|---|
| Servidor | Oracle Cloud **Always Free**: VM Ampere A1 (ARM), 2 OCPU, 12 GB de RAM, 50 GB de disco | $0 |
| Dirección pública | Subdominio gratuito de **DuckDNS** (`<subdominio>.duckdns.org`) | $0 |
| HTTPS y WSS | Certificado de **Let's Encrypt**, renovación automática | $0 |
| Mapas | Zonas tarifarias de contingencia, u **openrouteservice** con plan gratuito (opcional) | $0 |
| Pagos | Mercado Pago **apagado**, o en **modo prueba** con credenciales de prueba | $0, sin cobros reales |
| Push | Expo Push Service | $0 |

> Los valores que tenés que reemplazar aparecen así: `<SUBDOMINIO>`, `<IP_DEL_SERVIDOR>`. Escribí el valor sin los signos `< >`.

---

## Índice

- [Antes de empezar: por qué Oracle y qué riesgos tiene](#antes-de-empezar)
- [Etapa 1. Crear la cuenta](#etapa-1-crear-la-cuenta)
- [Etapa 2. Crear el servidor](#etapa-2-crear-el-servidor)
- [Etapa 3. Configurar la seguridad](#etapa-3-configurar-la-seguridad)
- [Etapa 4. Preparar el servidor](#etapa-4-preparar-el-servidor)
- [Etapa 5. Descargar el proyecto](#etapa-5-descargar-el-proyecto)
- [Etapa 6. Configurar el entorno](#etapa-6-configurar-el-entorno)
- [Etapa 7. Configurar dominio y HTTPS](#etapa-7-configurar-dominio-y-https)
- [Etapa 8. Levantar el backend](#etapa-8-levantar-el-backend)
- [Etapa 9. Inicializar la base de datos](#etapa-9-inicializar-la-base-de-datos)
- [Etapa 10. Configurar y verificar servicios](#etapa-10-configurar-y-verificar-servicios)
- [Etapa 11. Conectar las aplicaciones](#etapa-11-conectar-las-aplicaciones)
- [Etapa 12. Probar la aplicación](#etapa-12-probar-la-aplicación)
- [Etapa 13. Mantenimiento](#etapa-13-mantenimiento)
- [Anexo A. Proveedores evaluados](#anexo-a-proveedores-evaluados)
- [Anexo B. Costos y límites a vigilar](#anexo-b-costos-y-límites-a-vigilar)

---

## Antes de empezar

### Por qué Oracle Cloud Always Free

Es la única opción evaluada que es **gratuita sin fecha de vencimiento** y que a la vez tiene memoria suficiente para correr el backend completo (MySQL con funciones espaciales, Redis, Reverb, worker y scheduler) con discos persistentes y WebSockets. El repositorio ya estaba preparado para esta VM: las imágenes son multi-arquitectura (ARM64). La comparación completa está en el [Anexo A](#anexo-a-proveedores-evaluados).

Condiciones verificadas el **2026-12-11** en la [documentación oficial de Always Free](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm):

- Ampere A1: 1.500 OCPU-horas y 9.000 GB-horas por mes, equivalentes a **2 OCPU y 12 GB** de RAM encendidos todo el mes. Valores anteriores, que todavía circulan, hablaban de 4 OCPU y 24 GB: ya no rigen.
- 200 GB de disco en total (arranque más volúmenes), 10 TB por mes de tráfico de salida y 20 GB de Object Storage.
- Los recursos Always Free se crean **solo en la región de origen** (*home region*) que elegís al registrarte, y esa región **no se puede cambiar**.

### Riesgos que tenés que conocer

1. **Recuperación por inactividad.** Oracle puede recuperar (apagar y eliminar) una instancia Always Free si durante **7 días** su CPU (percentil 95), su red y su memoria quedan **por debajo del 20 %**. La demo en reposo usa unos 0,75 GB de los 12 GB y casi nada de CPU, así que **si nadie la usa durante una semana, cumple esas condiciones**. Mitigación: backups diarios que bajás a tu PC ([etapa 13](#backups)), para reconstruirla en menos de una hora. No recomendamos generar carga artificial para "engañar" la regla.
2. **Sin capacidad.** Las VM ARM gratuitas suelen agotarse. Si al crear la instancia aparece *Out of host capacity*, ver la [etapa 2](#si-aparece-out-of-host-capacity).
3. **Tarjeta.** El registro suele pedir una tarjeta para verificar la identidad. Mientras la cuenta siga como *Always Free* y no la pases a *Pay As You Go*, Oracle no cobra. **No actualices la cuenta a un plan pago** sin decidirlo antes: ver el [Anexo B](#anexo-b-costos-y-límites-a-vigilar).

---

## Etapa 1. Crear la cuenta

1. Entrá a https://signup.cloud.oracle.com.
2. Completá: país, nombre, **correo** (te llega un enlace de verificación) y una contraseña.
3. **Cloud Account Name**: un nombre corto, sin espacios (por ejemplo `remiserialh`). Es tu *tenancy*: anotalo, lo pide el inicio de sesión.
4. **Home Region**: elegí la más cercana a Argentina. Las opciones habituales son *Brazil East (Sao Paulo)*, *Brazil Southeast (Vinhedo)* y *Chile Central (Santiago)*. Esta elección es definitiva.
5. Verificación: teléfono y tarjeta. Oracle puede hacer una retención temporal de verificación.
6. Al terminar, esperá el correo de bienvenida. La cuenta puede tardar unos minutos en activarse.

> Qué **no** seleccionar: ninguna opción de *Upgrade*, *Pay As You Go* ni "créditos de prueba" para recursos pagos.

---

## Etapa 2. Crear el servidor

### 2.1 Clave SSH (en tu PC)

La clave SSH reemplaza la contraseña para entrar al servidor. En Windows, abrí **PowerShell** y ejecutá:

```powershell
ssh-keygen -t ed25519 -f $HOME\.ssh\remiseria_demo -C "remiseria-demo"
```

Apretá Enter en las preguntas. Si querés, poné una frase de protección. Se crean dos archivos:

- `C:\Users\<tu usuario>\.ssh\remiseria_demo`: **privada**. No la compartas ni la subas a ningún lado.
- `C:\Users\<tu usuario>\.ssh\remiseria_demo.pub`: **pública**. Es la que se carga en Oracle.

Para copiar la pública: `Get-Content $HOME\.ssh\remiseria_demo.pub | Set-Clipboard`.

### 2.2 Crear la instancia

En la consola de Oracle: menú ☰ → **Compute** → **Instances** → **Create instance**.

| Campo | Valor |
|---|---|
| Name | `remiseria-demo` |
| Compartment | el que viene (root) |
| Placement | cualquier *Availability Domain* (si uno falla, probá otro) |
| Image | **Canonical Ubuntu 24.04** (Change image → Ubuntu). Con la forma ARM, Oracle elige la variante `aarch64` |
| Shape | Change shape → **Ampere** → **VM.Standard.A1.Flex**, **2 OCPU** y **12 GB** de memoria. Tiene que aparecer la etiqueta *Always Free-eligible* |
| Networking | *Create new virtual cloud network* y *Create new public subnet* (los valores que propone sirven). **Assign a public IPv4 address: Sí** |
| SSH keys | *Paste public keys* y pegá el contenido de `remiseria_demo.pub` |
| Boot volume | dejar el tamaño por defecto (50 GB). No marcar opciones de rendimiento pagas |

Apretá **Create**. En 1 o 2 minutos el estado pasa a *Running*. Anotá la **Public IP address**: es tu `<IP_DEL_SERVIDOR>`.

#### Si aparece "Out of host capacity"

- Probá otro *Availability Domain* (AD-1, AD-2, AD-3, según la región).
- Reintentá más tarde: la capacidad se libera durante el día.
- Como último recurso, usá **1 OCPU y 6 GB**: la demo usa menos de 1 GB en reposo y funciona igual.
- **Nunca** elijas otra forma que no diga *Always Free-eligible*.

### 2.3 Primera conexión

```powershell
ssh -i $HOME\.ssh\remiseria_demo ubuntu@<IP_DEL_SERVIDOR>
```

La primera vez pregunta si confiás en el servidor: escribí `yes`. Si ves el *prompt* `ubuntu@remiseria-demo:~$`, ya estás adentro. Todos los comandos que siguen se escriben **en el servidor**, salvo que se indique lo contrario.

---

## Etapa 3. Configurar la seguridad

El servidor tiene **dos firewalls** y hay que abrir los puertos en los dos:

### 3.1 Firewall de Oracle (Security List), en la consola web

Menú ☰ → **Networking** → **Virtual cloud networks** → tu VCN → **Subnets** → la subred pública → **Security** → la *Default Security List* → **Add Ingress Rules**:

| Source CIDR | IP Protocol | Destination port | Para qué |
|---|---|---|---|
| `0.0.0.0/0` | TCP | `80` | Let's Encrypt y redirección a HTTPS |
| `0.0.0.0/0` | TCP | `443` | API y WebSockets |

La regla del puerto **22** (SSH) ya viene creada. Si tu conexión tiene IP fija, cambiá su origen de `0.0.0.0/0` a `<TU_IP>/32`. Si no la tiene, dejala: el servidor solo acepta claves SSH y `fail2ban` bloquea los intentos repetidos (etapa 4).

**No abras** 3306 (MySQL), 6379 (Redis), 8080 (Reverb) ni 9000 (PHP-FPM). Esos servicios solo escuchan dentro de Docker.

### 3.2 Firewall interno de Ubuntu

Lo configura el script de la etapa 4: abre 80 y 443 y nada más.

---

## Etapa 4. Preparar el servidor

Instalá git y descargá el proyecto (etapa 5) **antes** de correr el script de preparación, porque el script está dentro del repo:

```bash
sudo apt-get update && sudo apt-get install -y git
```

Seguí con la etapa 5 y volvé acá. Desde la carpeta del proyecto:

```bash
cd /opt/remiseria/backend
sudo bash deploy/demo/setup-server.sh
```

El script ([deploy/demo/setup-server.sh](../deploy/demo/setup-server.sh)) se puede repetir sin problemas y hace todo esto:

1. Actualiza Ubuntu e instala `git`, `python3`, `rclone`, `fail2ban`, `jq`, `htop`, `dnsutils` y otras utilidades.
2. Instala **Docker Engine** y **Docker Compose** desde el repositorio oficial de Docker, que publica paquetes ARM64.
3. Abre los puertos 80 y 443 en el firewall interno y guarda las reglas para que sobrevivan a los reinicios.
4. Crea 2 GB de *swap*, fija la zona horaria de Buenos Aires y activa los parches de seguridad automáticos.
5. Configura SSH para aceptar solo claves y rechazar el login de root.

Al terminar, **cerrá la sesión SSH y volvé a entrar**. Hace falta para usar `docker` sin `sudo`:

```bash
exit
```

```powershell
ssh -i $HOME\.ssh\remiseria_demo ubuntu@<IP_DEL_SERVIDOR>
```

Comprobación: `docker run --rm hello-world` debe mostrar *Hello from Docker!*.

---

## Etapa 5. Descargar el proyecto

El repositorio es privado y **no hay que hacerlo público**. Se usa una **deploy key**: una clave SSH de **solo lectura** que sirve únicamente para este repositorio.

### 5.1 Crear la clave en el servidor

```bash
ssh-keygen -t ed25519 -f ~/.ssh/deploy_backend -N "" -C "remiseria-demo-deploy"
cat ~/.ssh/deploy_backend.pub
```

### 5.2 Autorizarla en GitHub

Lo hace alguien con permisos de administración sobre el repositorio:

1. En GitHub: repositorio del backend → **Settings** → **Deploy keys** → **Add deploy key**.
2. Title: `remiseria-demo (Oracle)`. Key: pegar la línea que mostró `cat`.
3. **Dejar sin marcar** *Allow write access*: la clave tiene que ser de solo lectura.
4. **Add key**.

### 5.3 Clonar

```bash
cat >> ~/.ssh/config <<'EOF'
Host github-backend
    HostName github.com
    User git
    IdentityFile ~/.ssh/deploy_backend
    IdentitiesOnly yes
EOF
chmod 600 ~/.ssh/config

sudo mkdir -p /opt/remiseria && sudo chown "$USER":"$USER" /opt/remiseria
git clone git@github-backend:<OWNER>/<REPO>.git /opt/remiseria/backend
cd /opt/remiseria/backend
git checkout develop
```

`<OWNER>/<REPO>` es la ruta del repositorio en GitHub, la misma que aparece en su URL. Cuando pregunte si confiás en `github.com`, escribí `yes`.

> Si todavía no corriste la etapa 4, este es el momento: `sudo bash deploy/demo/setup-server.sh`.

---

## Etapa 6. Configurar el entorno

Necesitás haber elegido el subdominio de DuckDNS (etapa 7.1). Podés reservarlo ahora y apuntarlo a la IP después.

```bash
cd /opt/remiseria/backend
deploy/demo/preparar-entorno.sh <SUBDOMINIO>.duckdns.org
```

El script ([deploy/demo/preparar-entorno.sh](../deploy/demo/preparar-entorno.sh)):

- crea `.env.demo` a partir de [deploy/env/demo.env.example](../deploy/env/demo.env.example), con **permisos 600** (solo tu usuario lo puede leer). Git lo ignora;
- **genera en el servidor** todos los secretos: `APP_KEY`, contraseñas de MySQL y Redis, y las claves de Reverb. No se muestran en pantalla;
- crea la clave de cifrado de los backups en `/etc/remiseria/backup.key`;
- muestra la URL de la API, la del WebSocket y la clave pública de Reverb para los frontends;
- se niega a pisar un `.env.demo` que ya exista.

> **Guardá una copia de `/etc/remiseria/backup.key` fuera del servidor**, por ejemplo en un gestor de contraseñas. Para verla: `cat /etc/remiseria/backup.key`. Sin ella los backups no se pueden abrir.

### Variables

Para editarlas: `nano .env.demo`. Se guarda con Ctrl+O, Enter, y se sale con Ctrl+X. Después de cualquier cambio hay que correr `deploy/demo/deploy.sh`: la configuración se carga al arrancar los contenedores.

**Obligatorias.** Ya quedan completas con el script:

| Variable | Valor |
|---|---|
| `APP_ENV` / `APP_DEBUG` | `production` / `false`. La demo es pública y tiene todos los controles de producción |
| `APP_KEY`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `REDIS_PASSWORD`, `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | generadas |
| `APP_URL`, `SERVER_NAME`, `MERCADOPAGO_NOTIFICATION_URL` | con tu dominio |
| `DB_DATABASE` | `remiseria_demo`: base propia de la demo |
| `DEMO_DATOS_PERMITIDOS` | `true`. Habilita `DemoSeguroSeeder`. En producción no se define |

**Revisar según dónde corra el panel web:**

| Variable | Ejemplo | Para qué |
|---|---|---|
| `CORS_ALLOWED_ORIGINS` | `http://localhost:5173` (panel corriendo en tu PC) o `https://<dominio-del-panel>` | Orígenes completos (esquema, host y puerto) que pueden llamar a la API desde un navegador. Separados por coma, **nunca** `*` |
| `REVERB_ALLOWED_ORIGINS` | `<SUBDOMINIO>.duckdns.org,localhost` | **Solo hosts** (sin `https://` ni puerto) que pueden abrir el WebSocket. El primero es el *Origin* fijo de las apps móviles; agregá el host del panel |

**Opcionales:**

| Variable | Por defecto | Para activarla |
|---|---|---|
| `MAPAS_DRIVER`, `ORS_API_KEY` | `ninguno`: cotiza con las zonas de contingencia | Crear una clave gratuita en https://account.heigit.org (plan *Standard*, sin tarjeta), poner `MAPAS_DRIVER=ors` y `ORS_API_KEY=<clave>` |
| `MERCADOPAGO_*` | vacío: cobros digitales apagados (503) y se cobra en efectivo | Ver [Mercado Pago en modo prueba](#mercado-pago-en-modo-prueba) |
| `MAIL_*` | `MAIL_MAILER=log`: no envía correos | Ver [Correo](#correo) |
| `PUSH_DRIVER` | `expo` | Ya funciona con las apps compiladas con Expo. `EXPO_ACCESS_TOKEN` solo si activaste *Enhanced Security for Push* en Expo |
| `ADMIN_PASSWORD` | vacío: se genera una al azar y se muestra una vez | Dejarlo vacío es lo más seguro |

**Nunca** pongas en `.env.demo` credenciales productivas de Mercado Pago, ni claves de Google Maps, que requieren facturación.

---

## Etapa 7. Configurar dominio y HTTPS

### 7.1 Subdominio gratuito en DuckDNS

1. Entrá a https://www.duckdns.org e iniciá sesión con GitHub, Google u otra cuenta de las que ofrece.
2. En *sub domain* escribí el nombre que quieras (por ejemplo `remiserialh-demo`) y apretá **add domain**. Tu dominio queda `<SUBDOMINIO>.duckdns.org`.
3. En la fila del subdominio, en *current ip*, escribí `<IP_DEL_SERVIDOR>` y apretá **update ip**.
4. Comprobá desde el servidor, en 1 o 2 minutos:

```bash
dig +short <SUBDOMINIO>.duckdns.org @1.1.1.1
```

Tiene que responder `<IP_DEL_SERVIDOR>`.

**Por qué DuckDNS y no `nip.io` o `sslip.io`:** `duckdns.org` figura en la [Public Suffix List](https://publicsuffix.org/list/public_suffix_list.dat) (verificado el 2026-12-11), así que Let's Encrypt cuenta sus límites **por cada subdominio**. Con `nip.io` y `sslip.io`, que no figuran, los límites se comparten con todos sus usuarios y la emisión puede fallar.

Si la IP del servidor cambia (por ejemplo, si recreás la instancia), repetí el paso 3.

### 7.2 Certificado HTTPS

```bash
cd /opt/remiseria/backend
deploy/demo/obtener-certificado.sh <TU_CORREO>
```

El script ([deploy/demo/obtener-certificado.sh](../deploy/demo/obtener-certificado.sh)):

1. comprueba que `<SUBDOMINIO>.duckdns.org` apunte a **este** servidor y que el puerto 80 esté libre;
2. pide el certificado a Let's Encrypt (validación por HTTP en el puerto 80);
3. lo guarda en `deploy/certbot/conf/`, que Git ignora.

El correo es opcional. Para ensayar sin gastar los límites de Let's Encrypt: `deploy/demo/obtener-certificado.sh --prueba`. Emite un certificado de prueba que los navegadores no aceptan; para cambiarlo por el real, borrá `deploy/certbot/conf` con `sudo rm -rf` y repetí sin `--prueba`.

**Renovación:** automática. El servicio `certbot` de `compose.prod.yaml` revisa cada 12 horas y renueva cuando faltan menos de 30 días; NGINX recarga los certificados cada 12 horas. Para comprobar que la renovación funciona:

```bash
docker compose -f compose.prod.yaml --env-file .env.demo --profile tls run --rm --entrypoint certbot certbot renew --dry-run
```

**WSS:** no hace falta nada más. NGINX atiende `wss://<SUBDOMINIO>.duckdns.org/app/<REVERB_APP_KEY>` en el puerto 443 con el mismo certificado y lo reenvía a Reverb por la red interna de Docker.

---

## Etapa 8. Levantar el backend

```bash
cd /opt/remiseria/backend
deploy/demo/deploy.sh --primera-vez
```

[deploy/demo/deploy.sh](../deploy/demo/deploy.sh) hace, en orden:

1. Comprueba que `.env.demo` esté completo y con permisos 600, que exista el certificado y que `APP_DEBUG=false`.
2. Construye las imágenes `app` (PHP 8.5-FPM) y `nginx` para ARM64. **La primera vez tarda entre 5 y 15 minutos.**
3. Levanta MySQL y Redis y espera a que estén sanos.
4. Corre las migraciones.
5. Solo con `--primera-vez`: crea el administrador y los datos de demostración ([etapa 9](#etapa-9-inicializar-la-base-de-datos)).
6. Levanta todos los servicios (`nginx`, `app`, `queue`, `scheduler`, `reverb`, `mysql`, `redis` y `certbot`), con reinicio automático.
7. Corre la verificación completa (`health-check.sh`).

Los datos viven en **volúmenes de Docker** (`mysql`, `redis`, `comprobantes`, `logs`), que sobreviven a reinicios del servidor, a reconstrucciones y a actualizaciones. `deploy.sh` nunca borra datos.

Al terminar, abrí en el navegador `https://<SUBDOMINIO>.duckdns.org/up`. Tiene que mostrar una página de estado sin errores.

---

## Etapa 9. Inicializar la base de datos

`deploy.sh --primera-vez` ya lo hizo. Esta etapa explica qué se cargó y cómo repetirlo.

> **Copiá las contraseñas que mostró la etapa 8 en ese mismo momento.** No se guardan en ningún lado y no se vuelven a mostrar.

| Seeder | Qué carga | ¿Seguro en un servidor público? |
|---|---|---|
| `AdminSeeder` | Cuenta `admin@remiserialh.com` con una contraseña **aleatoria** de 32 caracteres, o con `ADMIN_PASSWORD` si la definiste | Sí |
| `DemoSeguroSeeder` | Marcas, una tarifa vigente (si no había), 4 **zonas tarifarias de contingencia** de ejemplo (si no había), 2 pasajeros y 3 conductores con vehículo, todos ficticios (`@example.com`, DNI 90.000.0xx), con **contraseñas aleatorias** que se muestran una sola vez | Sí. Solo corre con `DEMO_DATOS_PERMITIDOS=true`, no duplica nada si se repite y nunca usa la contraseña `password` |
| `DemoDataSeeder` | 23 cuentas con la contraseña conocida `password` | **No.** Se niega a correr con `APP_ENV=production`, y además necesita Faker, que no está en la imagen |
| `DatabaseSeeder` (`db:seed` sin `--class`) | Llama a todos los anteriores | **No usar** en la demo |

Comandos sueltos, por ejemplo para repetir un paso:

```bash
alias rlh='docker compose -f /opt/remiseria/backend/compose.prod.yaml --env-file /opt/remiseria/backend/.env.demo'
rlh run --rm app php artisan migrate --force
rlh run --rm app php artisan db:seed --class=AdminSeeder --force
rlh run --rm app php artisan db:seed --class=DemoSeguroSeeder --force
```

Para que el alias `rlh` quede guardado: `echo "alias rlh='docker compose -f /opt/remiseria/backend/compose.prod.yaml --env-file /opt/remiseria/backend/.env.demo'" >> ~/.bashrc`.

**Si perdiste una contraseña de demo:** iniciá sesión como administrador en el panel y cambiala desde la gestión de conductores, o pedí la recuperación de contraseña (ver [Correo](#correo)).

**Tarifa y zonas:** se editan desde el panel web, en Tarifas y Zonas tarifarias. Los montos de ejemplo son ficticios.

**Verificación de relaciones:** `deploy.sh` corre el health-check, y la [etapa 12](#etapa-12-probar-la-aplicación) prueba el circuito completo con viajes reales.

**Nunca** ejecutes `migrate:fresh`, `migrate:reset`, `db:wipe` ni `docker compose down -v` en el servidor: borran la base.

---

## Etapa 10. Configurar y verificar servicios

```bash
cd /opt/remiseria/backend
deploy/demo/health-check.sh
```

Solo lee, no cambia nada. Comprueba:

| Grupo | Qué verifica |
|---|---|
| Contenedores | Los 8 servicios corriendo; `nginx`, `app`, `reverb`, `mysql` y `redis` además *healthy* |
| HTTPS y API | `/up` responde 200, HTTP redirige a HTTPS, la API exige token (401) y el certificado vence en más de 10 días |
| WebSockets | `wss://…/app/<clave>` acepta la conexión (101) y la API interna de Reverb (`/apps/`) no es pública |
| Archivos privados | `.env`, comprobantes, `composer.json` y la documentación de la API dan 404 |
| Puertos | MySQL, Redis, Reverb y PHP-FPM no escuchan fuera de Docker; solo NGINX publica puertos |
| Colas y scheduler | La cola no se acumula, no hay trabajos fallidos, el scheduler corrió en los últimos 3 minutos y no hay migraciones pendientes |
| Demo | `APP_DEBUG=false` y Mercado Pago apagado o en modo prueba. Si hay un token con `MERCADOPAGO_SANDBOX` distinto de `true`, **falla** |
| Recursos | Disco y memoria |

Si recién levantaste el backend, el chequeo del scheduler puede pedir que lo repitas en 2 minutos: las tareas corren al cambiar el minuto.

Qué hace cada servicio:

| Servicio | Función | Si se cae |
|---|---|---|
| `nginx` | HTTPS, API y proxy de WebSockets | No hay acceso. Se reinicia solo |
| `app` | PHP-FPM, la API | NGINX responde 502. Se reinicia solo |
| `queue` | Asignación de conductores, difusión en tiempo real, push, comprobantes | Los viajes no se asignan. Los trabajos fallidos quedan en `failed_jobs` |
| `scheduler` | Despacho de reservas, supervisión de búsquedas, conciliación de pagos | Las reservas no se despachan |
| `reverb` | WebSockets | No hay actualizaciones en vivo; el resto funciona |
| `mysql`, `redis` | Datos, cache y colas | Nada funciona. Se reinician solos |
| `certbot` | Renovación del certificado | El certificado vence en 90 días |

Servicios externos:

```bash
rlh exec app php artisan mapas:estado            # proveedor de mapas y cuota usada
rlh exec app php artisan mapas:estado --probar   # consume 1 consulta de openrouteservice
rlh exec app php artisan schedule:list           # tareas programadas
```

---

## Etapa 11. Conectar las aplicaciones

Valores para los frontends. `<REVERB_APP_KEY>` es la clave pública que mostró `preparar-entorno.sh`; para verla de nuevo: `grep ^REVERB_APP_KEY= .env.demo`. **El `REVERB_APP_SECRET` nunca va en los frontends.**

### App móvil (Expo), archivo `.env`

```env
EXPO_PUBLIC_API_URL=https://<SUBDOMINIO>.duckdns.org/api/v1
EXPO_PUBLIC_REVERB_APP_KEY=<REVERB_APP_KEY>
EXPO_PUBLIC_REVERB_HOST=<SUBDOMINIO>.duckdns.org
EXPO_PUBLIC_REVERB_PORT=443
EXPO_PUBLIC_REVERB_SCHEME=https
EXPO_PUBLIC_REVERB_ORIGIN=https://<SUBDOMINIO>.duckdns.org
```

- Las variables `EXPO_PUBLIC_*` quedan **embebidas al compilar**: después de cambiarlas hay que generar una compilación nueva de la app.
- `EXPO_PUBLIC_REVERB_ORIGIN` es el encabezado *Origin* que envía la app. Su host tiene que estar en `REVERB_ALLOWED_ORIGINS`: `preparar-entorno.sh` ya lo deja así.
- Pagos con tarjeta en la app: necesitan además `EXPO_PUBLIC_PAGOS_BASE_URL`, una página propia con HTTPS que no forma parte de este backend. Sin ella, la demo se prueba con **efectivo**.

### Panel web (Vite), archivo `.env`

```env
VITE_API_URL=https://<SUBDOMINIO>.duckdns.org/api/v1
VITE_REVERB_APP_KEY=<REVERB_APP_KEY>
VITE_REVERB_HOST=<SUBDOMINIO>.duckdns.org
VITE_REVERB_PORT=443
VITE_REVERB_SCHEME=https
```

Y en el `.env.demo` del servidor, según dónde corra el panel:

| El panel corre en… | `CORS_ALLOWED_ORIGINS` | agregar a `REVERB_ALLOWED_ORIGINS` |
|---|---|---|
| tu PC con `npm run dev` | `http://localhost:5173` | `localhost` |
| un hosting estático con dominio `<PANEL>` | `https://<PANEL>` | `<PANEL>` |

Después de editar `.env.demo`: `deploy/demo/deploy.sh`.

### Comprobar la conexión

- API, desde tu PC: `curl https://<SUBDOMINIO>.duckdns.org/up`.
- Login: `curl -X POST https://<SUBDOMINIO>.duckdns.org/api/v1/auth/login -H "Content-Type: application/json" -H "Accept: application/json" -d "{\"email\":\"pasajero1@example.com\",\"password\":\"<CONTRASEÑA>\"}"` debe devolver un token.
- WebSocket: en el panel, el indicador de tiempo real. En la app, iniciá sesión como conductor, ponete en servicio y pedí un viaje desde otra cuenta: la oferta tiene que llegar en segundos.
- Si el WebSocket se rechaza con `Origin not allowed` (código 4009), falta el host en `REVERB_ALLOWED_ORIGINS`.
- Si el navegador muestra un error de CORS, falta el origen del panel en `CORS_ALLOWED_ORIGINS`.

---

## Etapa 12. Probar la aplicación

Checklist para hacer antes de mostrársela al cliente, con las cuentas de la etapa 9:

- [ ] `deploy/demo/health-check.sh` termina con **"Todo en orden."**
- [ ] `https://<SUBDOMINIO>.duckdns.org/up` abre con candado (certificado válido).
- [ ] **Panel:** iniciar sesión con `admin@remiserialh.com`; ver conductores, vehículos, tarifa y zonas.
- [ ] **Conductor** (`conductor1@example.com`): iniciar sesión en la app, ponerse **en servicio** y aceptar el permiso de ubicación.
- [ ] **Pasajero** (`pasajero1@example.com`): iniciar sesión, cotizar un viaje en La Plata y solicitarlo con **efectivo**.
- [ ] La **oferta** le llega al conductor en segundos (cola + Reverb + push).
- [ ] El conductor acepta, inicia y finaliza el viaje. El pasajero ve los cambios de estado y la ubicación en vivo.
- [ ] Chat entre pasajero y conductor durante el viaje.
- [ ] Registrar el pago en efectivo y descargar el comprobante.
- [ ] El panel muestra el viaje en el despacho en vivo y en los reportes.
- [ ] Reiniciar el servidor (`sudo reboot`), esperar 2 minutos y repetir el health-check: todo vuelve solo y los datos siguen.

Funcionalidades que dependen de configuración externa:

| Funcionalidad | Qué hace falta |
|---|---|
| Cotización por distancia real | `ORS_API_KEY`. Sin ella, cotiza por zonas, que es la contingencia documentada |
| Pagos con tarjeta o QR | Credenciales de **prueba** de Mercado Pago y la página de `EXPO_PUBLIC_PAGOS_BASE_URL` |
| Correo de recuperación de contraseña | SMTP. Sin él, el código queda en los logs |
| Notificaciones push | Una compilación de la app con Expo |

### Mercado Pago en modo prueba

La demo **no puede cobrar de verdad** mientras el token esté vacío (configuración por defecto) o sea de una cuenta de prueba. Para probar pagos:

1. En https://www.mercadopago.com.ar/developers → **Tus integraciones** → crear una aplicación.
2. Usar **solo las credenciales de prueba** de esa aplicación, o las de un *usuario de prueba*. **Nunca las de producción.**
3. En `.env.demo`: `MERCADOPAGO_ACCESS_TOKEN=<token de prueba>`, `MERCADOPAGO_PUBLIC_KEY=<clave pública de prueba>`, `MERCADOPAGO_SANDBOX=true`.
4. Webhooks, en la aplicación de Mercado Pago, en **modo prueba**: URL `https://<SUBDOMINIO>.duckdns.org/api/v1/webhooks/mercadopago`, evento **Pagos**. Copiar la clave secreta en `MERCADOPAGO_WEBHOOK_SECRET`.
5. `deploy/demo/deploy.sh` y `deploy/demo/health-check.sh`. Va a mostrar un aviso recordando que el token tiene que ser de prueba.

El procedimiento detallado de validación en sandbox está en [seguridad-y-despliegue.md](seguridad-y-despliegue.md#validación-de-mercado-pago-en-sandbox).

### Correo

Con `MAIL_MAILER=log` no se envían correos. El código de recuperación de contraseña queda en los logs:

```bash
rlh logs --since 10m app queue | grep -i -A5 "codigo\|código"
```

Para enviar correos de verdad hace falta un proveedor SMTP. El remitente tiene que ser de un dominio con SPF y DKIM, o los correos llegan a spam. Completar `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` y `MAIL_FROM_ADDRESS` con los datos del proveedor. No es necesario para la demo.

---

## Etapa 13. Mantenimiento

Todos los comandos se corren en `/opt/remiseria/backend`, con el alias `rlh` de la etapa 9.

### Consultar logs

```bash
rlh ps                                  # estado de cada servicio
rlh logs --tail 100 app                 # API
rlh logs --tail 100 queue               # asignaciones, difusiones, push
rlh logs --tail 100 reverb              # WebSockets
rlh logs --tail 100 nginx               # accesos y errores HTTP
rlh logs -f --since 5m                  # todo, en vivo (Ctrl+C para salir)
```

Los logs rotan solos: 10 MB × 5 archivos por servicio.

### Reiniciar servicios

```bash
rlh restart queue                       # un servicio
rlh restart                             # todos (sin perder datos)
```

Después de editar `.env.demo` no alcanza con `restart`: corré `deploy/demo/deploy.sh`.

### Actualizar el backend

```bash
cd /opt/remiseria/backend
git pull
deploy/demo/deploy.sh
```

`deploy.sh` hace un **backup antes de migrar**, reconstruye las imágenes, corre las migraciones, recrea los servicios y verifica todo.

### Ejecutar migraciones

```bash
rlh run --rm app php artisan migrate:status
rlh run --rm app php artisan migrate --force
```

### Backups

Backup cifrado de la base y de los comprobantes, con el script existente [deploy/backup/backup.sh](../deploy/backup/backup.sh):

```bash
RLH_ENV_FILE=.env.demo BACKUP_CLAVE_ARCHIVO=/etc/remiseria/backup.key deploy/backup/backup.sh
ls -lh deploy/backup/archivos.local/
```

Automático, todos los días a las 03:15:

```bash
(crontab -l 2>/dev/null; echo '15 3 * * * cd /opt/remiseria/backend && RLH_ENV_FILE=.env.demo BACKUP_CLAVE_ARCHIVO=/etc/remiseria/backup.key deploy/backup/backup.sh >> $HOME/backup.log 2>&1') | crontab -
```

**Bajá las copias a tu PC**, porque si Oracle recupera la instancia, se pierden con ella. Desde PowerShell, en tu PC:

```powershell
mkdir $HOME\remiseria-backups -Force
scp -i $HOME\.ssh\remiseria_demo "ubuntu@<IP_DEL_SERVIDOR>:/opt/remiseria/backend/deploy/backup/archivos.local/*" $HOME\remiseria-backups\
```

Como alternativa automática y gratuita, podés usar un bucket privado de Object Storage de Oracle (20 GB Always Free) con `rclone`. Está explicado en [DESPLIEGUE_ORACLE_CLOUD.md](DESPLIEGUE_ORACLE_CLOUD.md#8-backups): poné el remoto en `BACKUP_RCLONE_DESTINO`. Pero esa copia también se pierde si se pierde la cuenta.

### Restaurar información

**Prueba de restauración**: restaura en una base aparte, verifica cada comprobante y la borra. No toca la base en uso:

```bash
RLH_ENV_FILE=.env.demo BACKUP_CLAVE_ARCHIVO=/etc/remiseria/backup.key deploy/backup/restore.sh deploy/backup/archivos.local/<ARCHIVO>.tar.enc
```

**Restauración real**, por ejemplo en un servidor nuevo después de perder el anterior:

1. Etapas 2 a 7 en el servidor nuevo. Usá la **misma** `/etc/remiseria/backup.key` (copiala antes de correr `preparar-entorno.sh`) y actualizá la IP en DuckDNS.
2. Subí el backup desde tu PC: `scp -i $HOME\.ssh\remiseria_demo $HOME\remiseria-backups\<ARCHIVO>.* ubuntu@<IP_NUEVA>:/tmp/`.
3. En el servidor:

```bash
cd /opt/remiseria/backend
deploy/demo/deploy.sh --primera-vez          # crea la estructura y servicios
RLH_ENV_FILE=.env.demo BACKUP_CLAVE_ARCHIVO=/etc/remiseria/backup.key \
  deploy/backup/restore.sh /tmp/<ARCHIVO>.tar.enc --reemplazar-base-actual --restaurar-comprobantes
deploy/demo/health-check.sh
```

`restore.sh` pide confirmar escribiendo el nombre de la base. Detalles en [deploy/backup/README.md](../deploy/backup/README.md).

### Diagnosticar errores

| Síntoma | Causa probable | Qué hacer |
|---|---|---|
| El navegador no conecta | Puertos cerrados | Revisar la Security List (etapa 3.1) y `sudo iptables -L INPUT -n` |
| Error de certificado | DuckDNS apunta a otra IP, o el certificado venció | `dig +short <SUBDOMINIO>.duckdns.org`; `rlh logs certbot` |
| 502 Bad Gateway | `app` o `reverb` caídos o reiniciándose | `rlh ps`; `rlh logs --tail 50 app`; `rlh restart app` |
| WebSocket `Origin not allowed` (4009) | Falta el host en `REVERB_ALLOWED_ORIGINS` | Editar `.env.demo` y `deploy/demo/deploy.sh` |
| Error de CORS en el panel | Falta el origen en `CORS_ALLOWED_ORIGINS` | Ídem |
| No llegan ofertas a los conductores | Worker caído, o el conductor no está en servicio o no tiene ubicación | `rlh logs --tail 50 queue`; `rlh exec app php artisan queue:failed` |
| Trabajos fallidos | Reverb o un servicio externo no respondió | Corregir la causa y `rlh exec app php artisan queue:retry all` |
| "Host not allowed" o 444 | Se accedió por IP o por otro nombre | Usar siempre `https://<SUBDOMINIO>.duckdns.org` |
| Disco lleno | Imágenes viejas | `docker system df`; `docker image prune -f` |
| La instancia desapareció | Recuperación por inactividad | Restauración real (arriba) |

### Detener o eliminar el servidor

- **Pausar la demo** sin borrar nada: `rlh --profile tls stop`. Para volver: `deploy/demo/deploy.sh`.
- **Apagar la VM:** consola de Oracle → Instances → `remiseria-demo` → **Stop**. Una instancia detenida no consume cupo de cómputo, pero su disco sigue existiendo, dentro de los 200 GB gratuitos.
- **Eliminar todo:**
  1. Bajá un último backup a tu PC.
  2. Instances → `remiseria-demo` → **Terminate**, marcando *Permanently delete the attached boot volume*.
  3. Si reservaste una IP pública, liberala en Networking → IP Management → Reserved public IPs.
  4. En DuckDNS, borrá el subdominio.
  5. En GitHub, eliminá la deploy key (Settings → Deploy keys).

---

## Anexo A. Proveedores evaluados

Investigación del **2026-12-11**, con documentación y páginas de precios oficiales. Requisitos de este backend: MySQL 8.4 (con tipos espaciales, `ST_Distance_Sphere` e índices espaciales, que no se pueden reemplazar por SQLite ni Postgres), Redis, un proceso de WebSockets persistente (Reverb), un worker continuo, un scheduler, disco persistente para los comprobantes y HTTPS.

| Proveedor | Tipo de gratuidad | Recursos gratuitos | Docker / Compose | MySQL 8.4 | Worker, scheduler y WebSockets | Disco persistente | Suspensión | ¿Corre el backend completo? |
|---|---|---|---|---|---|---|---|---|
| **Oracle Cloud** | **Gratuito permanente** (Always Free) | VM ARM 2 OCPU / 12 GB; 200 GB de disco; 10 TB/mes de salida | Sí (VM propia) | Sí, en contenedor | Sí | Sí | Puede recuperar instancias ociosas 7 días | **Sí** |
| Google Cloud | Gratuito permanente (Free Tier), con cuenta de facturación y tarjeta | 1 VM e2-micro (1 GB de RAM), 30 GB de disco, 1 GB/mes de salida; solo en regiones de EE. UU. | Sí (VM propia) | Sí, pero 1 GB de RAM para todo el stack | Sí, muy justo | Sí | No | Técnicamente sí, pero con 1 GB de RAM y 1 GB/mes de tráfico no es usable para una demo con mapas y WebSockets |
| AWS | **Créditos temporales** (*Free plan*): USD 100 al registrarse, más hasta USD 100 por actividades | Las instancias que alcancen los créditos, por **6 meses** como máximo | Sí (VM propia) | Sí | Sí | Sí | La cuenta se cierra a los 6 meses o al agotar los créditos; los datos se conservan 90 días | **Sí, por un tiempo limitado** |
| Railway | Crédito mensual: plan Free de USD 5/mes, más una prueba de 30 días | Hasta 3 servicios de 1 vCPU / 0,5 GB cada uno; 1 volumen de 0,5 GB | Contenedores sí; Compose no | Sí (plantilla, 0,5 GB) | Los servicios **duermen** tras 5–10 minutos sin tráfico saliente | 0,5 GB | Sí | **No**: 7 procesos no entran en 3 servicios de 0,5 GB, y Reverb y el worker no pueden dormir |
| Render | Gratuito con limitaciones | Web service de 0,1 CPU / 512 MB; Postgres gratis 30 días; Key Value solo en memoria | Contenedor sí | **No** (solo Postgres) | **No**: workers y cron no tienen plan gratuito | **No** en el plan gratuito | Se duerme a los 15 minutos | **No** |

Fuentes oficiales consultadas el 2026-12-11:

- Oracle: [Always Free Resources](https://docs.oracle.com/en-us/iaas/Content/FreeTier/freetier_topic-Always_Free_Resources.htm) y [resourceref](https://docs.oracle.com/en-us/iaas/Content/FreeTier/resourceref.htm).
- Google Cloud: [Free cloud features](https://docs.cloud.google.com/free/docs/free-cloud-features).
- AWS: [Free Tier FAQs](https://aws.amazon.com/free/free-tier-faqs/), [Free tier plans](https://docs.aws.amazon.com/awsaccountbilling/latest/aboutv2/free-tier-plans.html) y [aws.amazon.com/free](https://aws.amazon.com/free/).
- Railway: [Free Plan](https://docs.railway.com/pricing/free-plan).
- Render: [Deploy for Free](https://render.com/docs/free).
- DNS y certificados: [Public Suffix List](https://publicsuffix.org/list/public_suffix_list.dat), [DuckDNS](https://www.duckdns.org/spec.jsp) y [límites de Let's Encrypt](https://letsencrypt.org/docs/rate-limits/).

### Decisión

- **Recomendado: Oracle Cloud Always Free.** Es la única opción gratuita sin vencimiento que corre todo el backend sin recortar funcionalidades, y la infraestructura del repo ya estaba pensada para esa VM ARM.
- **Alternativa: AWS *Free plan***, si Oracle no da capacidad ARM o rechaza el registro. Según la documentación oficial, en el *Free plan* **no se generan cargos** salvo que la cuenta se pase al *Paid plan*. Dura 6 meses como máximo, o hasta agotar los créditos. La guía se aplica igual desde la etapa 3: es una VM Ubuntu 24.04, ARM (Graviton) o x86, con los puertos 80 y 443 abiertos en el *Security Group*. **No verificado:** qué tipos de instancia exactos cubre el plan y si la IPv4 pública consume créditos. Revisalo en la consola antes de crear la instancia, y elegí una con **al menos 2 GB de RAM**.
- **Descartados:** Railway y Render, porque obligan a quitar el worker, Reverb o MySQL, o a pagar. Google Cloud, porque 1 GB de RAM y 1 GB de tráfico mensual no alcanzan para una demo usable.

---

## Anexo B. Costos y límites a vigilar

| Recurso | Límite gratuito | Uso de la demo | Riesgo |
|---|---|---|---|
| VM A1 | 2 OCPU / 12 GB | 2 OCPU / 12 GB (o 1 / 6) | Ninguno mientras diga *Always Free-eligible* |
| Disco | 200 GB en total | 50 GB | No agregar volúmenes que superen los 200 GB |
| Tráfico de salida | 10 TB/mes | Muy bajo | Ninguno |
| Object Storage (opcional) | 20 GB | Backups de pocos MB | Retención de 30 días |
| openrouteservice | Plan *Standard* gratuito; el backend se limita a 1.900 consultas por día | Según el uso | Al llegar al tope cotiza por zonas, no cobra |
| Google Maps | — | **No se usa** | Requiere facturación: no activarlo |
| Mercado Pago | — | Apagado o en prueba | El health-check falla si hay un token sin `MERCADOPAGO_SANDBOX=true` |
| DuckDNS, Let's Encrypt y Expo Push | Gratuitos | — | Ninguno |

Para no generar cargos:

- **No pases la cuenta de Oracle a *Pay As You Go*** sin decidirlo antes. Una cuenta paga mantiene los recursos Always Free sin costo, pero cobra todo lo que no sea Always Free.
- Antes de crear cualquier recurso, confirmá que diga *Always Free-eligible*.
- Recomendado: Billing & Cost Management → **Budgets** → crear un presupuesto de USD 1 con alerta por correo.
- No actives Google Maps, servicios de correo pagos ni créditos de prueba de otros servicios.
- Para cortar todo consumo: [Detener o eliminar el servidor](#detener-o-eliminar-el-servidor).
