-- Application process settings for Node.js and Python sites (SQLite variant).

ALTER TABLE sites ADD COLUMN app_command TEXT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS sites_app_port_unique ON sites (app_port);
CREATE INDEX IF NOT EXISTS events_type_created_index ON events (type, created_at);
CREATE INDEX IF NOT EXISTS backup_runs_site_status_index ON backup_runs (site_id, status);
