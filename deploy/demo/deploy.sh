#!/usr/bin/env bash
# =============================================================================
# Construye y levanta la demo con compose.prod.yaml. Guía:
# docs/DEPLOY_DEMO_GRATIS.md, etapas 8, 9 y 13.
#
#   deploy/demo/deploy.sh --primera-vez   primer arranque: migraciones,
#                                         administrador y datos de demo
#   deploy/demo/deploy.sh                 actualización: backup, migraciones
#                                         y reinicio de los servicios
#
# Nunca borra datos: no usa migrate:fresh ni db:wipe, y los volúmenes
# (mysql, redis, comprobantes) se conservan entre despliegues.
# =============================================================================
source "$(dirname "${BASH_SOURCE[0]}")/_comun.sh"

PRIMERA_VEZ=false
case "${1:-}" in
    --primera-vez) PRIMERA_VEZ=true ;;
    "") ;;
    *) fallar "uso: deploy/demo/deploy.sh [--primera-vez]" ;;
esac

paso "Comprobaciones previas"
requerir_comando docker "Ejecutá antes: sudo bash deploy/demo/setup-server.sh"
docker info >/dev/null 2>&1 || fallar "no se puede usar docker. ¿Cerraste la sesión SSH después de setup-server.sh?"
requerir_env_demo
DOMINIO="$(leer_env SERVER_NAME)"
sudo test -f "deploy/certbot/conf/live/$DOMINIO/fullchain.pem" \
    || fallar "falta el certificado de $DOMINIO. Ejecutá antes: deploy/demo/obtener-certificado.sh"
[ "$(leer_env APP_DEBUG)" = "false" ] || fallar "APP_DEBUG debe ser false en un servidor público."
ok "entorno $ENV_DEMO completo, certificado presente"
if [ -n "$(git status --porcelain --untracked-files=no 2>/dev/null)" ]; then
    aviso "hay archivos del repo modificados en el servidor; se despliegan tal cual están."
fi
ok "versión: $(git log -1 --format='%h %s' 2>/dev/null || echo 'desconocida')"

paso "Construyendo las imágenes (la primera vez tarda varios minutos)"
dc build app nginx
ok "imágenes construidas"

paso "Levantando MySQL y Redis"
dc up -d --wait mysql redis
ok "MySQL y Redis listos"

if [ "$PRIMERA_VEZ" = false ]; then
    paso "Backup antes de migrar"
    if [ -s /etc/remiseria/backup.key ]; then
        RLH_ENV_FILE="$ENV_DEMO" BACKUP_CLAVE_ARCHIVO=/etc/remiseria/backup.key deploy/backup/backup.sh
    else
        aviso "no existe /etc/remiseria/backup.key: se migra SIN backup previo."
    fi
fi

paso "Migraciones"
dc run --rm app php artisan migrate --force
ok "base de datos al día"

if [ "$PRIMERA_VEZ" = true ]; then
    paso "Administrador inicial y datos de demostración"
    aviso "Copiá ahora las contraseñas que aparecen abajo: no se vuelven a mostrar."
    dc run --rm app php artisan db:seed --class=AdminSeeder --force
    dc run --rm app php artisan db:seed --class=DemoSeguroSeeder --force
fi

paso "Levantando todos los servicios"
dc --profile tls up -d --remove-orphans
# --wait solo sobre nginx (y lo que necesita: app, reverb, mysql, redis):
# queue y scheduler no tienen healthcheck y "--wait" general falla con ellos.
dc --profile tls up -d --wait nginx
# NGINX vuelve a resolver app y reverb solo (cada ~10 s); el reload lo hace
# al instante para no dar 502 justo después de recrearlos.
dc exec -T nginx nginx -s reload
dc exec -T queue php artisan queue:restart >/dev/null
ok "servicios levantados"

paso "Verificación"
exec "$RAIZ/deploy/demo/health-check.sh"
