; Rendered by OpenHosting from resources/fpm/pool.tpl
;
; One pool per site. The workers run as the site user, and open_basedir is
; bounded to that user's home, so a PHP process can only read the files its own
; account may read. nginx reaches the pool over loopback, which keeps every
; site on its own FPM master instead of sharing one.
[{{pool_name}}]
user = {{site_user}}
group = {{site_user}}

listen = 127.0.0.1:{{php_fpm_port}}
listen.allowed_clients = 127.0.0.1

pm = dynamic
pm.max_children = 10
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 3
pm.max_requests = 500

chdir = {{document_root}}
catch_workers_output = yes
decorate_workers_output = no
security.limit_extensions = .php

php_admin_value[error_log] = {{log_directory}}/php-error.log
php_admin_flag[log_errors] = on
php_admin_value[session.save_path] = {{tmp_directory}}
php_admin_value[sys_temp_dir] = {{tmp_directory}}
php_admin_value[upload_tmp_dir] = {{tmp_directory}}
php_admin_value[open_basedir] = {{open_basedir}}
php_admin_value[upload_max_filesize] = 128M
php_admin_value[post_max_size] = 128M
php_admin_value[max_execution_time] = 300
php_admin_value[memory_limit] = 256M
php_admin_value[expose_php] = Off
php_admin_value[date.timezone] = UTC
