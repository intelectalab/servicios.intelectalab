#!/usr/bin/env bash
# Publica en nginx, con su certificado de Let's Encrypt, el subdominio de cada empresa
# ({nombre-corto}.intelectaerp.com) y retira los que ya no se usan. El sistema empieza a llevar a la
# gente a un subdominio solo cuando ya abre con su certificado.
#
# Corre como root cada minuto (/etc/cron.d/erp-subdominios):
#   PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin   (sin esto cron no encuentra nginx)
#   * * * * * root bash /var/www/intelectaerp.com/infrastructure/deploy/subdominios.sh >> /var/log/erp-subdominios.log 2>&1
# Antes, una sola vez:
#   - DNS: registro A «*» del dominio hacia este servidor.
#   - TENANT_URL=https://intelectaerp.com en apps/api/.env y en apps/web (y compilar la web).
#   - echo 'include /etc/nginx/erp-subdominios/*.conf;' > /etc/nginx/sites-enabled/zz-erp-subdominios
#     (con «zz-» se lee después del sitio general, que así sigue atendiendo lo que no es de nadie).
# Solo escribe en /etc/nginx/erp-subdominios: los demás sitios no se tocan.
# Let's Encrypt da hasta 50 certificados nuevos por semana y dominio: el resto espera su turno y
# mientras tanto entra por la dirección general.
set -euo pipefail

APP_DIR="${APP_DIR:-$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)}"
DIR="${DIR:-/etc/nginx/erp-subdominios}"
WEBROOT="${WEBROOT:-/var/www/certbot-erp}"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.4}"
FPM_SOCK="${FPM_SOCK:-/var/run/php/php8.4-fpm.sock}"
WEB_PORT="${WEB_PORT:-3100}"
LIVE="${LIVE:-/etc/letsencrypt/live}"

# Una vuelta a la vez: sacar varios certificados puede tardar más de un minuto.
exec 9> "${LOCK:-/run/lock/erp-subdominios.lock}"
flock -n 9 || exit 0

log() { echo "$(date -Is) $*"; }
artisan() { (cd "$APP_DIR/apps/api" && sudo -u www-data "$PHP_BIN" artisan "$@"); }
reload_nginx() { nginx -t -q && systemctl reload nginx; }

LISTED="$(artisan tenants:subdominios)"
PENDING="$(artisan tenants:subdominios --pendientes)"
# Sin ninguno (función apagada o un error de lectura) no se publica ni se retira nada.
[ -n "$LISTED" ] || exit 0

# Si nginx ya viene mal por otra causa, no se toca nada.
nginx -t -q || { log "nginx ya tiene un error de configuración: no se hace nada"; exit 1; }
IP="$(curl -fsS -4 --max-time 10 https://api.ipify.org || hostname -I | awk '{print $1}')"
mkdir -p "$DIR" "$WEBROOT"

challenge() { echo "    location ^~ /.well-known/acme-challenge/ { root $WEBROOT; }"; }

# Solo el puerto 80, para que Let's Encrypt compruebe el subdominio antes de tener certificado.
write_http() {
  cat > "$DIR/$1.conf" <<CONF
server {
    listen 80;
    server_name $1;
$(challenge)
    location / { return 404; }
}
CONF
}

# El sitio completo: igual que el general, con el certificado del subdominio.
write_site() {
  cat > "$DIR/$1.conf" <<CONF
server {
    listen 80;
    server_name $1;
$(challenge)
    location / { return 301 https://\$host\$request_uri; }
}
server {
    listen 443 ssl;
    server_name $1;
    client_max_body_size 50M;
    ssl_certificate $LIVE/$1/fullchain.pem;
    ssl_certificate_key $LIVE/$1/privkey.pem;
    include /etc/letsencrypt/options-ssl-nginx.conf;
    ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;

    location ^~ /api {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $APP_DIR/apps/api/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_param REQUEST_URI \$request_uri;
        fastcgi_pass unix:$FPM_SOCK;
    }
    location / {
        proxy_pass http://127.0.0.1:$WEB_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
    }
}
CONF
}

# Deja fuera un subdominio que no se pudo publicar y espera una hora para volver a intentarlo.
give_up() {
  touch "$DIR/$1.fallo"
  rm -f "$DIR/$1.conf"
  reload_nginx || true
  log "$1: $2; se reintenta en una hora"
}

for h in $LISTED; do
  [[ "$h" =~ ^[a-z0-9-]+(\.[a-z0-9-]+)+$ ]] || continue
  grep -qs "listen 443" "$DIR/$h.conf" && continue
  [ -n "$(find "$DIR/$h.fallo" -mmin -60 2>/dev/null)" ] && continue
  if ! getent ahostsv4 "$h" | awk '{print $1}' | grep -qx "$IP"; then
    # Falta el registro DNS: se avisa una vez por hora, no cada minuto.
    [ -n "$(find "$DIR/.sin-dns" -mmin -60 2>/dev/null)" ] || { touch "$DIR/.sin-dns"; log "$h todavía no apunta a $IP (revisa el registro «*» del dominio)"; }
    continue
  fi
  write_http "$h"
  reload_nginx || { give_up "$h" "nginx rechazó la configuración"; continue; }
  if certbot certonly --webroot -w "$WEBROOT" -d "$h" --non-interactive --agree-tos --keep-until-expiring -q; then
    write_site "$h"
    if reload_nginx; then rm -f "$DIR/$h.fallo"; log "$h publicado"; else give_up "$h" "nginx rechazó la configuración"; fi
  else
    give_up "$h" "no se pudo sacar el certificado"
  fi
done

# Se activa en el sistema solo si ya abre de verdad.
for h in $PENDING; do
  grep -qs "listen 443" "$DIR/$h.conf" || continue
  if curl -fsS -o /dev/null --max-time 20 "https://$h/ingresar"; then log "$(artisan tenants:subdominios --listo="$h")"; else log "$h todavía no abre"; fi
done

# Un certificado renovado no se usa hasta recargar nginx.
if [ ! -f "$DIR/.recargado" ]; then
  touch "$DIR/.recargado"
elif [ -n "$(find -L "$LIVE" -name fullchain.pem -newer "$DIR/.recargado" 2>/dev/null)" ]; then
  reload_nginx && touch "$DIR/.recargado"
fi

# Los que ya no se usan. Se vuelve a leer: al activarse un nombre nuevo, el anterior deja de listarse.
LISTED="$(artisan tenants:subdominios)"
[ -n "$LISTED" ] || exit 0
for f in "$DIR"/*.conf; do
  [ -e "$f" ] || continue
  h="$(basename "$f" .conf)"
  if ! grep -qxF "$h" <<<"$LISTED"; then
    rm -f "$f"
    # Sin el sitio, su certificado ya no se podría renovar: se quita también.
    reload_nginx && certbot delete --cert-name "$h" --non-interactive -q || true
    log "$h retirado"
  fi
done
