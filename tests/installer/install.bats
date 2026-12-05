#!/usr/bin/env bats
#
# Tests for the OpenHosting installer. The script is sourced in library mode,
# so nothing in this suite touches the host system.

setup() {
  export OPENHOSTING_LIB_ONLY=1
  # shellcheck source=/dev/null
  source "${BATS_TEST_DIRNAME}/../../install.sh"
  OH_STATE_STAGES="$(mktemp -d)"
}

teardown() {
  rm -rf "$OH_STATE_STAGES"
}

@test "validate_db_engine accepts MariaDB 12.3" {
  run validate_db_engine MARIADB_12.3
  [ "$status" -eq 0 ]
  [ "$output" = "MARIADB_12.3" ]
}

@test "validate_db_engine rejects MySQL with a MariaDB hint" {
  run validate_db_engine MYSQL_8.0
  [ "$status" -ne 0 ]
  [[ "$output" == *"MariaDB 12.x"* ]]
}

@test "validate_db_engine rejects MariaDB 11.x" {
  run validate_db_engine MARIADB_11.4
  [ "$status" -ne 0 ]
}

@test "validate_db_engine rejects unknown engines" {
  run validate_db_engine POSTGRES_16
  [ "$status" -ne 0 ]
}

@test "mariadb_series extracts the version series" {
  run mariadb_series MARIADB_12.3
  [ "$output" = "12.3" ]
}

@test "php_versions exposes 8.2 through 8.6 and nothing older" {
  run php_versions
  [ "$status" -eq 0 ]
  [ "$output" = "8.2
8.3
8.4
8.5
8.6" ]
}

@test "panel PHP must be part of the supported site versions" {
  OH_PHP_CLI=8.5
  run assert_panel_php
  [ "$status" -eq 0 ]

  OH_PHP_CLI=7.4
  run assert_panel_php
  [ "$status" -ne 0 ]
  [[ "$output" == *"not part of OH_PHP_VERSIONS"* ]]
}

@test "resolve_nginx_source keeps a distro nginx that has HTTP/3" {
  nginx_has_http3() { return 0; }
  OH_NGINX_SOURCE=auto
  run resolve_nginx_source
  [ "$output" = "distro" ]
}

@test "resolve_nginx_source falls back to nginx.org without HTTP/3" {
  nginx_has_http3() { return 1; }
  OH_NGINX_SOURCE=auto
  run resolve_nginx_source
  [ "$output" = "nginx.org" ]
}

@test "resolve_nginx_source honours an explicit override" {
  nginx_has_http3() { return 0; }
  OH_NGINX_SOURCE=nginx.org
  run resolve_nginx_source
  [ "$output" = "nginx.org" ]

  OH_NGINX_SOURCE=bogus
  run resolve_nginx_source
  [ "$status" -ne 0 ]
  [[ "$output" == *"Invalid --nginx value"* ]]
}

@test "nginx_has_http3 reads the compiled-in module list" {
  nginx_installed() { return 0; }
  nginx() { printf '%s\n' 'nginx version: nginx/1.29.0' 'configure arguments: --with-http_v2_module --with-http_v3_module'; }
  run nginx_has_http3
  [ "$status" -eq 0 ]

  nginx() { printf '%s\n' 'nginx version: nginx/1.24.0' 'configure arguments: --with-http_v2_module'; }
  run nginx_has_http3
  [ "$status" -ne 0 ]
}

@test "resolve_valkey_source prefers the distro package and falls back to source" {
  valkey_package_available() { return 0; }
  OH_VALKEY_SOURCE=auto
  run resolve_valkey_source
  [ "$output" = "distro" ]

  valkey_package_available() { return 1; }
  run resolve_valkey_source
  [ "$output" = "source" ]

  OH_VALKEY_SOURCE=bogus
  run resolve_valkey_source
  [ "$status" -ne 0 ]
}

@test "mark_done and is_done track install stages" {
  ! is_done php
  mark_done php
  run is_done php
  [ "$status" -eq 0 ]
  run is_done nginx
  [ "$status" -ne 0 ]
}

@test "assert_panel_port rejects privileged and invalid ports" {
  OH_PANEL_PORT=80
  run assert_panel_port
  [ "$status" -ne 0 ]

  OH_PANEL_PORT=abc
  run assert_panel_port
  [ "$status" -ne 0 ]

  OH_PANEL_PORT=8443
  run assert_panel_port
  [ "$status" -eq 0 ]
}

@test "parse_args understands installer flags" {
  OH_PANEL_PORT=8443
  parse_args --update --dry-run --no-swap --panel-port=9443 --nginx=nginx.org --valkey=source
  [ "$OH_UPDATE" = "1" ]
  [ "$OH_DRY_RUN" = "1" ]
  [ "$OH_SWAP" = "0" ]
  [ "$OH_PANEL_PORT" = "9443" ]
  [ "$OH_NGINX_SOURCE" = "nginx.org" ]
  [ "$OH_VALKEY_SOURCE" = "source" ]
}

@test "parse_args rejects unknown flags" {
  run parse_args --wat
  [ "$status" -ne 0 ]
  [[ "$output" == *"Unknown option"* ]]
}

@test "nginx globals declare QUIC reuseport exactly once and enable HTTP/3" {
  write_file() { cat; }
  output="$(write_nginx_globals)"
  [ "$(grep -c '443 quic' <<<"$output")" -eq 2 ]
  [ "$(grep -c 'reuseport;' <<<"$output")" -eq 2 ]
  [ "$(grep -c 'http3 on;' <<<"$output")" -eq 1 ]
  [ "$(grep -c 'http2 on;' <<<"$output")" -eq 1 ]
  [[ "$output" == *"alt-svc"* ]]
  [[ "$output" == *"default_server"* ]]
}

@test "panel vhost never duplicates quic or reuseport" {
  write_file() { cat; }
  output="$(write_panel_vhost)"
  [[ "$output" == *"listen 8443 ssl;"* ]]
  [[ "$output" != *"quic"* ]]
  [[ "$output" != *"reuseport"* ]]
  [[ "$output" == *"http2 on;"* ]]
  [[ "$output" == *"unix:/run/php/openhosting.sock"* ]]
}

@test "panel vhost renders escaped PHP location blocks" {
  write_file() { cat; }
  output="$(write_panel_vhost)"
  [[ "$output" == *'location ~ \.php$ {'* ]]
  [[ "$output" == *'location ~ /\.(?!well-known) {'* ]]
}

@test "dashboard-domain paths match what ohctl panel:domain:set writes" {
  [ "$OH_SSL/sites" = "/etc/openhosting/ssl/sites" ]
  [ "$OH_ACME_WEBROOT" = "/var/lib/openhosting/acme" ]
}

@test "install_base_packages installs certbot for the dashboard certificate" {
  export OH_DRY_RUN=1
  oh_run() { printf '%s\n' "$*"; }
  run install_base_packages
  [ "$status" -eq 0 ]
  [[ "$output" == *"certbot"* ]]
}

@test "panel_db_hosts covers localhost and the TCP loopback the panel dials" {
  OH_DB_HOST=127.0.0.1
  OH_DB_LOOPBACK_HOSTS=(localhost "$OH_DB_HOST")
  run panel_db_hosts
  [ "$status" -eq 0 ]
  [ "$output" = "localhost
127.0.0.1" ]
}

@test "panel_db_host_list renders both loopback hosts on one line" {
  OH_DB_HOST=127.0.0.1
  OH_DB_LOOPBACK_HOSTS=(localhost "$OH_DB_HOST")
  run panel_db_host_list
  [ "$status" -eq 0 ]
  [ "$output" = "localhost,127.0.0.1" ]
}

@test "panel_db_account_sql creates and grants both loopback accounts" {
  OH_DB_HOST=127.0.0.1
  OH_DB_LOOPBACK_HOSTS=(localhost "$OH_DB_HOST")
  run panel_db_account_sql openhosting 'sekret123'
  [ "$status" -eq 0 ]
  [[ "$output" == *"CREATE USER IF NOT EXISTS 'openhosting'@'localhost' IDENTIFIED BY 'sekret123';"* ]]
  [[ "$output" == *"CREATE USER IF NOT EXISTS 'openhosting'@'127.0.0.1' IDENTIFIED BY 'sekret123';"* ]]
  [[ "$output" == *"GRANT ALL PRIVILEGES ON \`openhosting\`.* TO 'openhosting'@'127.0.0.1';"* ]]
  [ "$(grep -c "GRANT ALL PRIVILEGES" <<<"$output")" -eq 2 ]
}

@test "write_panel_config dials a host that is granted" {
  OH_DB_HOST=127.0.0.1
  OH_DB_LOOPBACK_HOSTS=(localhost "$OH_DB_HOST")
  run panel_db_hosts
  [[ "$output" == *"$OH_DB_HOST"* ]]
  grep -q '^DB_HOST=${OH_DB_HOST}$' "${BATS_TEST_DIRNAME}/../../install.sh"
  grep -q 'OH_DB_LOOPBACK_HOSTS=(localhost "${OH_DB_HOST}")' "${BATS_TEST_DIRNAME}/../../install.sh"
}

@test "ensure_panel_db_account refuses passwords that could break the SQL" {
  export OH_SECRETS="${BATS_TEST_TMPDIR}/secrets"
  mkdir -p "$OH_SECRETS"
  printf '[client]\nuser=openhosting\npassword=bad;DROP\n' >"${OH_SECRETS}/db-panel.cnf"
  run ensure_panel_db_account
  [ "$status" -ne 0 ]
  [[ "$output" == *"Refusing to use an unexpected panel database password"* ]]
}

@test "ensure_panel_db_account dies when the panel credentials are missing" {
  export OH_SECRETS="${BATS_TEST_TMPDIR}/empty-secrets"
  mkdir -p "$OH_SECRETS"
  run ensure_panel_db_account
  [ "$status" -ne 0 ]
  [[ "$output" == *"Panel database credentials are missing"* ]]
}

@test "configure_mariadb reconciles the loopback account on every run" {
  grep -q 'ensure_panel_db_account' <<<"$(declare -f configure_mariadb)"
  grep -q 'ensure_panel_db_account' <<<"$(declare -f run_update)"
}

@test "verify_installation probes the panel user over TCP, not only root" {
  grep -q 'assert_panel_db_connectivity' <<<"$(declare -f verify_installation)"
  grep -q 'assert_panel_db_connectivity' <<<"$(declare -f run_migrations)"
}

@test "fail2ban jail pins the journald backend and enables sshd" {
  write_file() { cat; }
  sshd_port() { printf '22\n'; }
  output="$(write_fail2ban_jail)"
  [[ "$output" == *"[DEFAULT]"* ]]
  [[ "$output" == *"backend = systemd"* ]]
  [[ "$output" == *"bantime = 1h"* ]]
  [[ "$output" == *"findtime = 10m"* ]]
  [[ "$output" == *"maxretry = 5"* ]]
  [[ "$output" == *"bantime.increment = true"* ]]
  [[ "$output" == *"ignoreip = 127.0.0.1/8 ::1"* ]]
  [[ "$output" == *"[sshd]"* ]]
  [[ "$output" == *"enabled = true"* ]]
  [[ "$output" == *"port = 22"* ]]
}

@test "fail2ban jail leaves journalmatch alone and interpolates nothing" {
  write_file() { cat; }
  sshd_port() { printf '22\n'; }
  output="$(write_fail2ban_jail)"
  # The filter default is an OR of _SYSTEMD_UNIT=sshd.service and _COMM=sshd;
  # overriding it would break hosts where the unit is ssh.service.
  ! grep -qE '^[[:space:]]*journalmatch[[:space:]]*=' <<<"$output"
  [[ "$output" != *"%("* ]]
}

@test "fail2ban jail follows the configured SSH port" {
  write_file() { cat; }
  sshd_port() { printf '2222\n'; }
  run write_fail2ban_jail
  [ "$status" -eq 0 ]
  [[ "$output" == *"port = 2222"* ]]
}

@test "sshd_port falls back to 22 when sshd -T is unavailable" {
  sshd() { return 1; }
  run sshd_port
  [ "$status" -eq 0 ]
  [ "$output" = "22" ]
}

@test "configure_fail2ban validates the jail, restarts the service and checks it" {
  grep -q 'write_fail2ban_jail' <<<"$(declare -f configure_fail2ban)"
  grep -q 'fail2ban-client -t' <<<"$(declare -f configure_fail2ban)"
  grep -q 'systemctl is-active --quiet fail2ban' <<<"$(declare -f configure_fail2ban)"
  grep -q 'fail2ban-client status sshd' <<<"$(declare -f configure_fail2ban)"
  grep -q 'mark_done fail2ban' <<<"$(declare -f configure_fail2ban)"
}

@test "install and update both configure fail2ban" {
  grep -q 'configure_fail2ban' <<<"$(declare -f run_install)"
  grep -q 'configure_fail2ban' <<<"$(declare -f run_update)"
}

@test "install_base_packages installs python3-systemd for the journald backend" {
  export OH_DRY_RUN=1
  oh_run() { printf '%s\n' "$*"; }
  run install_base_packages
  [ "$status" -eq 0 ]
  [[ "$output" == *"python3-systemd"* ]]
  [[ "$output" == *"systemctl enable --now chrony"* ]]
}

@test "assert_time_sync only warns when chronyc is missing" {
  command() { return 1; }
  warn() { printf 'WARN: %s\n' "$*"; }
  run assert_time_sync
  [ "$status" -eq 0 ]
  [[ "$output" == *"chronyc is missing"* ]]
}

@test "assert_time_sync reports a healthy clock" {
  command() { return 0; }
  chronyc() { printf '%s\n' 'Reference ID    : A9FEA97B (ntp.example.net)' 'Leap status     : Normal'; }
  ok() { printf 'OK: %s\n' "$*"; }
  run assert_time_sync
  [ "$status" -eq 0 ]
  [[ "$output" == *"System clock is synchronised"* ]]
}

@test "assert_time_sync warns instead of failing on an unsynchronised clock" {
  command() { return 0; }
  chronyc() { printf '%s\n' 'Leap status     : Not synchronised'; }
  warn() { printf 'WARN: %s\n' "$*"; }
  run assert_time_sync
  [ "$status" -eq 0 ]
  [[ "$output" == *"Not synchronised"* ]]
}

@test "reload_or_start reloads a unit that is already running" {
  systemctl() {
    [[ "$1" == "is-active" ]] && return 0
    printf '%s\n' "$*" >>"${BATS_TEST_TMPDIR}/calls"
  }
  run reload_or_start nginx
  [ "$status" -eq 0 ]
  [ "$(cat "${BATS_TEST_TMPDIR}/calls")" = "reload nginx" ]
  [[ "$output" != *"starting it"* ]]
}

@test "reload_or_start starts a unit that is down instead of reloading it" {
  systemctl() {
    case "$1" in
      is-active) [[ -f "${BATS_TEST_TMPDIR}/started" ]] ;;
      start) touch "${BATS_TEST_TMPDIR}/started"
        printf '%s\n' "$*" >>"${BATS_TEST_TMPDIR}/calls" ;;
      *) printf '%s\n' "$*" >>"${BATS_TEST_TMPDIR}/calls" ;;
    esac
  }
  info() { printf 'INFO: %s\n' "$*"; }
  run reload_or_start nginx
  [ "$status" -eq 0 ]
  # "nginx.service is not active, cannot reload." must never be the path taken.
  [ "$(cat "${BATS_TEST_TMPDIR}/calls")" = "start nginx" ]
  [[ "$output" == *"not running; starting it"* ]]
}

@test "reload_or_start dies with the unit journal when the start fails" {
  systemctl() {
    case "$1" in
      is-active) return 1 ;;
      start) return 1 ;;
    esac
  }
  journalctl() { printf '%s\n' 'nginx: [emerg] bind() to 0.0.0.0:80 failed (98: Address already in use)'; }
  run reload_or_start nginx
  [ "$status" -ne 0 ]
  [[ "$output" == *"could not be started"* ]]
  [[ "$output" == *"Address already in use"* ]]
}

@test "reload_or_start dies when the unit is still inactive afterwards" {
  # start reports success but the unit never comes up (e.g. it crashes again).
  systemctl() {
    case "$1" in
      is-active) return 1 ;;
      start) return 0 ;;
    esac
  }
  run reload_or_start nginx
  [ "$status" -ne 0 ]
  [[ "$output" == *"not active after the reload/start attempt"* ]]
}

@test "reload_or_start only logs the decision in dry-run mode" {
  export OH_DRY_RUN=1
  systemctl() {
    printf 'UNEXPECTED %s\n' "$*" >>"${BATS_TEST_TMPDIR}/calls"
    return 1
  }
  run reload_or_start nginx
  [ "$status" -eq 0 ]
  [ ! -f "${BATS_TEST_TMPDIR}/calls" ]
  [[ "$output" == *"otherwise start it"* ]]
}

@test "configure_nginx never reloads a stopped nginx" {
  body="$(declare -f configure_nginx)"
  grep -q 'nginx -t' <<<"$body"
  grep -q 'reload_or_start nginx' <<<"$body"
  ! grep -q 'systemctl reload nginx' <<<"$body"
}

@test "install_nginx enables and starts nginx instead of trusting apt" {
  body="$(declare -f install_nginx)"
  grep -q 'systemctl enable nginx' <<<"$body"
  grep -q 'reload_or_start nginx' <<<"$body"
}
