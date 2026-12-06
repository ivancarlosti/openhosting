#{{header}}
#
# Rendered by OpenHosting from resources/vhosts/proxy/generic.tpl
# One vhost for reverse-proxy, Node.js and Python sites: the difference is only
# the upstream (a fixed URL or 127.0.0.1:<app_port>).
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
        proxy_pass {{proxy_target}};
        proxy_http_version 1.1;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection $connection_upgrade;
        proxy_read_timeout 300;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }

    location = /favicon.ico {
        log_not_found off;
        access_log off;
    }
}
