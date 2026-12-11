#!/usr/bin/env bash
# Funciones compartidas por los scripts de deploy/demo/. No se ejecuta solo:
# lo cargan los demás con "source".

set -Eeuo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_DEMO="${RLH_ENV_FILE:-.env.demo}"

if [ -t 1 ]; then
    VERDE=$'\033[32m'; ROJO=$'\033[31m'; AMARILLO=$'\033[33m'; NEGRITA=$'\033[1m'; NORMAL=$'\033[0m'
else
    VERDE=''; ROJO=''; AMARILLO=''; NEGRITA=''; NORMAL=''
fi

paso()   { printf '\n%s==> %s%s\n' "$NEGRITA" "$*" "$NORMAL"; }
ok()     { printf '  %s[OK]%s %s\n' "$VERDE" "$NORMAL" "$*"; }
aviso()  { printf '  %s[AVISO]%s %s\n' "$AMARILLO" "$NORMAL" "$*"; }
error()  { printf '  %s[ERROR]%s %s\n' "$ROJO" "$NORMAL" "$*" >&2; }
fallar() { error "$*"; exit 1; }

trap 'error "falló el comando de la línea $LINENO: $BASH_COMMAND"' ERR

# Valor de una variable del .env de la demo (sin comillas).
leer_env() {
    sed -n "s/^$1=//p" "$RAIZ/$ENV_DEMO" | tail -1 | tr -d '"'
}

requerir_comando() {
    command -v "$1" >/dev/null 2>&1 || fallar "falta '$1'. $2"
}

# Verifica que exista el .env de la demo y que esté completo.
requerir_env_demo() {
    [ -f "$RAIZ/$ENV_DEMO" ] || fallar "no existe $ENV_DEMO. Crealo con: deploy/demo/preparar-entorno.sh <subdominio>.duckdns.org"
    if grep -qE '^[A-Z_]+=.*(__GENERAR__|__DOMINIO__)' "$RAIZ/$ENV_DEMO"; then
        fallar "$ENV_DEMO todavía tiene valores sin completar (__GENERAR__ o __DOMINIO__)."
    fi
    if [ "$(uname -s)" = "Linux" ] && [ -n "$(find "$RAIZ/$ENV_DEMO" -perm /077 2>/dev/null)" ]; then
        fallar "$ENV_DEMO tiene permisos demasiado abiertos. Ejecutá: chmod 600 $ENV_DEMO"
    fi
}

# docker compose con el archivo y el .env de la demo.
dc() {
    (cd "$RAIZ" && docker compose -f compose.prod.yaml --env-file "$ENV_DEMO" "$@")
}

cd "$RAIZ"
