-- Per-site PHP-FPM ports (SQLite variant).

ALTER TABLE sites ADD COLUMN php_fpm_port INTEGER NULL;
CREATE UNIQUE INDEX IF NOT EXISTS sites_php_fpm_port_unique ON sites (php_fpm_port);
