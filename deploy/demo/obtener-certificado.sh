#!/usr/bin/env bash
# =============================================================================
# Primer certificado HTTPS (Let's Encrypt) para el dominio de la demo.
# Guía: docs/DEPLOY_DEMO_GRATIS.md, etapa 7.
#
#   deploy/demo/obtener-certificado.sh [correo] [--prueba]
#
#   correo    opcional; Let's Encrypt lo usa solo para avisos de la cuenta.
#   --prueba  usa el entorno de pruebas de Let's Encrypt (certificado no
#             válido para navegadores) para ensayar sin gastar los límites.
#
# Comprueba antes que el dominio apunte a ESTE servidor y que el puerto 80
# esté libre. Las renovaciones son automáticas después (servicio certbot de
# compose.prod.yaml, perfil "tls").
# =============================================================================
source "$(dirname "${BASH_SOURCE[0]}")/_comun.sh"

CORREO=""
EXTRA=()
for argumento in "$@"; do
    case "$argumento" in
        --prueba) EXTRA+=(--test-cert) ;;
        *@*) CORREO="$argumento" ;;
        *) fallar "argumento desconocido: $argumento" ;;
    esac
done

requerir_env_demo
requerir_comando docker "Ejecutá antes: sudo bash deploy/demo/setup-server.sh"
requerir_comando dig "Instalalo con: sudo apt-get install -y dnsutils"
DOMINIO="$(leer_env SERVER_NAME)"
CERTIFICADO="deploy/certbot/conf/live/$DOMINIO/fullchain.pem"

# certbot crea live/ con permisos de root (0700): las comprobaciones usan sudo.
if sudo test -f "$CERTIFICADO" && [ ${#EXTRA[@]} -eq 0 ]; then
    ok "ya existe un certificado para $DOMINIO; se renueva solo. Vence: $(sudo openssl x509 -enddate -noout -in "$CERTIFICADO" | cut -d= -f2)"
    exit 0
fi

paso "Comprobando que $DOMINIO apunte a este servidor"
IP_PUBLICA="$(curl -4 -fsS --max-time 10 https://api.ipify.org || true)"
[ -n "$IP_PUBLICA" ] || fallar "no se pudo averiguar la IP pública de este servidor (¿hay salida a Internet?)."
IP_DNS="$(dig +short A "$DOMINIO" @1.1.1.1 | tail -1)"
[ -n "$IP_DNS" ] || fallar "$DOMINIO no tiene registro A. Cargá la IP $IP_PUBLICA en DuckDNS (etapa 7.1) y esperá 1-2 minutos."
[ "$IP_DNS" = "$IP_PUBLICA" ] || fallar "$DOMINIO apunta a $IP_DNS, pero este servidor es $IP_PUBLICA. Corregilo en DuckDNS."
ok "$DOMINIO -> $IP_PUBLICA"

paso "Comprobando que el puerto 80 esté libre"
if grep -q LISTEN <<< "$(ss -ltn '( sport = :80 )')"; then
    fallar "el puerto 80 está en uso. Si NGINX ya está levantado: docker compose -f compose.prod.yaml --env-file $ENV_DEMO stop nginx"
fi
ok "puerto 80 libre"

paso "Pidiendo el certificado a Let's Encrypt"
mkdir -p deploy/certbot/conf deploy/certbot/www
if [ -n "$CORREO" ]; then CUENTA=(--email "$CORREO" --no-eff-email); else CUENTA=(--register-unsafely-without-email); fi
docker run --rm -p 80:80 -v "$RAIZ/deploy/certbot/conf:/etc/letsencrypt" certbot/certbot:v4.1.1 \
    certonly --standalone --non-interactive --agree-tos "${CUENTA[@]}" "${EXTRA[@]}" -d "$DOMINIO"

sudo test -f "$CERTIFICADO" || fallar "certbot terminó pero no aparece $CERTIFICADO"
ok "certificado emitido. Vence: $(sudo openssl x509 -enddate -noout -in "$CERTIFICADO" | cut -d= -f2)"
if [ ${#EXTRA[@]} -gt 0 ]; then
    aviso "Es un certificado de PRUEBA. Para el real: sudo rm -rf deploy/certbot/conf y volvé a correr este script sin --prueba."
fi
printf '\nSiguiente paso (etapa 8): deploy/demo/deploy.sh --primera-vez\n'
