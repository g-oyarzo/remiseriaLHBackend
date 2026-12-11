#!/usr/bin/env bash
# =============================================================================
# Verifica que la demo esté sana. Guía: docs/DEPLOY_DEMO_GRATIS.md, etapas 10 y 13.
#
#   deploy/demo/health-check.sh
#
# Solo lee: no cambia nada. Termina con código 0 si todo está bien, o con la
# cantidad de problemas encontrados.
# =============================================================================
source "$(dirname "${BASH_SOURCE[0]}")/_comun.sh"
trap - ERR
set +e

PROBLEMAS=0
mal() { error "$*"; PROBLEMAS=$((PROBLEMAS + 1)); }

requerir_env_demo
DOMINIO="$(leer_env SERVER_NAME)"
URL="https://$DOMINIO"
CLAVE_REVERB="$(leer_env REVERB_APP_KEY)"

paso "Contenedores"
for servicio in nginx app queue scheduler reverb mysql redis certbot; do
    estado="$(dc ps --format '{{.State}} {{.Health}}' "$servicio" 2>/dev/null | head -1)"
    case "$estado" in
        "running healthy"|"running ") ok "$servicio: $estado" ;;
        "running starting") aviso "$servicio: todavía arrancando" ;;
        *) mal "$servicio: ${estado:-no está corriendo} (ver: docker compose -f compose.prod.yaml --env-file $ENV_DEMO logs --tail 50 $servicio)" ;;
    esac
done

paso "HTTPS y API"
codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "$URL/up")"
[ "$codigo" = "200" ] && ok "$URL/up responde 200" || mal "$URL/up responde '$codigo' (esperado 200)"
codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 "http://$DOMINIO/up")"
[ "$codigo" = "301" ] && ok "HTTP redirige a HTTPS" || mal "http://$DOMINIO/up responde '$codigo' (esperado 301)"
codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 -H 'Accept: application/json' "$URL/api/v1/tarifas/vigente")"
[ "$codigo" = "401" ] && ok "la API exige autenticación (401 sin token)" || mal "GET /api/v1/tarifas/vigente sin token responde '$codigo' (esperado 401)"
vence="$(echo | openssl s_client -connect "$DOMINIO:443" -servername "$DOMINIO" 2>/dev/null | openssl x509 -noout -enddate 2>/dev/null | cut -d= -f2)"
if [ -n "$vence" ]; then
    dias=$(( ( $(date -d "$vence" +%s) - $(date +%s) ) / 86400 ))
    [ "$dias" -ge 10 ] && ok "certificado válido, vence en $dias días" || mal "el certificado vence en $dias días: revisar el servicio certbot"
else
    mal "no se pudo leer el certificado de $DOMINIO:443"
fi

paso "WebSockets (Reverb a través de NGINX)"
handshake() { # handshake <origin> -> código HTTP del upgrade
    curl -s -o /dev/null -w '%{http_code}' --http1.1 --max-time 5 \
        -H 'Connection: Upgrade' -H 'Upgrade: websocket' -H 'Sec-WebSocket-Version: 13' \
        -H "Sec-WebSocket-Key: $(openssl rand -base64 16)" -H "Origin: $1" \
        "$URL/app/$CLAVE_REVERB?protocol=7&client=js&version=8.4.0"
}
codigo="$(handshake "https://$DOMINIO")"
[ "$codigo" = "101" ] && ok "wss://$DOMINIO/app/<clave> acepta la conexión (101)" || mal "el WebSocket responde '$codigo' (esperado 101)"
codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$URL/apps/$(leer_env REVERB_APP_ID)/events")"
[ "$codigo" = "404" ] && ok "la API interna de Reverb (/apps/) no es pública" || mal "/apps/ responde '$codigo' (esperado 404)"

paso "Archivos que no deben ser públicos"
for ruta in /.env /.env.demo /storage/app/private/comprobantes/ /comprobantes/ /index.php.bak /composer.json /api/documentation; do
    codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$URL$ruta")"
    case "$codigo" in
        404|403) ok "$ruta -> $codigo" ;;
        *) mal "$ruta responde '$codigo' (esperado 404)" ;;
    esac
done

paso "Puertos expuestos en el servidor"
expuestos="$(ss -ltnH 2>/dev/null | awk '{print $4}' | grep -E ':(3306|6379|8080|9000)$')"
[ -z "$expuestos" ] && ok "MySQL, Redis, Reverb y PHP-FPM no escuchan fuera de Docker" || mal "puertos internos expuestos: $expuestos"
publicados="$(docker ps --format '{{.Names}} {{.Ports}}' | grep -- '->' | grep -v nginx)"
[ -z "$publicados" ] && ok "solo NGINX publica puertos" || mal "otros contenedores publican puertos: $publicados"

paso "Colas, scheduler y base de datos"
pendientes="$(dc exec -T redis redis-cli LLEN queues:default 2>/dev/null | tr -d '\r')"
[ -n "$pendientes" ] && [ "$pendientes" -lt 50 ] && ok "cola default: $pendientes trabajos pendientes" || mal "cola default: '${pendientes:-sin respuesta}' trabajos pendientes"
fallidos="$(dc exec -T mysql sh -c 'mysql -N -u root -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE" -e "SELECT COUNT(*) FROM failed_jobs"' 2>/dev/null | tr -d '\r')"
[ "$fallidos" = "0" ] && ok "sin trabajos fallidos" || aviso "trabajos fallidos: ${fallidos:-?} (ver: ... exec app php artisan queue:failed)"
inicio_scheduler="$(docker inspect -f '{{.State.StartedAt}}' "$(dc ps -q scheduler 2>/dev/null)" 2>/dev/null)"
segundos_scheduler=$(( $(date +%s) - $(date -d "${inicio_scheduler:-now}" +%s 2>/dev/null || date +%s) ))
if grep -qE 'Running|DONE' <<< "$(dc logs --since 3m scheduler 2>/dev/null)"; then
    ok "el scheduler ejecutó tareas en los últimos 3 minutos"
elif [ "$segundos_scheduler" -lt 120 ]; then
    # Las tareas corren al cambiar el minuto: recién arrancado puede no haber ninguna.
    aviso "el scheduler arrancó hace ${segundos_scheduler} s; volvé a correr este script en 2 minutos"
else
    mal "el scheduler no registró tareas en los últimos 3 minutos (ver logs del servicio scheduler)"
fi
migraciones="$(dc exec -T app php artisan migrate:status --pending 2>/dev/null | grep -c Pending)"
[ "$migraciones" = "0" ] && ok "sin migraciones pendientes" || mal "hay $migraciones migraciones pendientes"

paso "Configuración de la demo"
[ "$(leer_env APP_DEBUG)" = "false" ] && ok "APP_DEBUG=false" || mal "APP_DEBUG no es false"
token="$(leer_env MERCADOPAGO_ACCESS_TOKEN)"
if [ -z "$token" ]; then
    ok "Mercado Pago apagado (cobros digitales deshabilitados)"
elif [ "$(leer_env MERCADOPAGO_SANDBOX)" = "true" ]; then
    aviso "Mercado Pago configurado en modo prueba: confirmá que el token sea de una cuenta de PRUEBA"
else
    mal "Mercado Pago con MERCADOPAGO_SANDBOX distinto de true: la demo podría cobrar de verdad"
fi
[ "$(leer_env MAIL_MAILER)" = "log" ] && aviso "correo en modo log: la recuperación de contraseña no envía mails"
[ "$(leer_env MAPAS_DRIVER)" = "ninguno" ] && aviso "sin proveedor de mapas: las cotizaciones usan las zonas de contingencia"

paso "Recursos del servidor"
df -h / | awk 'NR==2 {printf "  disco: %s usados de %s (%s)\n", $3, $2, $5}'
free -m | awk '/Mem:/ {printf "  memoria: %d MB usados de %d MB\n", $3, $2}'
uso_disco="$(df --output=pcent / | tail -1 | tr -dc 0-9)"
[ "${uso_disco:-0}" -lt 85 ] || mal "el disco está al ${uso_disco}%: liberar espacio (docker image prune)"

echo
if [ "$PROBLEMAS" -eq 0 ]; then
    printf '%sTodo en orden.%s API: %s/api/v1\n' "$VERDE" "$NORMAL" "$URL"
else
    printf '%s%d problema(s) encontrado(s).%s Ver la sección "Diagnosticar errores" de la guía.\n' "$ROJO" "$PROBLEMAS" "$NORMAL"
fi
exit "$PROBLEMAS"
