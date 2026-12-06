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

@test "configure_fail2ban validates the config and proves both jails are live" {
  body="$(declare -f configure_fail2ban)"
  grep -q 'ensure_panel_access_log' <<<"$body"
  grep -q 'write_fail2ban_local' <<<"$body"
  grep -q 'write_fail2ban_panel_filter' <<<"$body"
  grep -q 'write_fail2ban_jail' <<<"$body"
  grep -q 'fail2ban-client -t' <<<"$body"
  grep -q 'assert_fail2ban_banaction' <<<"$body"
  grep -q 'wait_for_fail2ban' <<<"$body"
  grep -q 'for jail in sshd openhosting-panel' <<<"$body"
  grep -q 'mark_done fail2ban' <<<"$body"
  # On Ubuntu fail2ban ships only a SysV script, so "systemctl is-active"
  # reports "active" even after the daemon shut itself down.
  ! grep -q 'systemctl is-active' <<<"$body"
}

@test "configure_fail2ban fails when a jail is not active" {
  ensure_panel_access_log() { :; }
  write_fail2ban_local() { :; }
  write_fail2ban_panel_filter() { :; }
  write_fail2ban_jail() { :; }
  assert_fail2ban_banaction() { :; }
  wait_for_fail2ban() { return 0; }
  oh_run() { :; }
  log_fail2ban_failure() { printf 'DIAGNOSTICS\n'; }
  fail2ban-client() {
    case "$1" in
      -t) return 0 ;;
      status) [[ "$2" == "sshd" ]] && return 1; return 0 ;;
    esac
  }
  run configure_fail2ban
  [ "$status" -ne 0 ]
  [[ "$output" == *"'sshd' jail is not active"* ]]
  [[ "$output" == *"DIAGNOSTICS"* ]]
}

@test "configure_fail2ban reports both jails on the happy path" {
  ensure_panel_access_log() { :; }
  write_fail2ban_local() { :; }
  write_fail2ban_panel_filter() { :; }
  write_fail2ban_jail() { :; }
  assert_fail2ban_banaction() { :; }
  wait_for_fail2ban() { return 0; }
  oh_run() { :; }
  fail2ban-client() { return 0; }
  run configure_fail2ban
  [ "$status" -eq 0 ]
  [[ "$output" == *"fail2ban protects sshd"* ]]
  # The summary names the ports the dashboard jail covers.
  [[ "$output" == *"80,443,8443"* ]]
}

@test "configure_fail2ban gives up when the daemon never answers ping" {
  ensure_panel_access_log() { :; }
  write_fail2ban_local() { :; }
  write_fail2ban_panel_filter() { :; }
  write_fail2ban_jail() { :; }
  assert_fail2ban_banaction() { :; }
  wait_for_fail2ban() { return 1; }
  oh_run() { :; }
  log_fail2ban_failure() { printf 'DIAGNOSTICS\n'; }
  fail2ban-client() { return 0; }
  run configure_fail2ban
  [ "$status" -ne 0 ]
  [[ "$output" == *"does not answer 'fail2ban-client ping'"* ]]
}

@test "wait_for_fail2ban polls the daemon instead of trusting the init script" {
  fail2ban-client() { [[ "$1" == "ping" ]]; }
  run wait_for_fail2ban
  [ "$status" -eq 0 ]

  fail2ban-client() { return 1; }
  sleep() { :; }
  run wait_for_fail2ban
  [ "$status" -ne 0 ]
}

@test "fail2ban_banaction reads the default action from jail.conf" {
  conf="${BATS_TEST_TMPDIR}/jail.conf"
  printf '%s\n' '[DEFAULT]' '#banaction = iptables-multiport' 'banaction = nftables-multiport' >"$conf"
  run fail2ban_banaction "$conf"
  [ "$output" = "nftables-multiport" ]

  printf '%s\n' '[DEFAULT]' 'banaction = iptables-multiport' >"$conf"
  run fail2ban_banaction "$conf"
  [ "$output" = "iptables-multiport" ]
}

@test "fail2ban_ban_tool maps the ban action to the binary it needs" {
  conf="${BATS_TEST_TMPDIR}/nft.conf"
  printf '%s\n' 'banaction = nftables-multiport' >"$conf"
  run fail2ban_ban_tool "$conf"
  [ "$output" = "nft" ]

  printf '%s\n' 'banaction = iptables-multiport' >"$conf"
  run fail2ban_ban_tool "$conf"
  [ "$output" = "iptables" ]

  : >"$conf"
  run fail2ban_ban_tool "$conf"
  [ "$status" -eq 0 ]
  [ -z "$output" ]
}

@test "assert_fail2ban_banaction dies with the apt command when nft is missing" {
  export OH_DRY_RUN=0
  fail2ban_banaction() { printf 'nftables-multiport\n'; }
  command() { return 1; }
  run assert_fail2ban_banaction
  [ "$status" -ne 0 ]
  [[ "$output" == *"apt-get install -y nft"* ]]
}

@test "assert_fail2ban_banaction accepts an installed firewall tool" {
  fail2ban_banaction() { printf 'nftables-multiport\n'; }
  command() { return 0; }
  ok() { printf 'OK: %s\n' "$*"; }
  run assert_fail2ban_banaction
  [ "$status" -eq 0 ]
  [[ "$output" == *"bans with nft"* ]]
}

@test "install_base_packages installs what fail2ban only Recommends" {
  export OH_DRY_RUN=1
  oh_run() { printf '%s\n' "$*"; }
  run install_base_packages
  [ "$status" -eq 0 ]
  # --no-install-recommends drops these, and without a firewall tool the jails
  # cannot start.
  [[ "$output" == *"nftables"* ]]
  [[ "$output" == *"iptables"* ]]
  [[ "$output" == *"python3-pyinotify"* ]]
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

@test "nginx_enabled_dir follows the include nginx.conf actually has" {
  conf="${BATS_TEST_TMPDIR}/nginx.conf"
  # Debian and Ubuntu include both directories.
  printf '%s\n' 'include /etc/nginx/conf.d/*.conf;' 'include /etc/nginx/sites-enabled/*;' >"$conf"
  run nginx_enabled_dir "$conf"
  [ "$status" -eq 0 ]
  [ "$output" = "/etc/nginx/sites-enabled" ]

  # nginx.org ships conf.d only: a vhost linked into sites-enabled is never read.
  printf '%s\n' 'include /etc/nginx/conf.d/*.conf;' >"$conf"
  run nginx_enabled_dir "$conf"
  [ "$status" -eq 0 ]
  [ "$output" = "/etc/nginx/conf.d" ]
}

@test "nginx_enabled_dir ignores a commented-out include and missing files" {
  conf="${BATS_TEST_TMPDIR}/commented.conf"
  printf '%s\n' '# include /etc/nginx/sites-enabled/*;' 'include /etc/nginx/conf.d/*.conf;' >"$conf"
  run nginx_conf_includes_sites_enabled "$conf"
  [ "$status" -ne 0 ]

  run nginx_enabled_dir "${BATS_TEST_TMPDIR}/missing.conf"
  [ "$status" -eq 0 ]
  [ "$output" = "/etc/nginx/conf.d" ]
}

@test "nginx_worker_account reads user and group from nginx.conf" {
  conf="${BATS_TEST_TMPDIR}/nginx.conf"
  printf '%s\n' 'user nginx nginx;' 'worker_processes auto;' >"$conf"
  # Emulate the nginx.org account; the test must not depend on the host passwd.
  id() {
    case "$*" in
      "-u nginx") return 0 ;;
      "-gn nginx") printf 'nginx\n'; return 0 ;;
    esac
    command id "$@"
  }
  run nginx_worker_account "$conf"
  [ "$status" -eq 0 ]
  [ "$output" = "nginx nginx" ]
}

@test "nginx_worker_account takes the user alone when nginx.conf names no group" {
  conf="${BATS_TEST_TMPDIR}/user-only.conf"
  printf '%s\n' 'user  nginx;' >"$conf"
  nginx_build_flag() { :; }
  id() {
    case "$*" in
      "-u nginx") return 0 ;;
      "-gn nginx") printf 'nginx\n'; return 0 ;;
    esac
    command id "$@"
  }
  run nginx_worker_account "$conf"
  [ "$status" -eq 0 ]
  [ "$output" = "nginx nginx" ]
}

@test "nginx_worker_account falls back to the build flags without a user directive" {
  conf="${BATS_TEST_TMPDIR}/no-user.conf"
  # A commented-out directive is not a directive.
  printf '%s\n' '#user  nobody;' 'worker_processes auto;' >"$conf"
  nginx_build_flag() {
    case "$1" in
      user | group) printf 'nginx' ;;
    esac
  }
  id() {
    case "$*" in
      "-u nginx") return 0 ;;
      "-gn nginx") printf 'nginx\n'; return 0 ;;
    esac
    command id "$@"
  }
  run nginx_worker_account "$conf"
  [ "$status" -eq 0 ]
  [ "$output" = "nginx nginx" ]
}

@test "nginx_worker_account never returns an account the host does not have" {
  conf="${BATS_TEST_TMPDIR}/nginx.org.conf"
  printf '%s\n' 'user nginx nginx;' >"$conf"
  nginx_build_flag() { :; }
  id() {
    case "$*" in
      "-u nginx") return 1 ;;
      "-u www-data") return 0 ;;
      "-gn www-data") printf 'www-data\n'; return 0 ;;
    esac
    command id "$@"
  }
  # PHP-FPM cannot chown its socket to a name that is not in /etc/passwd.
  run nginx_worker_account "$conf"
  [ "$status" -eq 0 ]
  [ "$output" = "www-data www-data" ]
}

@test "the panel pool socket belongs to the nginx worker account" {
  body="$(declare -f configure_panel_fpm)"
  grep -q 'nginx_worker_account' <<<"$body"
  grep -q 'assert_panel_socket_access' <<<"$body"
  grep -q 'listen.owner = ${worker_user}' <<<"$body"
  grep -q 'listen.group = ${worker_group}' <<<"$body"
  # www-data is only correct for the distro nginx; the nginx.org build that
  # replaces it wherever HTTP/3 is missing runs as nginx.
  ! grep -q 'listen.owner = www-data' <<<"$body"
  ! grep -q 'listen.group = www-data' <<<"$body"
}

@test "configure_nginx proves the panel vhost is part of the loaded configuration" {
  body="$(declare -f configure_nginx)"
  grep -q 'nginx_enabled_dir' <<<"$body"
  grep -q 'nginx -t' <<<"$body"
  grep -q 'nginx -T' <<<"$body"
  grep -q 'listen ${OH_PANEL_PORT} ssl;' <<<"$body"
  grep -q 'reload_or_start nginx' <<<"$body"
  # The link target must be the detected directory, never a hard-coded one.
  ! grep -q 'ln -sfn /etc/nginx/sites-available/openhosting.conf /etc/nginx/sites-enabled' <<<"$body"
}

@test "fail2ban.local defines allowipv6 instead of patching the package file" {
  write_file() { cat; }
  output="$(write_fail2ban_local)"
  [[ "$output" == *"[DEFAULT]"* ]]
  [[ "$output" == *"allowipv6 = auto"* ]]
}

@test "the dashboard filter counts rejected POSTs and nothing else" {
  write_file() { cat; }
  output="$(write_fail2ban_panel_filter)"
  [[ "$output" == *"[Definition]"* ]]
  regex="$(sed -n 's/^failregex = //p' <<<"$output")"
  [[ "$regex" == *'^<HOST> - \S+ \[[^\]]*\] "POST [^"]* HTTP/[0-9.]+" (?:401|403|429)'* ]]
  [[ "$output" == *"ignoreregex ="* ]]

  # A rejected login and the panel's rate limiter match; a scan does not.
  sample_log="${BATS_TEST_TMPDIR}/panel-access.log"
  printf '%s\n' \
    '203.0.113.9 - - [05/Dec/2026:10:00:00 +0000] "POST /login HTTP/2.0" 401 512 "-" "curl/8"' \
    '203.0.113.9 - - [05/Dec/2026:10:00:01 +0000] "POST /login HTTP/2.0" 429 128 "-" "curl/8"' \
    '198.51.100.7 - - [05/Dec/2026:10:00:02 +0000] "GET /wp-login.php HTTP/1.1" 404 153 "-" "sqlmap"' \
    >"$sample_log"
  # grep -E cannot replay the filter verbatim: it has no non-capturing groups,
  # no <HOST> placeholder and no backslash-escaped ] inside a bracket
  # expression, so translate those three before matching.
  sample_regex="$(sed \
    -e 's/\[\^\\\]\]\*/[^]]*/' \
    -e 's/(?:/(/' \
    -e 's/<HOST>/[0-9.]+/' <<<"$regex")"
  run grep -cE "$sample_regex" "$sample_log"
  [ "$output" = "2" ]
}

@test "the dashboard jail covers both entry points with the nginx access log" {
  write_file() { cat; }
  sshd_port() { printf '22\n'; }
  OH_PANEL_PORT=8443
  output="$(write_fail2ban_jail)"
  [[ "$output" == *"[openhosting-panel]"* ]]
  [[ "$output" == *"filter = openhosting-panel"* ]]
  [[ "$output" == *"logpath = /var/log/openhosting/panel-access.log"* ]]
  # A file log cannot inherit the journald backend from [DEFAULT].
  [[ "$output" == *$'[openhosting-panel]\nenabled = true\nbackend = auto'* ]]
  [[ "$output" == *"maxretry = 10"* ]]
  [[ "$output" == *"port = 80,443,8443"* ]]
  # The sshd jail keeps the journald backend.
  [[ "$output" == *$'[DEFAULT]\nbackend = systemd'* ]]
}

@test "panel_jail_ports deduplicates the panel port when it is 443" {
  OH_PANEL_PORT=443
  run panel_jail_ports
  [ "$status" -eq 0 ]
  [ "$output" = "80,443" ]
}


@test "ensure_panel_access_log creates the file a missing logpath would kill fail2ban for" {
  OH_LOG_DIR="${BATS_TEST_TMPDIR}/logs"
  run ensure_panel_access_log
  [ "$status" -eq 0 ]
  [ -f "${OH_LOG_DIR}/panel-access.log" ]
  [ "$(stat -c '%a' "${OH_LOG_DIR}/panel-access.log")" = "640" ]
}

@test "configure_logrotate rotates the panel logs and signals nginx" {
  write_file() { cat; }
  output="$(configure_logrotate)"
  [[ "$output" == *"/var/log/openhosting/panel-access.log /var/log/openhosting/panel-error.log {"* ]]
  [[ "$output" == *"rotate 8"* ]]
  [[ "$output" == *"kill -USR1"* ]]
  # copytruncate would leave a NUL-padded file for the jail to read.
  [[ "$output" != *"copytruncate"* ]]
  [[ "$output" != *"install.log"* ]]
}

@test "install and update both rotate the panel logs" {
  grep -q 'configure_logrotate' <<<"$(declare -f run_install)"
  grep -q 'configure_logrotate' <<<"$(declare -f run_update)"
}

@test "verify_installation retries the panel probe and reports diagnostics" {
  body="$(declare -f verify_installation)"
  grep -q 'panel_http_code' <<<"$body"
  grep -q 'describe_panel_endpoint' <<<"$body"
  ! grep -q 'curl -sk -o /dev/null' <<<"$body"
}

@test "verify_installation succeeds once the panel starts answering" {
  nginx() { return 0; }
  mariadb() { return 0; }
  mariadb_root_cnf() { printf '/dev/null\n'; }
  assert_panel_db_connectivity() { :; }
  systemctl() { return 0; }
  sleep() { :; }
  nginx_has_http3() { return 0; }
  nginx_version() { printf '1.29.0\n'; }
  assert_time_sync() { :; }
  assert_panel_front_controller() { :; }
  assert_panel_health() { printf 'OK: health\n'; }
  assert_panel_login_form() { printf 'OK: login\n'; }
  ok() { printf 'OK: %s\n' "$*"; }
  panel_http_code() {
    count=0
    [[ -f "${BATS_TEST_TMPDIR}/probes" ]] && count="$(cat "${BATS_TEST_TMPDIR}/probes")"
    count=$((count + 1))
    printf '%s\n' "$count" >"${BATS_TEST_TMPDIR}/probes"
    if [ "$count" -ge 3 ]; then printf '302\n'; else printf '000\n'; fi
  }
  run verify_installation
  [ "$status" -eq 0 ]
  [[ "$output" == *"HTTP 302"* ]]
  # It stopped as soon as nginx answered instead of burning all ten attempts.
  [ "$(cat "${BATS_TEST_TMPDIR}/probes")" = "3" ]
}

@test "verify_installation explains a panel that never answers" {
  nginx() { return 0; }
  mariadb() { return 0; }
  mariadb_root_cnf() { printf '/dev/null\n'; }
  assert_panel_db_connectivity() { :; }
  systemctl() { return 0; }
  sleep() { :; }
  panel_http_code() { printf '000\n'; }
  describe_panel_endpoint() { printf 'DIAGNOSTICS\n'; }
  assert_panel_front_controller() { :; }
  run verify_installation
  [ "$status" -ne 0 ]
  [[ "$output" == *"DIAGNOSTICS"* ]]
  [[ "$output" == *"did not answer on https://127.0.0.1:8443/"* ]]
}

@test "describe_panel_endpoint names the enabled directory when the vhost is missing" {
  nginx_enabled_dir() { printf '/etc/nginx/conf.d\n'; }
  nginx() { printf '%s\n' 'configuration file /etc/nginx/nginx.conf:' 'include /etc/nginx/conf.d/*.conf;'; }
  ss() { printf '%s\n' 'State Recv-Q Send-Q Local Address:Port Peer Address:Port'; }
  log() { printf '%s\n' "$*"; }
  OH_LOG_DIR="${BATS_TEST_TMPDIR}/logs"
  run describe_panel_endpoint
  [ "$status" -eq 0 ]
  [[ "$output" == *"State Recv-Q"* ]]
  [[ "$output" == *"not part of the configuration nginx loaded (enabled directory: /etc/nginx/conf.d)"* ]]
}

@test "describe_panel_socket names the account nginx runs as" {
  nginx_worker_account() { printf 'nginx nginx\n'; }
  log() { printf '%s\n' "$*"; }
  OH_PHP_CLI=8.5
  run describe_panel_socket
  [ "$status" -eq 0 ]
  [[ "$output" == *"nginx workers run as nginx:nginx"* ]]
  # Either the socket is there and usable, or the reason is spelled out.
  [[ "$output" == *"/run/php/openhosting.sock"* ]]
}

@test "assert_panel_socket_access dies when the socket never appears" {
  is_dry_run() { return 1; }
  sleep() { :; }
  describe_panel_socket() { printf 'SOCKET DIAGNOSTICS\n'; }
  run assert_panel_socket_access nginx
  [ "$status" -ne 0 ]
  [[ "$output" == *"SOCKET DIAGNOSTICS"* ]]
  [[ "$output" == *"php${OH_PHP_CLI}-fpm"* ]]
  [[ "$output" == *"/run/php/openhosting.sock"* ]]
}

@test "assert_panel_socket_access only logs in dry-run mode" {
  is_dry_run() { return 0; }
  log() { printf '%s\n' "$*"; }
  run assert_panel_socket_access nginx
  [ "$status" -eq 0 ]
  [[ "$output" == *"DRY-RUN"* ]]
}

@test "verify_installation reports a 502 with the socket owner" {
  nginx() { return 0; }
  mariadb() { return 0; }
  mariadb_root_cnf() { printf '/dev/null\n'; }
  assert_panel_db_connectivity() { :; }
  systemctl() { return 0; }
  sleep() { :; }
  nginx_has_http3() { return 0; }
  nginx_version() { printf '1.29.0\n'; }
  assert_time_sync() { :; }
  panel_http_code() { printf '502\n'; }
  describe_panel_socket() { printf 'SOCKET DIAGNOSTICS\n'; }
  assert_panel_front_controller() { :; }
  assert_panel_health() { printf 'OK: health\n'; }
  assert_panel_login_form() { printf 'OK: login\n'; }
  warn() { printf 'WARN: %s\n' "$*"; }
  run verify_installation
  # A gateway error is loud and explained, but not fatal: the panel is up.
  [ "$status" -eq 0 ]
  [[ "$output" == *"SOCKET DIAGNOSTICS"* ]]
  [[ "$output" == *"HTTP 502"* ]]
}

@test "the panel vhost ships a CSP, the httpoxy guard and a favicon location" {
  vhost="$(declare -f write_panel_vhost)"
  grep -q "Content-Security-Policy" <<<"$vhost"
  grep -q "default-src 'none'" <<<"$vhost"
  grep -q 'fastcgi_param HTTP_PROXY ""' <<<"$vhost"
  grep -q 'location = /favicon.ico' <<<"$vhost"
  grep -q "X-Frame-Options DENY" <<<"$vhost"
}

@test "the panel domain template matches the installer vhost" {
  template="${BATS_TEST_DIRNAME}/../../resources/vhosts/panel/domain.tpl"
  grep -q "Content-Security-Policy" "$template"
  grep -q 'fastcgi_param HTTP_PROXY ""' "$template"
  grep -q 'location = /favicon.ico' "$template"
}

@test "assert_release_has_front_controller rejects a release without public/index.php" {
  release="${BATS_TEST_TMPDIR}/release"
  mkdir -p "$release"
  run assert_release_has_front_controller "$release"
  [ "$status" -ne 0 ]
  [[ "$output" == *"Primary script unknown"* ]]

  mkdir -p "${release}/public/assets"
  printf '%s\n' '<?php' >"${release}/public/index.php"
  printf '%s\n' 'body {}' >"${release}/public/assets/panel.css"
  run assert_release_has_front_controller "$release"
  [ "$status" -eq 0 ]
}

@test "assert_release_has_front_controller warns when the stylesheet is missing" {
  release="${BATS_TEST_TMPDIR}/release"
  mkdir -p "${release}/public"
  printf '%s\n' '<?php' >"${release}/public/index.php"
  warn() { printf 'WARN: %s\n' "$*"; }
  run assert_release_has_front_controller "$release"
  [ "$status" -eq 0 ]
  [[ "$output" == *"panel.css"* ]]
}

@test "assert_panel_front_controller accepts the checked-in front controller" {
  OH_APP_DIR="${BATS_TEST_TMPDIR}/opt/openhosting"
  mkdir -p "$OH_APP_DIR"
  ln -sfn "${BATS_TEST_DIRNAME}/../.." "${OH_APP_DIR}/current"
  run assert_panel_front_controller
  [ "$status" -eq 0 ]
}

@test "write_ohctl_wrapper writes a shim into the current release" {
  OH_BIN="${BATS_TEST_TMPDIR}/bin"
  OH_APP_DIR="${BATS_TEST_TMPDIR}/opt/openhosting"
  OH_PHP_CLI=8.5
  mkdir -p "$OH_BIN"
  write_ohctl_wrapper ohctl
  [ -x "${OH_BIN}/ohctl" ]
  first_line="$(head -n 1 "${OH_BIN}/ohctl")"
  [ "$first_line" = '#!/bin/sh' ]
  grep -q 'php8.5' "${OH_BIN}/ohctl"
  grep -q "${OH_APP_DIR}/current/bin/ohctl" "${OH_BIN}/ohctl"
  grep -q '"\$@"' "${OH_BIN}/ohctl"
}

@test "deploy_panel installs a wrapper instead of copying ohctl" {
  body="$(declare -f deploy_panel)"
  grep -q 'write_ohctl_wrapper ohctl' <<<"$body"
  grep -q 'write_ohctl_wrapper ohsite' <<<"$body"
  ! grep -q 'install -m 0755 "$release_dir/bin/ohctl"' <<<"$body"
  grep -q 'assert_release_has_front_controller "$release_dir"' <<<"$body"
}

@test "bin/ohctl falls back to the installed release autoloader" {
  grep -q '/opt/openhosting/current/vendor/autoload.php' "${BATS_TEST_DIRNAME}/../../bin/ohctl"
}

@test "progress_percent clamps at both ends" {
  [ "$(progress_percent 0 13)" = "0" ]
  [ "$(progress_percent 1 13)" = "7" ]
  [ "$(progress_percent 13 13)" = "100" ]
  [ "$(progress_percent 99 13)" = "100" ]
  # A zero total must not divide by zero.
  [ "$(progress_percent 5 0)" = "0" ]
}

@test "progress_split fills proportional cells and never shows zero after work started" {
  [ "$(progress_split 0 13 28)" = "0 28" ]
  [ "$(progress_split 1 13 28)" = "2 26" ]
  [ "$(progress_split 7 13 28)" = "15 13" ]
  [ "$(progress_split 13 13 28)" = "28 0" ]
  # One step of a thousand is still visible.
  [ "$(progress_split 1 1000 28)" = "1 27" ]
  [ "$(progress_split 2 0 28)" = "0 28" ]
}

@test "progress_bar renders plain ASCII and no escape sequences" {
  [ "$(progress_bar 2 4 8 '#' '-')" = "####----" ]
  [ "$(progress_bar 0 4 8 '#' '-')" = "--------" ]
  bar="$(progress_bar 4 4 8 '#' '-')"
  [ "$bar" = "########" ]
  [[ "$bar" != *$'\033'* ]]
}

@test "progress_glyphs picks UTF-8 blocks only in a UTF-8 locale" {
  LC_ALL=C
  [ "$(progress_glyphs)" = "# -" ]
  LC_ALL=C.UTF-8
  [ "$(progress_glyphs)" = "█ ░" ]
}

@test "the progress bar stays silent when stderr is not a terminal but still counts" {
  output_file="${BATS_TEST_TMPDIR}/progress"
  progress_begin 13 >"$output_file" 2>&1
  [ "$OH_PROGRESS_ENABLED" = "0" ]
  [ ! -s "$output_file" ]
  # The counters run regardless: only the drawing is suppressed.
  progress_advance "Preflight checks"
  [ "$OH_PROGRESS_DONE" = "1" ]
}

@test "each step advances the progress counter up to the total" {
  OH_PROGRESS_TOTAL=2
  OH_PROGRESS_DONE=0
  step "one" 2>/dev/null
  [ "$OH_PROGRESS_DONE" = "1" ]
  step "two" 2>/dev/null
  [ "$OH_PROGRESS_DONE" = "2" ]
  # Never past the end, whatever the installer does.
  step "three" 2>/dev/null
  [ "$OH_PROGRESS_DONE" = "2" ]
}

@test "the advertised step totals match the steps the installer runs" {
  steps="$(grep -c '^  step "' "${BATS_TEST_DIRNAME}/../../install.sh")"
  # run_install owns one step of its own; run_update reuses the rest.
  [ "$OH_PROGRESS_STEPS_INSTALL" = "$steps" ]
  [ "$OH_PROGRESS_STEPS_UPDATE" = "$((steps - 1))" ]
}

@test "the installer finishes the bar before the summary and aborts it on failure" {
  main_body="$(declare -f main)"
  grep -q 'progress_begin "$OH_PROGRESS_STEPS_INSTALL"' <<<"$main_body"
  grep -q 'progress_begin "$OH_PROGRESS_STEPS_UPDATE"' <<<"$main_body"
  grep -q 'progress_finish' <<<"$main_body"
  trap_body="$(declare -f trap_handler)"
  grep -q 'progress_abort' <<<"$trap_body"
  # die() and the EXIT trap both abort, so a failure never leaves the bar
  # swallowing the shell prompt.
  grep -q 'progress_abort' <<<"$(declare -f die)"
  grep -q "trap 'progress_abort' EXIT" "${BATS_TEST_DIRNAME}/../../install.sh"
}

