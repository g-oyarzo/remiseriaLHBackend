#!/usr/bin/env bash
# =============================================================================
# Prepara una VM Ubuntu 24.04 recién creada (Oracle Cloud Ampere A1 u otra)
# para correr la demo. Guía: docs/DEPLOY_DEMO_GRATIS.md, etapa 4.
#
#   sudo bash deploy/demo/setup-server.sh
#
# Hace, y se puede repetir sin romper nada:
#   1. Actualiza el sistema e instala git, python3, rclone, fail2ban y
#      utilidades de diagnóstico.
#   2. Instala Docker Engine y el plugin Compose (repositorio oficial).
#   3. Abre 80 y 443 en el firewall interno de la VM (las imágenes de Ubuntu
#      de Oracle rechazan todo lo demás). No abre ningún otro puerto.
#   4. Crea 2 GB de swap, fija la zona horaria y activa los parches de
#      seguridad automáticos.
#   5. SSH: solo con clave (sin contraseña) y sin login de root, si el
#      usuario ya tiene una clave autorizada (para no dejarte afuera).
# =============================================================================
set -Eeuo pipefail

ok()     { printf '  [OK] %s\n' "$*"; }
paso()   { printf '\n==> %s\n' "$*"; }
fallar() { printf '  [ERROR] %s\n' "$*" >&2; exit 1; }
trap 'printf "  [ERROR] falló la línea %s: %s\n" "$LINENO" "$BASH_COMMAND" >&2' ERR

[ "$(id -u)" -eq 0 ] || fallar "ejecutalo con sudo: sudo bash deploy/demo/setup-server.sh"
. /etc/os-release
[ "${ID:-}" = "ubuntu" ] || fallar "este script es para Ubuntu (detectado: ${ID:-desconocido})."
USUARIO="${SUDO_USER:-ubuntu}"
id "$USUARIO" >/dev/null 2>&1 || fallar "no existe el usuario $USUARIO"
export DEBIAN_FRONTEND=noninteractive

paso "1/5 Actualizando el sistema e instalando herramientas"
apt-get update -q
apt-get -y -q upgrade
apt-get install -y -q ca-certificates curl git python3 rclone fail2ban unattended-upgrades \
    iptables-persistent netfilter-persistent dnsutils htop ncdu jq openssl
ok "paquetes instalados"

paso "2/5 Instalando Docker Engine y Docker Compose"
if ! command -v docker >/dev/null 2>&1; then
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${VERSION_CODENAME} stable" \
        > /etc/apt/sources.list.d/docker.list
    apt-get update -q
    apt-get install -y -q docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
systemctl enable --now docker >/dev/null
usermod -aG docker "$USUARIO"
docker compose version >/dev/null || fallar "Docker Compose no quedó instalado"
ok "$(docker --version)"
ok "$(docker compose version)"

paso "3/5 Firewall interno: abrir 80 y 443"
for puerto in 80 443; do
    if iptables -C INPUT -p tcp -m state --state NEW --dport "$puerto" -j ACCEPT 2>/dev/null; then
        ok "puerto $puerto ya estaba abierto"
        continue
    fi
    # Insertar antes de la regla REJECT final (si existe) para que tenga efecto.
    posicion="$(iptables -L INPUT --line-numbers -n | awk '$2 == "REJECT" {print $1; exit}')"
    if [ -n "$posicion" ]; then
        iptables -I INPUT "$posicion" -p tcp -m state --state NEW --dport "$puerto" -j ACCEPT
    else
        iptables -A INPUT -p tcp -m state --state NEW --dport "$puerto" -j ACCEPT
    fi
    ok "puerto $puerto abierto"
done
netfilter-persistent save >/dev/null
ok "reglas guardadas (sobreviven a reinicios)"

paso "4/5 Swap, zona horaria y parches automáticos"
if [ -z "$(swapon --show --noheadings)" ]; then
    fallocate -l 2G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile >/dev/null
    swapon /swapfile
    grep -q '^/swapfile ' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
    ok "swap de 2 GB creada"
else
    ok "ya hay swap: $(swapon --show --noheadings | awk '{print $1, $3}' | head -1)"
fi
timedatectl set-timezone America/Argentina/Buenos_Aires
ok "zona horaria: $(timedatectl show -p Timezone --value)"
cat > /etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF
ok "parches de seguridad automáticos activados"
systemctl enable --now fail2ban >/dev/null
ok "fail2ban activo (bloquea IP con muchos intentos fallidos de SSH)"

paso "5/5 SSH solo con clave"
CLAVES="$(getent passwd "$USUARIO" | cut -d: -f6)/.ssh/authorized_keys"
if [ -s "$CLAVES" ]; then
    cat > /etc/ssh/sshd_config.d/60-remiseria-demo.conf <<'EOF'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
EOF
    sshd -t || fallar "la configuración de SSH no es válida; no se aplicó"
    systemctl reload ssh 2>/dev/null || systemctl reload sshd
    ok "SSH: sin contraseña y sin root"
else
    printf '  [AVISO] %s no tiene claves autorizadas: no se tocó SSH para no dejarte afuera.\n' "$USUARIO"
fi

printf '\nListo. Cerrá la sesión SSH y volvé a entrar para usar docker sin sudo.\n'
printf 'Siguiente paso (etapa 5 de la guía): descargar el proyecto.\n'
