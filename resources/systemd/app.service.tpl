; Rendered by OpenHosting from resources/systemd/app.service.tpl
;
; One unit per Node.js/Python site. The process runs as the site account, from
; the site document root, so it sees the same files as the PHP pool of a PHP
; site and nothing else.
[Unit]
Description=OpenHosting {{site_type}} application for {{domain}}
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User={{site_user}}
Group={{site_user}}
WorkingDirectory={{document_root}}
Environment=HOME={{home}}
Environment=NODE_ENV=production
Environment=PYTHONUNBUFFERED=1
ExecStart={{app_command}}
Restart=always
RestartSec=3
NoNewPrivileges=true
PrivateTmp=true
# /home stays writable: a Node.js/Python application owns its uploads, cache
# and logs under the site home. /usr and /etc stay read-only.
ProtectSystem=full

[Install]
WantedBy=multi-user.target
