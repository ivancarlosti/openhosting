#{{header}}
#
# Rendered by OpenHosting from resources/vhosts/wordpress/generic.tpl
# WordPress is a PHP site with its own database; the vhost is the PHP template,
# kept separate so a future WordPress-specific rule (for example a deny on
# wp-config.php or a cache rule) has a home that cannot affect plain PHP sites.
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

    # WordPress keeps configuration and upload metadata under dotfiles and the
    # uploads directory; only the well-known ACME path is public.
    location ~* /(?:wp-config\.php|readme\.html|license\.txt)$ {
        deny all;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }

    location = /favicon.ico {
        log_not_found off;
        access_log off;
    }
}
