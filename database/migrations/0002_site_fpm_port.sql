-- Per-site PHP-FPM ports.
--
-- Every site gets its own pool listening on 127.0.0.1:<php_fpm_port>; nginx
-- proxies to that port. NULL means "not managed by ohctl" - a pool that was
-- created by hand before this migration - so the unique index allows any number
-- of unmanaged rows but never two sites on one port.

ALTER TABLE sites
    ADD COLUMN IF NOT EXISTS php_fpm_port SMALLINT UNSIGNED NULL AFTER root_directory;

ALTER TABLE sites
    ADD UNIQUE KEY IF NOT EXISTS sites_php_fpm_port_unique (php_fpm_port);
