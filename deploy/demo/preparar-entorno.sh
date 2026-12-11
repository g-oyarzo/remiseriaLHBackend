#!/usr/bin/env bash
# =============================================================================
# Crea .env.demo a partir de deploy/env/demo.env.example, con todos los
# secretos generados en este servidor. Guía: docs/DEPLOY_DEMO_GRATIS.md, etapa 6.
#
#   deploy/demo/preparar-entorno.sh <subdominio>.duckdns.org
#
# - No pisa un .env.demo existente.
# - Genera APP_KEY, contraseñas de MySQL y Redis, y las claves de Reverb.
# - Deja .env.demo con permisos 600 (solo tu usuario lo puede leer).
# - Crea la clave de cifrado de los backups en /etc/remiseria/backup.key.
# Los secretos no se muestran en pantalla, salvo la clave pública de Reverb
# (la necesitan los frontends).
# =============================================================================
source "$(dirname "${BASH_SOURCE[0]}")/_comun.sh"

DOMINIO="${1:-}"
[ -n "$DOMINIO" ] || fallar "uso: deploy/demo/preparar-entorno.sh <subdominio>.duckdns.org"
DOMINIO="${DOMINIO#https://}"
DOMINIO="${DOMINIO%/}"
[[ "$DOMINIO" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] \
    || fallar "'$DOMINIO' no parece un dominio válido (solo minúsculas, números, guiones y puntos)."
requerir_comando openssl "Instalalo con: sudo apt-get install -y openssl"

PLANTILLA="deploy/env/demo.env.example"
[ -f "$PLANTILLA" ] || fallar "no existe $PLANTILLA (¿estás en la carpeta del proyecto?)"
[ ! -e "$ENV_DEMO" ] || fallar "$ENV_DEMO ya existe: no se pisa. Si querés empezar de cero, borralo primero (perderás sus secretos)."

paso "Creando $ENV_DEMO para $DOMINIO"
umask 077
TEMPORAL="$(mktemp "$RAIZ/.env.demo.XXXXXX")"
trap 'rm -f "$TEMPORAL"' EXIT
cp "$PLANTILLA" "$TEMPORAL"

poner() { # poner VARIABLE valor  (solo reemplaza __GENERAR__)
    sed -i "s|^$1=__GENERAR__\$|$1=$2|" "$TEMPORAL"
}
poner APP_KEY "base64:$(openssl rand -base64 32)"
poner DB_PASSWORD "$(openssl rand -hex 24)"
poner DB_ROOT_PASSWORD "$(openssl rand -hex 24)"
poner REDIS_PASSWORD "$(openssl rand -hex 24)"
poner REVERB_APP_ID "$(( $(od -An -N3 -tu4 /dev/urandom | tr -d ' ') % 900000 + 100000 ))"
poner REVERB_APP_KEY "$(openssl rand -hex 10)"
poner REVERB_APP_SECRET "$(openssl rand -hex 32)"
sed -i "s|__DOMINIO__|$DOMINIO|g" "$TEMPORAL"

if grep -qE '^[A-Z_]+=.*(__GENERAR__|__DOMINIO__)' "$TEMPORAL"; then
    fallar "quedaron valores sin completar: $(grep -oE '^[A-Z_]+=__[A-Z]+__' "$TEMPORAL" | tr '\n' ' ' || true)"
fi
chmod 600 "$TEMPORAL"
mv "$TEMPORAL" "$ENV_DEMO"
trap - EXIT
ok "$ENV_DEMO creado con permisos 600"

paso "Clave de cifrado de los backups"
CLAVE_BACKUP=/etc/remiseria/backup.key
if [ -s "$CLAVE_BACKUP" ]; then
    ok "ya existía $CLAVE_BACKUP (no se cambió)"
else
    sudo install -d -m 0700 -o "$(id -u)" -g "$(id -g)" /etc/remiseria
    openssl rand -base64 48 > "$CLAVE_BACKUP"
    chmod 600 "$CLAVE_BACKUP"
    ok "creada $CLAVE_BACKUP"
    aviso "Guardá una copia de esa clave FUERA del servidor (gestor de contraseñas): sin ella los backups no se pueden abrir."
    aviso "Para verla una vez: cat $CLAVE_BACKUP"
fi

paso "Datos para los frontends"
printf '  API:                https://%s/api/v1\n' "$DOMINIO"
printf '  WebSocket:          wss://%s:443/app/%s\n' "$DOMINIO" "$(leer_env REVERB_APP_KEY)"
printf '  REVERB_APP_KEY:     %s   (pública; el secreto NO va en los frontends)\n' "$(leer_env REVERB_APP_KEY)"
printf '\nRevisá en %s: CORS_ALLOWED_ORIGINS y REVERB_ALLOWED_ORIGINS (dónde corre el panel),\n' "$ENV_DEMO"
printf 'y las variables opcionales (ORS_API_KEY, Mercado Pago de prueba, SMTP).\n'
printf 'Siguiente paso (etapa 7): deploy/demo/obtener-certificado.sh\n'
