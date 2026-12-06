#{{header}}
#
# Rendered by OpenHosting from resources/vhosts/php/generic.tpl
# HTTP/3 is enabled by default. "reuseport" belongs exclusively to the panel
# default server in /etc/nginx/conf.d/00-openhosting-globals.conf.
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
    index index.php index.html index.htm;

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
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param HTTPS on;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass 127.0.0.1:{{php_fpm_port}};
        fastcgi_read_timeout 300;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }

    location = /favicon.ico {
        log_not_found off;
        access_log off;
    }
}
