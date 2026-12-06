#{{header}}
#
# Rendered by OpenHosting from resources/vhosts/static/generic.tpl
# A static site has no application server: nginx serves the files directly.
server {
    listen 80;
    listen [::]:80;

    listen 443 ssl;
    listen [::]:443 ssl;

    listen 443 quic;
    listen [::]:443 quic;

    http2 on;
    http3 {{http3}};

    server_name {{server_name}};

    root {{root}};
    index index.html index.htm;

    access_log {{nginx_access_log}};
    error_log {{nginx_error_log}} warn;

    {{alt_svc_header}}

    add_header X-Frame-Options SAMEORIGIN always;
    add_header X-Content-Type-Options nosniff always;
    add_header Referrer-Policy strict-origin-when-cross-origin always;

    ssl_certificate /etc/openhosting/ssl/sites/{{server_name}}.crt;
    ssl_certificate_key /etc/openhosting/ssl/sites/{{server_name}}.key;

    location ^~ /.well-known/acme-challenge/ {
        root {{acme_webroot}};
        default_type text/plain;
        try_files $uri =404;
    }

    location / {
        try_files $uri $uri/ =404;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }

    location = /favicon.ico {
        log_not_found off;
        access_log off;
    }
}
