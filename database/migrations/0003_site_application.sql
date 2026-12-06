-- Application process settings for Node.js and Python sites.
--
-- `app_port` and `reverse_proxy_url` already exist from the initial schema. A
-- Node.js/Python site needs the command systemd should run, and that command is
-- site data (not code), so it belongs next to the site row.

ALTER TABLE sites
    ADD COLUMN IF NOT EXISTS app_command VARCHAR(500) NULL AFTER reverse_proxy_url;

-- One application process per loopback port, exactly like php_fpm_port.
ALTER TABLE sites
    ADD UNIQUE KEY IF NOT EXISTS sites_app_port_unique (app_port);

-- The panel lists the most recent events and the backup worker polls running
-- rows; both lookups are cheap only with these indexes.
ALTER TABLE events
    ADD KEY IF NOT EXISTS events_type_created_index (type, created_at);

ALTER TABLE backup_runs
    ADD KEY IF NOT EXISTS backup_runs_site_status_index (site_id, status);
