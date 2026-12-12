#!/bin/sh

# Create the certificate that the web server needs to start. Runs in a container, see bin/configure

LIVE="/etc/letsencrypt/live/${WEB_DOMAIN}"

if [ -e "${LIVE}/fullchain.pem" ]; then
    echo "There's already a certificate for ${WEB_DOMAIN}"
    exit 0
fi

if [ "${SIGNED}" -eq 0 ]; then
    echo "Creating a self signed certificate for ${WEB_DOMAIN}"
    mkdir -p "${LIVE}"
    exec openssl req -x509 -nodes -newkey "rsa:${RSA_KEY_SIZE}" -days "${SELF_SIGNED_CERTIFICATE_TTL}" \
         -keyout "${LIVE}/privkey.pem" -out "${LIVE}/fullchain.pem" \
         -subj "/CN=${WEB_DOMAIN}" -addext "subjectAltName=DNS:${WEB_DOMAIN}"
fi

echo "Requesting a certificate for ${WEB_DOMAIN} to Let's Encrypt"
mkdir -p /var/www/certbot
# In the same folder that the web server will use, so that it can be renewed
httpd -p 80 -h /var/www/certbot || exit 1
exec certbot certonly --webroot -w /var/www/certbot --non-interactive --agree-tos \
     --email "${EMAIL}" --rsa-key-size "${RSA_KEY_SIZE}" --key-type rsa -d "${WEB_DOMAIN}"
