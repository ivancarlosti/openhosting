#!/usr/bin/env bash
#
# OpenHosting installer
#
# nginx and nvm configuration snippets below intentionally contain
# unexpanded $variables (they are written to files, not evaluated by bash).
# shellcheck disable=SC2016
#
#   sudo DB_ENGINE=MARIADB_12.3 bash install.sh
#   sudo bash install.sh --update
#   sudo bash install.sh --dry-run --verbose
#
# Environment:
#   DB_ENGINE=MARIADB_12.3        database engine (MariaDB 12.x only)
#   OPENHOSTING_VERSION=main      release tag or branch to deploy
#   OPENHOSTING_SRC=/path         deploy from a local checkout (development)
#   OPENHOSTING_SHA256=<hash>     expected tarball checksum
#   OH_PANEL_PORT=8443            panel HTTPS port
#
# The script doubles as a library for the bats test suite:
#   OPENHOSTING_LIB_ONLY=1 source install.sh

if [[ "${OPENHOSTING_LIB_ONLY:-0}" != "1" ]]; then
  set -Eeuo pipefail
fi

OH_NAME="OpenHosting"
OH_SLUG="openhosting"
OH_USER="openhosting"
OH_HOME="/home/${OH_USER}"
OH_ETC="/etc/${OH_SLUG}"
OH_STATE="/var/lib/${OH_SLUG}"
OH_STATE_STAGES="${OH_STATE}/state"
OH_LOG_DIR="/var/log/${OH_SLUG}"
OH_LOG_FILE="${OH_LOG_DIR}/install.log"
OH_SECRETS="${OH_ETC}/secrets"
OH_SSL="${OH_ETC}/ssl"
OH_ACME_WEBROOT="${OH_STATE}/acme"
OH_APP_DIR="/opt/${OH_SLUG}"
OH_BIN="/usr/local/bin"
OH_PHP_CLI="${OH_PHP_CLI:-8.5}"
OH_PHP_VERSIONS="${OH_PHP_VERSIONS:-8.2 8.3 8.4 8.5 8.6}"
OH_PANEL_PORT="${OH_PANEL_PORT:-8443}"
# Panel metadata: SQLite by default (CloudPanel-style, survives a MariaDB
# outage); set PANEL_DB_ENGINE=mariadb or --panel-db=mariadb to keep the
# historical layout. Hosted site databases always stay on MariaDB.
OH_PANEL_DB_ENGINE="${OH_PANEL_DB_ENGINE:-sqlite}"
OH_NGINX_SOURCE="${OH_NGINX_SOURCE:-auto}"
OH_VALKEY_SOURCE="${OH_VALKEY_SOURCE:-auto}"
OH_SWAP="${OH_SWAP:-1}"
OH_DRY_RUN="${OH_DRY_RUN:-0}"
OH_VERBOSE="${OH_VERBOSE:-0}"
OH_UPDATE="${OH_UPDATE:-0}"
DB_ENGINE="${DB_ENGINE:-MARIADB_12.3}"
OH_DB_HOST="${OH_DB_HOST:-127.0.0.1}"
# MariaDB runs with skip-name-resolve, so a TCP connection from the loopback
# address is matched as host "127.0.0.1" and never resolved to "localhost".
# Every account the panel uses therefore exists for both loopback hosts.
OH_DB_LOOPBACK_HOSTS=(localhost "${OH_DB_HOST}")
OPENHOSTING_VERSION="${OPENHOSTING_VERSION:-main}"
OPENHOSTING_REPO="${OPENHOSTING_REPO:-ivancarlosti/openhosting}"


c_reset=$'\033[0m'; c_red=$'\033[31m'; c_green=$'\033[32m'
c_yellow=$'\033[33m'; c_blue=$'\033[34m'; c_bold=$'\033[1m'

# ---------------------------------------------------------------------------
# Install progress bar
#
# One blue bar pinned to the last line of stderr: `step` advances it, and every
# other message erases the line, prints itself above it and redraws the bar.
# It is strictly stderr, so redirected output, CI and `bats` (pipes, not TTYs)
# get the plain text they always got, and NO_COLOR/TERM=dumb opt out too.
#
# The two halves are split on purpose: progress_percent/progress_split/
# progress_bar are pure functions (tested by tests/installer/install.bats),
# progress_begin/advance/draw/finish/abort hold the state.
# ---------------------------------------------------------------------------

OH_PROGRESS_STEPS_INSTALL=13
OH_PROGRESS_STEPS_UPDATE=12
OH_PROGRESS_WIDTH=28
OH_PROGRESS_TOTAL=0
OH_PROGRESS_DONE=0
OH_PROGRESS_LABEL=""
OH_PROGRESS_ENABLED=0

progress_supported() {
  [[ -t 2 ]] || return 1
  [[ "${TERM:-dumb}" != "dumb" ]] || return 1
  [[ -z "${NO_COLOR:-}" ]] || return 1
  return 0
}

progress_enabled() {
  [[ "$OH_PROGRESS_ENABLED" == "1" ]]
}

# Filled percentage, clamped and rounded down so the number never overtakes the
# bar. Pure: `progress_percent DONE TOTAL`.
progress_percent() {
  local done=${1:-0} total=${2:-0}
  (( total > 0 )) || { printf '0\n'; return 0; }
  (( done < 0 )) && done=0
  (( done > total )) && done=$total
  printf '%s\n' "$(( done * 100 / total ))"
}

# Filled and empty cell counts for `WIDTH` cells. A partial first cell is
# rounded up, so step 1 of 13 is already visible instead of looking stuck at 0.
progress_split() {
  local done=${1:-0} total=${2:-0} width=${3:-28} filled
  (( width > 0 )) || width=1
  (( total > 0 )) || { printf '0 %s\n' "$width"; return 0; }
  (( done < 0 )) && done=0
  (( done > total )) && done=$total
  filled=$(( done * width / total ))
  (( done > 0 && filled == 0 )) && filled=1
  (( filled > width )) && filled=$width
  printf '%s %s\n' "$filled" "$(( width - filled ))"
}

repeat_char() {
  local char="$1" count="$2" padding=""
  (( count > 0 )) || { printf ''; return 0; }
  printf -v padding '%*s' "$count" ''
  printf '%s' "${padding// /$char}"
}

# `progress_bar DONE TOTAL WIDTH [FULL] [EMPTY]` -> the bar without colour.
progress_bar() {
  local done=${1:-0} total=${2:-0} width=${3:-28} full="${4:-#}" empty="${5:--}"
  local filled blanks
  read -r filled blanks <<<"$(progress_split "$done" "$total" "$width")"
  printf '%s%s\n' "$(repeat_char "$full" "$filled")" "$(repeat_char "$empty" "$blanks")"
}

progress_glyphs() {
  case "${LC_ALL:-${LC_CTYPE:-${LANG:-}}}" in
    *UTF-8*|*utf8*|*UTF8*) printf '%s %s\n' '█' '░' ;;
    *) printf '%s %s\n' '#' '-' ;;
  esac
}

progress_begin() {
  OH_PROGRESS_TOTAL=${1:-0}
  OH_PROGRESS_DONE=0
  OH_PROGRESS_LABEL=${2:-}
  OH_PROGRESS_ENABLED=0
  progress_supported || return 0
  OH_PROGRESS_ENABLED=1
  progress_draw
}

progress_clear() {
  progress_enabled || return 0
  printf '\r\033[2K' >&2
}

progress_draw() {
  progress_enabled || return 0
  local bar percent full empty
  read -r full empty <<<"$(progress_glyphs)"
  bar="$(progress_bar "$OH_PROGRESS_DONE" "$OH_PROGRESS_TOTAL" "$OH_PROGRESS_WIDTH" "$full" "$empty")"
  percent="$(progress_percent "$OH_PROGRESS_DONE" "$OH_PROGRESS_TOTAL")"
  printf '\r\033[2K%s%s%s %3s%%  %s' "$c_blue" "$bar" "$c_reset" "$percent" "$OH_PROGRESS_LABEL" >&2
}

# Counters only: `step` prints its heading first and then redraws.
progress_advance() {
  OH_PROGRESS_LABEL=${1:-$OH_PROGRESS_LABEL}
  (( OH_PROGRESS_DONE < OH_PROGRESS_TOTAL )) && OH_PROGRESS_DONE=$(( OH_PROGRESS_DONE + 1 ))
  return 0
}

progress_finish() {
  progress_enabled || return 0
  OH_PROGRESS_DONE=$OH_PROGRESS_TOTAL
  progress_draw
  # Freeze the bar and start a new line for the summary.
  OH_PROGRESS_ENABLED=0
  printf '\n' >&2
}

# Leaves the partial bar behind: a failed install should show how far it got.
progress_abort() {
  progress_enabled || return 0
  printf '\n' >&2
  OH_PROGRESS_ENABLED=0
}

log() {
  local line
  line="$(date '+%Y-%m-%d %H:%M:%S') $*"
  if [[ -n "${OH_LOG_FILE:-}" && -d "${OH_LOG_DIR:-/nonexistent}" ]]; then
    printf '%s\n' "$line" >>"$OH_LOG_FILE" 2>/dev/null || true
  fi
  printf '%s\n' "$line" >&2
}

info()  { progress_clear; printf '%s[info]%s  %s\n' "$c_blue"   "$c_reset" "$*" >&2; log "INFO  $*"; progress_draw; }
ok()    { progress_clear; printf '%s[ ok ]%s  %s\n' "$c_green"  "$c_reset" "$*" >&2; log "OK    $*"; progress_draw; }
warn()  { progress_clear; printf '%s[warn]%s  %s\n' "$c_yellow" "$c_reset" "$*" >&2; log "WARN  $*"; progress_draw; }
error() { progress_clear; printf '%s[fail]%s  %s\n' "$c_red"    "$c_reset" "$*" >&2; log "ERROR $*"; progress_draw; }
die()   { error "$*"; progress_abort; exit 1; }

step() {
  progress_advance "$*"
  progress_clear
  if progress_enabled; then
    printf '%s==> %s%s\n' "$c_bold" "$*" "$c_reset" >&2
  else
    printf '\n%s==> %s%s\n' "$c_bold" "$*" "$c_reset" >&2
  fi
  log "STEP  $*"
  progress_draw
}

is_dry_run() { [[ "$OH_DRY_RUN" == "1" ]]; }

oh_run() {
  if is_dry_run; then
    log "DRY-RUN: $*"
    return 0
  fi
  if [[ "$OH_VERBOSE" == "1" ]]; then
    log "EXEC: $*"
  fi
  "$@"
}

# Copies the tail of a unit's journal into the installer output and the install
# log, so a service that refuses to start explains itself instead of only
# bumping the exit code.
log_unit_failure() {
  local unit="$1" line
  command -v journalctl >/dev/null 2>&1 || return 0
  while IFS= read -r line; do
    log "  ${line}"
  done < <(journalctl -u "$unit" --no-pager -n 20 2>/dev/null || true)
}

# Reloads a unit that is already running and starts it otherwise. `systemctl
# reload` exits non-zero on a stopped unit ("nginx.service is not active,
# cannot reload."), which used to abort the install whenever apt, policy-rc.d
# or an operator had left nginx down. `restart` is deliberately not used: a
# reload keeps live sites serving during --update.
reload_or_start() {
  local unit="$1"
  if is_dry_run; then
    log "DRY-RUN: reload ${unit} if it is running, otherwise start it"
    return 0
  fi
  if systemctl is-active --quiet "$unit"; then
    if ! oh_run systemctl reload "$unit"; then
      log_unit_failure "$unit"
      die "Unit ${unit} is running but could not be reloaded; see journalctl -u ${unit}."
    fi
  else
    info "Unit ${unit} is not running; starting it"
    if ! oh_run systemctl start "$unit"; then
      log_unit_failure "$unit"
      die "Unit ${unit} could not be started; see journalctl -u ${unit} and ${OH_LOG_FILE}."
    fi
  fi
  systemctl is-active --quiet "$unit" \
    || die "Unit ${unit} is not active after the reload/start attempt; see journalctl -u ${unit}."
}


usage() {
  cat <<'EOF'
OpenHosting installer

Usage: sudo bash install.sh [options]

Options:
  --update             upgrade an existing installation (keeps sites and data)
  --dry-run            print every system change without applying it
  --verbose            trace commands
  --no-swap            do not create a swap file
  --panel-port=PORT    panel HTTPS port (default 8443)
  --panel-db=sqlite|mariadb
                       panel metadata store (default sqlite, CloudPanel-style)
  --nginx=auto|distro|nginx.org
                       which nginx build to use (auto detects HTTP/3 support)
  --valkey=auto|distro|source
                       install Valkey from the distribution or build it
  -h, --help           show this help

Environment:
  DB_ENGINE            MARIADB_12.3 (default). MySQL is not supported.
  PANEL_DB_ENGINE      sqlite (default) or mariadb, for the panel metadata only
  OPENHOSTING_VERSION  release tag or branch to deploy (default main)
  OPENHOSTING_SRC      deploy from a local checkout instead of a tarball
EOF
}

parse_args() {
  while (($# > 0)); do
    case "$1" in
      --update)      OH_UPDATE=1 ;;
      --dry-run)     OH_DRY_RUN=1 ;;
      --verbose)     OH_VERBOSE=1 ;;
      --no-swap)     OH_SWAP=0 ;;
      --panel-port=*) OH_PANEL_PORT="${1#*=}" ;;
      --panel-db=*)  OH_PANEL_DB_ENGINE="${1#*=}" ;;
      --nginx=*)     OH_NGINX_SOURCE="${1#*=}" ;;
      --valkey=*)    OH_VALKEY_SOURCE="${1#*=}" ;;
      -h|--help)     usage; exit 0 ;;
      *)             die "Unknown option: $1 (see --help)" ;;
    esac
    shift
  done
  case "$OH_PANEL_DB_ENGINE" in
    sqlite|mariadb) ;;
    *) die "PANEL_DB_ENGINE/--panel-db must be sqlite or mariadb, not '${OH_PANEL_DB_ENGINE}'." ;;
  esac
}

mark_done() {
  local stage="$1"
  if is_dry_run; then
    return 0
  fi
  install -d -m 0755 "$OH_STATE_STAGES"
  date '+%Y-%m-%dT%H:%M:%S%z' >"${OH_STATE_STAGES}/${stage}"
}

is_done() {
  [[ -f "${OH_STATE_STAGES}/${1}" ]]
}

# ---------------------------------------------------------------------------
# Platform detection and preflight checks
# ---------------------------------------------------------------------------

detect_os() {
  [[ -r /etc/os-release ]] || die "Cannot read /etc/os-release: unsupported operating system."
  local id version codename
  # shellcheck disable=SC1091
  . /etc/os-release
  id="${ID:-}"
  version="${VERSION_ID:-}"
  codename="${VERSION_CODENAME:-${UBUNTU_CODENAME:-}}"
  OH_OS_ID="$id"
  OH_OS_VERSION="$version"
  OH_OS_CODENAME="$codename"
  OH_ARCH="$(dpkg --print-architecture 2>/dev/null || uname -m)"

  case "${id}:${codename}" in
    debian:trixie|debian:bookworm|ubuntu:jammy|ubuntu:noble|ubuntu:resolute) ;;
    *) die "Unsupported operating system: ${id} ${version} (${codename}). Supported: Debian 12 (bookworm), Debian 13 (trixie), Ubuntu 22.04 (jammy), 24.04 (noble), 26.04 (resolute)." ;;
  esac

  case "$OH_ARCH" in
    amd64|arm64) ;;
    *) die "Unsupported architecture: ${OH_ARCH}. Supported: amd64, arm64." ;;
  esac

  ok "Detected ${OH_NAME} target: ${id} ${version} (${codename}) ${OH_ARCH}"
}

container_virt() {
  local virt=""
  if command -v systemd-detect-virt >/dev/null 2>&1; then
    virt="$(systemd-detect-virt --container 2>/dev/null || true)"
  fi
  if [[ -z "$virt" ]]; then
    if [[ -f /.dockerenv ]]; then
      virt="docker"
    elif [[ -f /run/.containerenv ]]; then
      virt="podman"
    elif grep -qaE '(^|/)(lxc|docker|openvz)' /proc/1/cgroup 2>/dev/null; then
      virt="container"
    fi
  fi
  printf '%s' "$virt"
}

assert_supported_platform() {
  local virt
  virt="$(container_virt)"
  case "$virt" in
    ''|none|kvm|qemu|vmware|microsoft|xen|bochs|hyperv|oracle|parallels|virtualbox) ;;
    lxc|lxc-libvirt|openvz|systemd-nspawn|docker|podman|containerd|rkt|container)
      die "${OH_NAME} must run on a virtual machine or bare metal, not inside ${virt}. OpenHosting manages system services, firewall rules and per-site Linux users." ;;
    *)
      warn "Unrecognised virtualisation '${virt}'; continuing, but container environments are not supported." ;;
  esac
}

port_in_use() {
  local port="$1"
  command -v ss >/dev/null 2>&1 || return 1
  [[ -n "$(ss -Hltnu "sport = :${port}" 2>/dev/null || true)" ]]
}

assert_ports_free() {
  local port
  for port in 80 443 3306 "$OH_PANEL_PORT"; do
    if port_in_use "$port"; then
      if [[ "$OH_UPDATE" == "1" ]] && is_done services; then
        warn "Port ${port} is in use but belongs to an existing ${OH_NAME} installation (update mode)."
        continue
      fi
      die "Port ${port} is already in use. Identify the process with: ss -ltnp 'sport = :${port}'"
    fi
  done
  ok "Required ports are free: 80, 443, 3306, ${OH_PANEL_PORT}"
}

assert_hostname_resolves() {
  local fqdn
  fqdn="$(hostname -f 2>/dev/null || hostname)"
  if ! getent hosts "$fqdn" >/dev/null 2>&1; then
    warn "Hostname '${fqdn}' does not resolve. Add it to /etc/hosts, otherwise Let's Encrypt certificate issuance will fail."
  fi
}

available_kb() {
  df -Pk "$1" 2>/dev/null | awk 'NR==2 {print $4}'
}

assert_disk_space() {
  local needed_kb=$((10 * 1024 * 1024)) avail
  avail="$(available_kb /)"
  [[ -n "$avail" ]] || die "Unable to determine free space on /."
  if (( avail < needed_kb )); then
    die "At least 10 GB of free space is required on /, found $((avail / 1024)) MB."
  fi
  ok "Free space on /: $((avail / 1024)) MB"
}

assert_panel_port() {
  [[ "$OH_PANEL_PORT" =~ ^[0-9]+$ ]] || die "--panel-port must be numeric."
  if (( OH_PANEL_PORT < 1024 || OH_PANEL_PORT > 65535 )); then
    die "--panel-port must be between 1024 and 65535."
  fi
}

# ---------------------------------------------------------------------------
# Component capability checks
# ---------------------------------------------------------------------------

nginx_installed() {
  command -v nginx >/dev/null 2>&1
}

nginx_has_http3() {
  nginx_installed || return 1
  local build
  build="$(nginx -V 2>&1 || true)"
  grep -q -- '--with-http_v3_module' <<<"$build"
}

nginx_version() {
  nginx_installed || return 1
  nginx -v 2>&1 | sed -e 's/^nginx version: nginx\///'
}

resolve_nginx_source() {
  case "$OH_NGINX_SOURCE" in
    distro)
      printf 'distro'
      ;;
    nginx.org|nginxorg)
      printf 'nginx.org'
      ;;
    auto)
      if nginx_has_http3; then
        printf 'distro'
      else
        printf 'nginx.org'
      fi
      ;;
    *)
      die "Invalid --nginx value '${OH_NGINX_SOURCE}'. Use auto, distro or nginx.org."
      ;;
  esac
}

validate_db_engine() {
  local engine="${1:-$DB_ENGINE}"
  case "$engine" in
    MARIADB_12.*)
      [[ "$engine" =~ ^MARIADB_12\.[0-9]+$ ]] || die "Invalid DB_ENGINE '${engine}'. Expected MARIADB_12.3."
      printf '%s' "$engine"
      ;;
    MYSQL*|MARIADB_10.*|MARIADB_11.*)
      die "DB_ENGINE '${engine}' is not supported. ${OH_NAME} only supports MariaDB 12.x; set DB_ENGINE=MARIADB_12.3."
      ;;
    *)
      die "Unknown DB_ENGINE '${engine}'. ${OH_NAME} only supports MariaDB 12.x; set DB_ENGINE=MARIADB_12.3."
      ;;
  esac
}

mariadb_series() {
  local engine
  engine="$(validate_db_engine "${1:-$DB_ENGINE}")"
  printf '%s' "${engine#MARIADB_}"
}

valkey_package_available() {
  apt-cache show valkey-server >/dev/null 2>&1
}

resolve_valkey_source() {
  case "$OH_VALKEY_SOURCE" in
    distro) printf 'distro' ;;
    source) printf 'source' ;;
    auto)
      if valkey_package_available; then printf 'distro'; else printf 'source'; fi
      ;;
    *) die "Invalid --valkey value '${OH_VALKEY_SOURCE}'. Use auto, distro or source." ;;
  esac
}

php_versions() {
  local -a versions
  read -r -a versions <<<"$OH_PHP_VERSIONS"
  printf '%s\n' "${versions[@]}"
}

assert_panel_php() {
  local version
  for version in $(php_versions); do
    [[ "$version" == "$OH_PHP_CLI" ]] && return 0
  done
  die "Panel PHP ${OH_PHP_CLI} is not part of OH_PHP_VERSIONS='${OH_PHP_VERSIONS}'."
}

# ---------------------------------------------------------------------------
# APT helpers
# ---------------------------------------------------------------------------

apt_refresh() {
  oh_run env DEBIAN_FRONTEND=noninteractive apt-get update -qq
}

apt_install() {
  oh_run env DEBIAN_FRONTEND=noninteractive apt-get install -y \
    -o Dpkg::Options::=--force-confnew \
    -o Dpkg::Options::=--force-confdef \
    --no-install-recommends "$@"
}

apt_remove() {
  oh_run env DEBIAN_FRONTEND=noninteractive apt-get purge -y \
    -o Dpkg::Options::=--force-confnew "$@"
}

package_installed() {
  local status
  status="$(dpkg-query -W -f='${Status}' "$1" 2>/dev/null || true)"
  grep -q 'install ok installed' <<<"$status"
}

installed_packages_matching() {
  dpkg-query -W -f='${Package}\n' "$1" 2>/dev/null || true
}

install_apt_key() {
  local url="$1" keyring="$2" tmp
  if is_dry_run; then
    log "DRY-RUN: import key ${url} -> ${keyring}"
    return 0
  fi
  tmp="$(mktemp)"
  curl -fsSL "$url" -o "$tmp"
  install -d -m 0755 "$(dirname "$keyring")"
  gpg --dearmor --yes --output "$keyring" "$tmp"
  chmod 0644 "$keyring"
  rm -f "$tmp"
}

write_file() {
  local path="$1" mode="${2:-0644}"
  if is_dry_run; then
    log "DRY-RUN: write ${path} (mode ${mode})"
    cat >/dev/null
    return 0
  fi
  install -d -m 0755 "$(dirname "$path")"
  cat >"$path"
  chmod "$mode" "$path"
}

# ---------------------------------------------------------------------------
# Repositories
# ---------------------------------------------------------------------------

nginx_org_required() {
  [[ "$(resolve_nginx_source)" == "nginx.org" ]]
}

configure_sury_repo() {
  local keyring="/usr/share/keyrings/sury-php.gpg"
  local list="/etc/apt/sources.list.d/sury-php.list"
  info "Configuring the Sury PHP repository (PHP ${OH_PHP_VERSIONS// /, })"
  install_apt_key "https://packages.sury.org/php/apt.gpg" "$keyring"
  printf 'deb [signed-by=%s] https://packages.sury.org/php/ %s main\n' \
    "$keyring" "$OH_OS_CODENAME" | write_file "$list" 0644
}

configure_mariadb_repo() {
  local series keyring list os
  series="$(mariadb_series)"
  keyring="/usr/share/keyrings/mariadb.gpg"
  list="/etc/apt/sources.list.d/openhosting-mariadb.list"
  os="$OH_OS_ID"
  case "$os" in debian|ubuntu) ;; *) die "Unsupported MariaDB repository platform: ${os}" ;; esac
  info "Configuring the MariaDB ${series} repository (${os}/${OH_OS_CODENAME})"
  install_apt_key "https://mariadb.org/mariadb_release_signing_key.asc" "$keyring"
  printf 'deb [signed-by=%s] https://mirror.mariadb.org/repo/%s/%s %s main\n' \
    "$keyring" "$series" "$os" "$OH_OS_CODENAME" | write_file "$list" 0644
  printf 'Package: *\nPin: origin mirror.mariadb.org\nPin-Priority: 1000\n' \
    | write_file "/etc/apt/preferences.d/openhosting-mariadb" 0644
}

configure_nginx_repo() {
  local source keyring list
  source="$(resolve_nginx_source)"
  if [[ "$source" == "distro" ]]; then
    ok "Distribution nginx already provides HTTP/3 ($(nginx_version 2>/dev/null || printf 'unknown')); keeping it."
    return 0
  fi
  keyring="/usr/share/keyrings/nginx-org.gpg"
  list="/etc/apt/sources.list.d/nginx-org.list"
  info "Distribution nginx lacks --with-http_v3_module on ${OH_OS_ID} ${OH_OS_CODENAME}; switching to nginx.org mainline"
  install_apt_key "https://nginx.org/keys/nginx_signing.key" "$keyring"
  printf 'deb [signed-by=%s] https://nginx.org/packages/mainline/%s %s nginx\n' \
    "$keyring" "$OH_OS_ID" "$OH_OS_CODENAME" | write_file "$list" 0644
  printf 'Package: nginx*\nPin: origin nginx.org\nPin-Priority: 1000\n' \
    | write_file "/etc/apt/preferences.d/openhosting-nginx" 0644
}

configure_repositories() {
  step "Configuring package repositories"
  validate_db_engine >/dev/null
  bootstrap_dependencies
  configure_sury_repo
  configure_mariadb_repo
  configure_nginx_repo
  apt_refresh
  mark_done repositories
}

bootstrap_dependencies() {
  local tool
  local -a missing=()
  for tool in curl gpg; do
    command -v "$tool" >/dev/null 2>&1 || missing+=("$tool")
  done
  if ((${#missing[@]} > 0)); then
    info "Installing bootstrap dependencies: ${missing[*]}"
    apt_refresh
    apt_install curl gnupg ca-certificates
  fi
}

# ---------------------------------------------------------------------------
# Packages and system services
# ---------------------------------------------------------------------------

install_base_packages() {
  # fail2ban declares python3-systemd (the journald backend) as a hard
  # dependency but only *Recommends* everything else it needs at run time:
  # "nftables | iptables" for the ban action and "python3-pyinotify" for
  # efficient log monitoring. --no-install-recommends drops those, and without a
  # firewall tool the default ban action cannot start, the jail fails to load
  # and fail2ban shuts itself down - on Ubuntu its SysV unit still reports
  # "active" in that state, so nothing surfaces the failure. They are therefore
  # installed explicitly.
  local -a packages=(
    curl wget sudo cron nano fail2ban python3-systemd python3-pyinotify
    nftables iptables putty-tools gnupg
    ca-certificates lsb-release unzip chrony locales-all ufw rclone git acl
    rsync openssl iproute2 logrotate certbot zstd
  )
  info "Installing base packages"
  apt_install "${packages[@]}"
  if ! is_dry_run; then
    sed -i 's/^# *en_US.UTF-8 UTF-8/en_US.UTF-8 UTF-8/' /etc/locale.gen 2>/dev/null || true
    locale-gen >/dev/null 2>&1 || true
  fi
  # The panel, TLS validation and the cron schedule all assume a correct clock.
  oh_run systemctl enable --now chrony
}

php_extension_candidates() {
  printf '%s\n' \
    cli fpm common mysql curl gd mbstring intl xml zip bcmath soap opcache imagick redis readline sqlite3
}

install_php_versions() {
  local version ext package
  local -a requested=()
  info "Installing PHP ${OH_PHP_VERSIONS// /, } (panel/CLI runs on ${OH_PHP_CLI})"
  for version in $(php_versions); do
    for ext in $(php_extension_candidates); do
      package="php${version}-${ext}"
      if apt-cache show "$package" >/dev/null 2>&1; then
        requested+=("$package")
      else
        warn "Package ${package} is not published for ${OH_OS_ID} ${OH_OS_CODENAME}; skipping."
      fi
    done
  done
  ((${#requested[@]} > 0)) || die "No PHP packages are available from the Sury repository. Check network access and the repository configuration."
  apt_install "${requested[@]}"
  command -v "php${OH_PHP_CLI}" >/dev/null 2>&1 \
    || die "PHP ${OH_PHP_CLI} CLI was not installed; it is required by the OpenHosting panel."
  configure_php_fpm_graceful
  mark_done php
}

# PHP-FPM's master kills in-flight requests on a reload when
# process_control_timeout is 0 (the shipped default). A site:add:php, a PHP
# version switch or a pool change would therefore answer a live request with
# 502 - including the panel request that is running the CLI when it changes a
# PHP 8.5 pool. Ten seconds is long enough for a normal request to finish and
# restores the graceful-reload contract every control panel needs.
configure_php_fpm_graceful() {
  local version conf
  for version in $(php_versions); do
    conf="/etc/php/${version}/fpm/php-fpm.conf"
    if is_dry_run; then
      log "DRY-RUN: set process_control_timeout = 10s in ${conf}"
      continue
    fi
    [[ -f "$conf" ]] || continue
    if grep -qE '^[[:space:]]*process_control_timeout[[:space:]]*=' "$conf"; then
      sed -i 's/^[[:space:]]*process_control_timeout[[:space:]]*=.*/process_control_timeout = 10s/' "$conf"
    elif grep -qE '^[[:space:]]*;process_control_timeout[[:space:]]*=' "$conf"; then
      sed -i 's/^[[:space:]]*;process_control_timeout[[:space:]]*=.*/process_control_timeout = 10s/' "$conf"
    else
      sed -i '/^\[global\]/a process_control_timeout = 10s' "$conf"
    fi
    # Every site version must be running before a site is attached to it: a
    # pool write only reloads the service, and "systemctl reload" refuses an
    # inactive unit. apt's auto-start is suppressed on some hosts, so start and
    # enable each version explicitly.
    systemctl enable "php${version}-fpm" >/dev/null 2>&1 || true
    if ! systemctl is-active --quiet "php${version}-fpm"; then
      systemctl start "php${version}-fpm" >/dev/null 2>&1 || true
    elif [[ "$OH_UPDATE" == "1" ]]; then
      # Reload is graceful; the new signal handling takes effect on the next
      # natural restart but no live site is interrupted by the update itself.
      systemctl reload "php${version}-fpm" >/dev/null 2>&1 || true
    else
      systemctl restart "php${version}-fpm" >/dev/null 2>&1 || true
    fi
  done
  ok "PHP-FPM reloads are graceful (process_control_timeout = 10s)"
}

install_nginx() {
  local source
  local -a distro_packages=()
  source="$(resolve_nginx_source)"
  info "Installing nginx (source selection: ${source})"
  if [[ "$source" == "nginx.org" ]]; then
    while read -r package; do
      [[ -n "$package" ]] && distro_packages+=("$package")
    done < <(installed_packages_matching 'nginx*'; installed_packages_matching 'libnginx-mod-*')
    if ((${#distro_packages[@]} > 0)); then
      info "Removing distribution nginx packages that conflict with nginx.org"
      apt_remove "${distro_packages[@]}"
    fi
  fi
  apt_install nginx
  if ! is_dry_run && ! nginx_has_http3; then
    die "The installed nginx does not provide --with-http_v3_module. Rerun with --nginx=nginx.org."
  fi
  # Start it here as well: package auto-start is suppressed on some hosts
  # (policy-rc.d, images built with services disabled) and nginx was the only
  # service the installer left entirely to apt. reload_or_start() prints the
  # unit journal when it refuses to come up.
  oh_run systemctl enable nginx
  reload_or_start nginx
  mark_done nginx
}

install_mariadb() {
  local series
  series="$(mariadb_series)"
  info "Installing MariaDB ${series}"
  apt_install mariadb-server mariadb-client mariadb-backup
  oh_run systemctl enable mariadb
  oh_run systemctl restart mariadb
  mark_done mariadb
}

setup_swap() {
  local size="2G"
  if [[ "$OH_SWAP" != "1" ]]; then
    info "Skipping swap creation (--no-swap)"
    return 0
  fi
  if [[ -n "$(swapon --show --noheadings 2>/dev/null || true)" ]]; then
    ok "Swap is already enabled"
    return 0
  fi
  info "Creating a ${size} swap file at /swapfile"
  if is_dry_run; then
    log "DRY-RUN: create ${size} /swapfile and register it in /etc/fstab"
    return 0
  fi
  if command -v fallocate >/dev/null 2>&1; then
    fallocate -l "$size" /swapfile || dd if=/dev/zero of=/swapfile bs=1M count=2048 status=none
  else
    dd if=/dev/zero of=/swapfile bs=1M count=2048 status=none
  fi
  chmod 0600 /swapfile
  mkswap /swapfile >/dev/null
  swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || printf '/swapfile none swap sw 0 0\n' >>/etc/fstab
  ok "Swap enabled"
}

# ---------------------------------------------------------------------------
# Valkey (Redis-compatible cache; OpenHosting never installs Redis)
# ---------------------------------------------------------------------------

OH_VALKEY_VERSION="${OH_VALKEY_VERSION:-9.2.1}"

configure_valkey_distro() {
  local conf="/etc/valkey/valkey.conf"
  if is_dry_run; then
    log "DRY-RUN: tune ${conf} (bind loopback, appendonly on)"
    return 0
  fi
  [[ -f "$conf" ]] || die "Valkey configuration ${conf} is missing after installation."
  [[ -f "${conf}.openhosting-orig" ]] || cp "$conf" "${conf}.openhosting-orig"
  sed -i -E 's/^#?[[:space:]]*bind .*/bind 127.0.0.1 -::1/' "$conf"
  sed -i -E 's/^#?[[:space:]]*appendonly .*/appendonly yes/' "$conf"
  sed -i -E 's/^#?[[:space:]]*dir .*/dir \/var\/lib\/valkey/' "$conf"
  install -d -m 0750 /var/lib/valkey
  if getent group valkey >/dev/null 2>&1; then
    chown -R valkey:valkey /var/lib/valkey
  fi
}

write_valkey_unit() {
  printf '%s\n' \
    '[Unit]' \
    'Description=Valkey in-memory data store (OpenHosting)' \
    'After=network-online.target' \
    'Wants=network-online.target' \
    '' \
    '[Service]' \
    'Type=notify' \
    'User=valkey' \
    'Group=valkey' \
    'ExecStart=/usr/local/bin/valkey-server /etc/valkey/valkey.conf' \
    'ExecStop=/usr/local/bin/valkey-cli shutdown' \
    'Restart=always' \
    'RestartSec=2' \
    'LimitNOFILE=10032' \
    'RuntimeDirectory=valkey' \
    'RuntimeDirectoryMode=0755' \
    '' \
    '[Install]' \
    'WantedBy=multi-user.target' \
    | write_file /etc/systemd/system/valkey.service 0644
}

install_valkey_from_source() {
  local version="$OH_VALKEY_VERSION"
  local url="https://github.com/valkey-io/valkey/archive/refs/tags/${version}.tar.gz"
  local archive build_dir
  info "Valkey is not packaged for ${OH_OS_ID} ${OH_OS_CODENAME}; building Valkey ${version} from source"
  apt_install build-essential libssl-dev pkg-config
  if is_dry_run; then
    log "DRY-RUN: download and build ${url}"
    return 0
  fi
  getent passwd valkey >/dev/null 2>&1 \
    || useradd --system --home-dir /var/lib/valkey --shell /usr/sbin/nologin valkey
  install -d -o valkey -g valkey -m 0750 /var/lib/valkey
  archive="$(mktemp /tmp/valkey-XXXXXX.tar.gz)"
  build_dir="$(mktemp -d /tmp/valkey-build-XXXXXX)"
  curl -fsSL "$url" -o "$archive"
  if [[ -n "${OH_VALKEY_SHA256:-}" ]]; then
    printf '%s  %s\n' "$OH_VALKEY_SHA256" "$archive" | sha256sum -c -
  else
    warn "OH_VALKEY_SHA256 is not set; the Valkey source archive was not verified."
  fi
  tar -xzf "$archive" -C "$build_dir" --strip-components=1
  make -C "$build_dir" -j"$(nproc)" BUILD_TLS=yes >/dev/null
  make -C "$build_dir" install PREFIX=/usr/local >/dev/null
  rm -rf "$archive" "$build_dir"
  printf '%s\n' \
    'bind 127.0.0.1 -::1' \
    'protected-mode yes' \
    'port 6379' \
    'dir /var/lib/valkey' \
    'appendonly yes' \
    'maxmemory-policy allkeys-lru' \
    'save 900 1' \
    'save 300 10' \
    'save 60 10000' \
    | write_file /etc/valkey/valkey.conf 0640
  write_valkey_unit
  ok "Valkey ${version} built and configured"
}

install_valkey() {
  local source
  source="$(resolve_valkey_source)"
  info "Installing Valkey (source selection: ${source})"
  if [[ "$source" == "distro" ]]; then
    apt_install valkey-server valkey-tools
    configure_valkey_distro
    oh_run systemctl enable valkey-server
    oh_run systemctl restart valkey-server
  else
    install_valkey_from_source
    oh_run systemctl daemon-reload
    oh_run systemctl enable valkey
    oh_run systemctl restart valkey
  fi
  mark_done valkey
}

# ---------------------------------------------------------------------------
# Application runtimes for sites
# ---------------------------------------------------------------------------

OH_NVM_DIR="${OH_NVM_DIR:-/usr/local/nvm}"
OH_NODE_VERSION="${OH_NODE_VERSION:-22}"

install_node_runtime() {
  if [[ ! -d "${OH_NVM_DIR}/.git" ]]; then
    info "Installing nvm and Node.js ${OH_NODE_VERSION} for Node.js sites"
    if is_dry_run; then
      log "DRY-RUN: git clone nvm into ${OH_NVM_DIR} and install Node.js ${OH_NODE_VERSION}"
      return 0
    fi
    git clone --depth 1 https://github.com/nvm-sh/nvm.git "$OH_NVM_DIR"
    # shellcheck disable=SC1091
    . "${OH_NVM_DIR}/nvm.sh"
    nvm install "$OH_NODE_VERSION" >/dev/null
    nvm alias default "$OH_NODE_VERSION" >/dev/null
    printf '%s\n' \
      "export NVM_DIR=\"${OH_NVM_DIR}\"" \
      '[ -s "$NVM_DIR/nvm.sh" ] && . "$NVM_DIR/nvm.sh"' \
      | write_file /etc/profile.d/openhosting-nvm.sh 0644
  else
    ok "nvm is already installed"
  fi
}

install_python_runtime() {
  info "Installing the Python runtime for Python sites"
  apt_install python3 python3-venv python3-dev python3-pip
}

# ---------------------------------------------------------------------------
# Secrets, database bootstrap and panel user
# ---------------------------------------------------------------------------

random_password() {
  local length="${1:-32}"
  openssl rand -base64 64 | tr -dc 'A-Za-z0-9' | cut -c1-"$length"
}

mariadb_root_cnf() { printf '%s/db-root.cnf' "$OH_SECRETS"; }
panel_db_cnf()     { printf '%s/db-panel.cnf' "$OH_SECRETS"; }

panel_db_hosts() { printf '%s\n' "${OH_DB_LOOPBACK_HOSTS[@]}"; }

panel_db_host_list() { local IFS=','; printf '%s\n' "${OH_DB_LOOPBACK_HOSTS[*]}"; }

# Idempotent SQL for every loopback account the panel may connect from:
# 'localhost' for the unix socket, 127.0.0.1 for the TCP connection PDO opens.
# Without the TCP account MariaDB rejects the panel with
# "Host '127.0.0.1' is not allowed to connect" because skip-name-resolve
# stops it from resolving the loopback address to "localhost".
panel_db_account_sql() {
  local user="$1" password="$2" host
  for host in "${OH_DB_LOOPBACK_HOSTS[@]}"; do
    cat <<SQL
CREATE USER IF NOT EXISTS '${user}'@'${host}' IDENTIFIED BY '${password}';
ALTER USER '${user}'@'${host}' IDENTIFIED BY '${password}';
GRANT ALL PRIVILEGES ON \`${user}\`.* TO '${user}'@'${host}';
SQL
  done
}

# Root client for SQL read from stdin: unix_socket authentication on a fresh
# install, the stored root credentials file afterwards. --defaults-file must
# stay the first argument, so it cannot be replaced by a later cli option.
mariadb_root_exec() {
  local root_cnf
  root_cnf="$(mariadb_root_cnf)"
  if [[ -f "$root_cnf" ]]; then
    mariadb --defaults-file="$root_cnf"
  else
    mariadb --protocol=socket -uroot
  fi
}

ensure_panel_db_account() {
  local panel_cnf panel_pw="${1:-}"
  panel_cnf="$(panel_db_cnf)"
  if is_dry_run; then
    log "DRY-RUN: reconcile the panel database account for $(panel_db_host_list)"
    return 0
  fi
  if [[ -z "$panel_pw" ]]; then
    [[ -f "$panel_cnf" ]] || die "Panel database credentials are missing at ${panel_cnf}; re-run the installer."
    panel_pw="$(awk -F= '/^password=/{print $2; exit}' "$panel_cnf")"
  fi
  [[ "$panel_pw" =~ ^[A-Za-z0-9]+$ ]] || die "Refusing to use an unexpected panel database password from ${panel_cnf}."
  panel_db_account_sql openhosting "$panel_pw" | mariadb_root_exec
  ok "Panel database user 'openhosting' is granted for $(panel_db_host_list)"
}

assert_panel_db_connectivity() {
  if is_dry_run; then
    log "DRY-RUN: SELECT 1 as the panel database user over ${OH_DB_HOST}:3306"
    return 0
  fi
  mariadb --defaults-file="$(panel_db_cnf)" --protocol=tcp --host="$OH_DB_HOST" --port=3306 \
      -e 'SELECT 1' >/dev/null \
    || die "The panel database user cannot connect to MariaDB over ${OH_DB_HOST}:3306; check the grants in ${OH_SECRETS}."
}

tune_mariadb() {
  printf '%s\n' \
    '[mysqld]' \
    'bind-address = 127.0.0.1' \
    'skip-name-resolve' \
    'character-set-server = utf8mb4' \
    'collation-server = utf8mb4_unicode_ci' \
    'innodb_file_per_table = 1' \
    'local_infile = 0' \
    'max_connections = 500' \
    | write_file /etc/mysql/mariadb.conf.d/99-openhosting.cnf 0644
}

configure_mariadb() {
  local root_cnf panel_cnf root_pw panel_pw
  root_cnf="$(mariadb_root_cnf)"
  panel_cnf="$(panel_db_cnf)"
  if is_dry_run; then
    log "DRY-RUN: tune MariaDB, create the openhosting database and store credentials in ${OH_SECRETS}"
    return 0
  fi
  install -d -m 0700 "$OH_SECRETS"
  info "Hardening MariaDB and creating the panel database"
  tune_mariadb
  systemctl restart mariadb
  if [[ -f "$root_cnf" && -f "$panel_cnf" ]]; then
    ok "MariaDB credentials already exist in ${OH_SECRETS}"
    # Re-assert the loopback accounts so an installation created before the
    # 127.0.0.1 grant existed is repaired by simply re-running the installer.
    ensure_panel_db_account
    return 0
  fi
  root_pw="$(random_password 40)"
  panel_pw="$(random_password 40)"
  cat <<SQL | mariadb_root_exec
ALTER USER 'root'@'localhost' IDENTIFIED VIA unix_socket OR mysql_native_password USING PASSWORD('${root_pw}');
DROP DATABASE IF EXISTS test;
DELETE FROM mysql.global_priv WHERE User = '';
CREATE DATABASE IF NOT EXISTS \`openhosting\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SQL
  printf '[client]\nuser=root\npassword=%s\n' "$root_pw" | write_file "$root_cnf" 0600
  printf '[client]\nuser=openhosting\npassword=%s\ndatabase=openhosting\n' "$panel_pw" | write_file "$panel_cnf" 0600
  ensure_panel_db_account "$panel_pw"
  ok "MariaDB root and panel credentials written to ${OH_SECRETS}"
}

create_panel_user() {
  local dir
  if getent passwd "$OH_USER" >/dev/null 2>&1; then
    ok "System user ${OH_USER} already exists"
  else
    info "Creating the ${OH_USER} system user"
    oh_run useradd --create-home --home-dir "$OH_HOME" --shell /bin/bash \
      --comment "${OH_NAME} panel" "$OH_USER"
    oh_run usermod --lock "$OH_USER"
  fi
  for dir in "$OH_HOME/htdocs" "$OH_HOME/logs" "$OH_HOME/tmp" "$OH_HOME/backups" \
    "$OH_HOME/.ssh" "$OH_STATE" "$OH_STATE_STAGES" "$OH_LOG_DIR" "$OH_SSL" \
    "$OH_SECRETS" "$OH_APP_DIR/releases" "$OH_APP_DIR/shared"; do
    if is_dry_run; then
      log "DRY-RUN: install -d ${dir}"
    else
      install -d -m 0755 "$dir"
    fi
  done
  if ! is_dry_run; then
    chown -R "${OH_USER}:${OH_USER}" "$OH_HOME" "$OH_APP_DIR"
    chown -R "${OH_USER}:adm" "$OH_LOG_DIR"
    chmod 0750 "$OH_LOG_DIR"
    chmod 0700 "$OH_HOME/.ssh"
    chmod 0700 "$OH_SECRETS"
  fi
  mark_done panel-user
}

# ---------------------------------------------------------------------------
# Panel deployment
# ---------------------------------------------------------------------------

ensure_composer() {
  if command -v composer >/dev/null 2>&1; then
    command -v composer
    return 0
  fi
  if [[ -x /usr/local/bin/composer ]]; then
    printf '/usr/local/bin/composer'
    return 0
  fi
  if is_dry_run; then
    log "DRY-RUN: install composer into /usr/local/bin"
    printf '/usr/local/bin/composer'
    return 0
  fi
  curl -fsSL https://getcomposer.org/installer -o /tmp/openhosting-composer-setup.php
  "php${OH_PHP_CLI}" /tmp/openhosting-composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
  rm -f /tmp/openhosting-composer-setup.php
  printf '/usr/local/bin/composer'
}

composer_install() {
  local dir="$1" composer
  composer="$(ensure_composer)"
  if is_dry_run; then
    log "DRY-RUN: composer install in ${dir}"
    return 0
  fi
  ( cd "$dir" && COMPOSER_ALLOW_SUPERUSER=1 "php${OH_PHP_CLI}" "$composer" install \
      --no-dev --no-interaction --no-progress --optimize-autoloader --classmap-authoritative )
}

fetch_release() {
  local dest="$1" archive url
  if [[ -n "${OPENHOSTING_SRC:-}" ]]; then
    [[ -d "$OPENHOSTING_SRC" ]] || die "OPENHOSTING_SRC=${OPENHOSTING_SRC} is not a directory."
    info "Deploying from the local checkout ${OPENHOSTING_SRC}"
    if is_dry_run; then
      log "DRY-RUN: rsync ${OPENHOSTING_SRC}/ -> ${dest}/"
      return 0
    fi
    rsync -a --delete \
      --exclude '.git' --exclude 'vendor' --exclude 'node_modules' \
      --exclude 'docker' --exclude '.github' --exclude 'tests' \
      --exclude 'docs' --exclude 'plans' \
      "${OPENHOSTING_SRC}/" "${dest}/"
    return 0
  fi
  url="https://github.com/${OPENHOSTING_REPO}/archive/refs/heads/${OPENHOSTING_VERSION}.tar.gz"
  case "$OPENHOSTING_VERSION" in
    v[0-9]*) url="https://github.com/${OPENHOSTING_REPO}/archive/refs/tags/${OPENHOSTING_VERSION}.tar.gz" ;;
  esac
  info "Downloading ${url}"
  if is_dry_run; then
    log "DRY-RUN: download ${url} into ${dest}"
    return 0
  fi
  archive="$(mktemp /tmp/openhosting-XXXXXX.tar.gz)"
  curl -fsSL "$url" -o "$archive"
  if [[ -n "${OPENHOSTING_SHA256:-}" ]]; then
    printf '%s  %s\n' "$OPENHOSTING_SHA256" "$archive" | sha256sum -c -
  else
    warn "OPENHOSTING_SHA256 is not set; the release archive was not verified."
  fi
  tar -xzf "$archive" -C "$dest" --strip-components=1
  rm -f "$archive"
}

# The released bin/ohctl resolves its autoloader relative to itself, so the copy
# that used to land in /usr/local/bin looked for /usr/local/vendor/autoload.php
# and answered "OpenHosting dependencies are missing" on every run. A wrapper
# execs the script inside the current release with the panel PHP binary instead,
# which also means --update takes effect without reinstalling anything.
write_ohctl_wrapper() {
  local name="$1" php_bin
  php_bin="$(command -v "php${OH_PHP_CLI}" 2>/dev/null || true)"
  php_bin="${php_bin:-/usr/bin/php${OH_PHP_CLI}}"
  write_file "${OH_BIN}/${name}" 0755 <<EOF
#!/bin/sh
# Managed by OpenHosting; regenerated by install.sh --update.
# Runs the ${name} shipped in the current release with PHP ${OH_PHP_CLI}.
exec "${php_bin}" "${OH_APP_DIR}/current/bin/${name}" "\$@"
EOF
}

# The panel vhost roots at releases/<ts>/public and falls back to /index.php.
# Without the front controller nginx hands PHP-FPM a SCRIPT_FILENAME that does
# not exist, the pool logs "Primary script unknown" and the browser gets a 404 -
# which is exactly what a release that forgot public/ used to look like.
assert_release_has_front_controller() {
  local release_dir="$1"
  if [[ ! -f "${release_dir}/public/index.php" ]]; then
    die "The release in ${release_dir} has no public/index.php; the panel would answer 404 (Primary script unknown)."
  fi
  if [[ ! -f "${release_dir}/public/assets/panel.css" ]]; then
    warn "The release is missing public/assets/panel.css; the panel will render without styles."
  fi
}

deploy_panel() {
  local release_dir
  release_dir="${OH_APP_DIR}/releases/$(date '+%Y%m%d%H%M%S')"
  step "Deploying ${OH_NAME} ${OPENHOSTING_VERSION}"
  if is_dry_run; then
    log "DRY-RUN: deploy into ${release_dir}, composer install, link ${OH_APP_DIR}/current"
    mark_done panel-code
    return 0
  fi
  install -d -m 0755 "$release_dir"
  fetch_release "$release_dir"
  assert_release_has_front_controller "$release_dir"
  composer_install "$release_dir"
  install -d -m 0775 "$release_dir/var/cache" "$release_dir/var/log" "$release_dir/var/sessions"
  ln -sfn "${OH_APP_DIR}/shared/.env" "$release_dir/.env"
  ln -sfn "$release_dir" "${OH_APP_DIR}/current"
  chown -R "${OH_USER}:${OH_USER}" "$release_dir"
  # Wrappers, not copies: /usr/local/bin/ohctl has to reach the release's vendor/
  # directory, and a stale copy would survive --update.
  if [[ -f "$release_dir/bin/ohctl" ]]; then
    write_ohctl_wrapper ohctl
  else
    warn "bin/ohctl is missing from the release; /usr/local/bin/ohctl was not installed."
  fi
  if [[ -f "$release_dir/bin/ohsite" ]]; then
    write_ohctl_wrapper ohsite
  fi
  # keep only the five most recent releases
  find "${OH_APP_DIR}/releases" -mindepth 1 -maxdepth 1 -type d -printf '%T@ %p\n' \
    | sort -rn | awk 'NR > 5 {print $2}' | xargs -r rm -rf
  mark_done panel-code
}

write_panel_config() {
  local env_file="${OH_APP_DIR}/shared/.env" app_key db_password fqdn
  local panel_db_path="${OH_APP_DIR}/shared/panel.sqlite"
  if [[ -f "$env_file" ]]; then
    ok "Panel configuration already present at ${env_file}"
    return 0
  fi
  if is_dry_run; then
    log "DRY-RUN: write ${env_file} (panel metadata: ${OH_PANEL_DB_ENGINE})"
    return 0
  fi
  if [[ "$OH_PANEL_DB_ENGINE" == "sqlite" ]]; then
    install -d -m 0775 "${OH_APP_DIR}/shared"
    [[ -f "$panel_db_path" ]] || : >"$panel_db_path"
    chown "${OH_USER}:${OH_USER}" "$panel_db_path"
    chmod 0600 "$panel_db_path"
  fi
  app_key="$(random_password 48)"
  db_password="$(awk -F= '/^password=/{print $2; exit}' "$(panel_db_cnf)")"
  [[ -n "$db_password" ]] || die "Unable to read the panel database password from $(panel_db_cnf)."
  fqdn="$(hostname -f 2>/dev/null || hostname)"
  cat <<EOF | write_file "$env_file" 0640
APP_NAME=OpenHosting
APP_ENV=production
APP_KEY=${app_key}
APP_URL=https://${fqdn}:${OH_PANEL_PORT}
APP_TIMEZONE=UTC

DB_ENGINE=${DB_ENGINE}
DB_HOST=${OH_DB_HOST}
DB_PORT=3306
DB_DATABASE=openhosting
DB_USERNAME=openhosting
DB_PASSWORD=${db_password}

PANEL_DB_ENGINE=${OH_PANEL_DB_ENGINE}
PANEL_DB_PATH=${panel_db_path}

VALKEY_HOST=127.0.0.1
VALKEY_PORT=6379

OPENHOSTING_LOG_DIR=${OH_LOG_DIR}
OPENHOSTING_STATE_DIR=${OH_STATE}
OPENHOSTING_PANEL_PORT=${OH_PANEL_PORT}
EOF
  chown "root:${OH_USER}" "$env_file"
  ok "Panel configuration written to ${env_file}"
}

run_migrations() {
  local current="${OH_APP_DIR}/current"
  step "Applying database migrations"
  if [[ ! -f "${current}/bin/ohctl" ]]; then
    warn "bin/ohctl is missing; skipping migrations."
    return 0
  fi
  if is_dry_run; then
    log "DRY-RUN: php${OH_PHP_CLI} ${current}/bin/ohctl db:migrate --force"
    return 0
  fi
  assert_panel_db_connectivity
  oh_run runuser -u "$OH_USER" -- "php${OH_PHP_CLI}" "${current}/bin/ohctl" db:migrate --force
}

# ---------------------------------------------------------------------------
# PHP-FPM pool, TLS and nginx
# ---------------------------------------------------------------------------

# The panel pool hands its socket to the account nginx workers run as, because
# nginx connects to it as that account. It is not always www-data: the Debian
# and Ubuntu packages run as www-data, while the nginx.org mainline package -
# what the installer switches to whenever the distribution nginx lacks
# --with-http_v3_module (Ubuntu 22.04/24.04, Debian 12) - is built with
# --user=nginx --group=nginx and ships "user nginx;" in /etc/nginx/nginx.conf.
# Hard-coding www-data left the socket unreadable for nginx, so every panel
# request answered "502 ... connect() to unix:/run/php/openhosting.sock failed
# (13: Permission denied)" while nginx, systemctl and the pool log were clean.
nginx_build_flag() {
  # --user= / --group= the binary was compiled with; "nginx -V" prints to stderr.
  nginx -V 2>&1 | tr ' ' '\n' | sed -n "s/^--$1=//p" | head -n 1 || true
}

# Prints "<user> <group>" for the account nginx worker processes run as.
nginx_worker_account() {
  local conf="${1:-/etc/nginx/nginx.conf}" user="" group="" directive=""
  if [[ -r "$conf" ]]; then
    directive="$(awk '$1 == "user" { sub(/;$/, "", $2); sub(/;$/, "", $3); print $2, $3; exit }' "$conf")"
  fi
  read -r user group <<<"$directive"
  user="${user:-$(nginx_build_flag user)}"
  group="${group:-$(nginx_build_flag group)}"
  # PHP-FPM cannot chown its socket to an account this host does not have.
  if ! id -u "$user" >/dev/null 2>&1; then
    if id -u nginx >/dev/null 2>&1; then
      user="nginx"
    else
      user="www-data"
    fi
  fi
  if ! getent group "$group" >/dev/null 2>&1; then
    group="$(id -gn "$user" 2>/dev/null || printf '%s' "$user")"
  fi
  printf '%s %s\n' "$user" "$group"
}

configure_panel_fpm() {
  local pool_dir="/etc/php/${OH_PHP_CLI}/fpm/pool.d"
  local sessions="${OH_APP_DIR}/shared/sessions" worker_user worker_group
  step "Configuring the panel PHP-FPM pool (PHP ${OH_PHP_CLI})"
  read -r worker_user worker_group <<<"$(nginx_worker_account)"
  if is_dry_run; then
    log "DRY-RUN: write ${pool_dir}/openhosting.conf (socket ${worker_user}:${worker_group} 0660)"
    log "DRY-RUN: write /etc/systemd/system/php${OH_PHP_CLI}-fpm.service.d/openhosting.conf (ProtectSystem=no)"
    return 0
  fi
  [[ -d "$pool_dir" ]] || die "PHP-FPM pool directory ${pool_dir} is missing; PHP ${OH_PHP_CLI} FPM was not installed."
  install -d -m 0755 "$sessions" /run/php
  chown -R "${OH_USER}:${OH_USER}" "$sessions"
  printf '%s\n' \
    '[openhosting]' \
    "user = ${OH_USER}" \
    "group = ${OH_USER}" \
    'listen = /run/php/openhosting.sock' \
    "listen.owner = ${worker_user}" \
    "listen.group = ${worker_group}" \
    'listen.mode = 0660' \
    'pm = dynamic' \
    'pm.max_children = 12' \
    'pm.start_servers = 2' \
    'pm.min_spare_servers = 1' \
    'pm.max_spare_servers = 4' \
    'pm.max_requests = 500' \
    "chdir = ${OH_APP_DIR}/current" \
    'catch_workers_output = yes' \
    'decorate_workers_output = no' \
    "php_admin_value[error_log] = ${OH_LOG_DIR}/panel-php-error.log" \
    'php_admin_flag[log_errors] = on' \
    'php_admin_value[upload_max_filesize] = 512M' \
    'php_admin_value[post_max_size] = 512M' \
    'php_admin_value[max_execution_time] = 300' \
    'php_admin_value[memory_limit] = 512M' \
    "php_admin_value[session.save_path] = ${sessions}" \
    'php_admin_value[date.timezone] = UTC' \
    'php_admin_value[expose_php] = Off' \
    "php_admin_value[open_basedir] = ${OH_APP_DIR}:${OH_HOME}:/tmp:/usr/share/php" \
    | write_file "${pool_dir}/openhosting.conf" 0644
  # Sury's php-fpm unit ships ProtectSystem=full, which mounts /etc read-only
  # inside the service's mount namespace. The panel deliberately reaches root
  # through sudo ohctl, and that child inherits the namespace: useradd, nginx
  # vhost writes and php-fpm pool writes all fail with EROFS ("useradd: cannot
  # lock /etc/passwd") even though the panel is allowed to run them. The panel
  # holds root capability by design, so the sandbox cannot apply to it; site
  # pools still run as unprivileged users and file permissions remain enforced.
  install -d -m 0755 "/etc/systemd/system/php${OH_PHP_CLI}-fpm.service.d"
  printf '%s\n' \
    '[Service]' \
    '# Managed by OpenHosting: the panel runs in this FPM service and needs' \
    '# sudo ohctl to write /etc (users, nginx vhosts, PHP-FPM pools).' \
    'ProtectSystem=no' \
    | write_file "/etc/systemd/system/php${OH_PHP_CLI}-fpm.service.d/openhosting.conf" 0644
  oh_run systemctl daemon-reload
  oh_run systemctl enable "php${OH_PHP_CLI}-fpm"
  oh_run systemctl restart "php${OH_PHP_CLI}-fpm"
  # A wrong owner is invisible to "nginx -t", to systemctl and to the pool log;
  # it only surfaces as a 502 in the browser. Prove the socket works right here.
  assert_panel_socket_access "$worker_user"
  mark_done panel-fpm
}

ensure_panel_certificate() {
  local fqdn
  # Directories the dashboard-domain command depends on: the per-domain
  # certificates nginx loads and the HTTP-01 webroot that certbot writes to.
  if ! is_dry_run; then
    install -d -m 0700 "${OH_SSL}/sites"
    install -d -m 0755 "${OH_ACME_WEBROOT}/.well-known/acme-challenge"
  fi
  if [[ -f "${OH_SSL}/panel.crt" && -f "${OH_SSL}/panel.key" ]]; then
    ok "Panel TLS certificate already present"
    return 0
  fi
  fqdn="$(hostname -f 2>/dev/null || hostname)"
  info "Generating a self-signed TLS certificate for ${fqdn} (replace it with Let's Encrypt from the panel)"
  if is_dry_run; then
    log "DRY-RUN: openssl self-signed certificate in ${OH_SSL}"
    return 0
  fi
  install -d -m 0700 "$OH_SSL"
  openssl req -x509 -nodes -newkey rsa:4096 -days 3650 -sha256 \
    -subj "/CN=${fqdn}/O=${OH_NAME}" \
    -keyout "${OH_SSL}/panel.key" -out "${OH_SSL}/panel.crt" >/dev/null 2>&1
  chmod 0600 "${OH_SSL}/panel.key"
  chmod 0644 "${OH_SSL}/panel.crt"
  mark_done panel-tls
}

write_nginx_globals() {
  printf '%s\n' \
    '# Managed by OpenHosting: global TLS settings and the HTTP/3 catch-all server.' \
    'ssl_protocols TLSv1.2 TLSv1.3;' \
    'ssl_prefer_server_ciphers off;' \
    'ssl_session_cache shared:OpenHostingSSL:10m;' \
    'ssl_session_timeout 1d;' \
    'ssl_session_tickets off;' \
    '' \
    'map $http_upgrade $connection_upgrade {' \
    "    default upgrade;" \
    "    ''      close;" \
    '}' \
    '' \
    '# The only server allowed to use quic reuseport: vhosts must not repeat it.' \
    'server {' \
    '    listen 80 default_server;' \
    '    listen [::]:80 default_server;' \
    '    listen 443 ssl default_server;' \
    '    listen [::]:443 ssl default_server;' \
    '    listen 443 quic default_server reuseport;' \
    '    listen [::]:443 quic default_server reuseport;' \
    '    http2 on;' \
    '    http3 on;' \
    '    server_name _;' \
    "    ssl_certificate ${OH_SSL}/panel.crt;" \
    "    ssl_certificate_key ${OH_SSL}/panel.key;" \
    "    add_header alt-svc 'h3=\":443\"; ma=86400' always;" \
    '    return 444;' \
    '}' \
    | write_file /etc/nginx/conf.d/00-openhosting-globals.conf 0644
}

write_panel_vhost() {
  printf '%s\n' \
    '# Managed by OpenHosting: the panel itself.' \
    'server {' \
    "    listen ${OH_PANEL_PORT} ssl;" \
    "    listen [::]:${OH_PANEL_PORT} ssl;" \
    '    http2 on;' \
    '    server_name _;' \
    "    root ${OH_APP_DIR}/current/public;" \
    '    index index.php;' \
    "    ssl_certificate ${OH_SSL}/panel.crt;" \
    "    ssl_certificate_key ${OH_SSL}/panel.key;" \
    "    access_log ${OH_LOG_DIR}/panel-access.log;" \
    "    error_log ${OH_LOG_DIR}/panel-error.log warn;" \
    '    client_max_body_size 512m;' \
    '    add_header X-Frame-Options DENY always;' \
    '    add_header X-Content-Type-Options nosniff always;' \
    '    add_header Referrer-Policy same-origin always;' \
    "    add_header Content-Security-Policy \"default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'\" always;" \
    '' \
    '    location / {' \
    '        try_files $uri $uri/ /index.php?$query_string;' \
    '    }' \
    '' \
    '    location ~ \.php$ {' \
    '        include fastcgi_params;' \
    '        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;' \
    '        fastcgi_param HTTPS on;' \
    '        fastcgi_param HTTP_PROXY "";' \
    '        fastcgi_pass unix:/run/php/openhosting.sock;' \
    '        fastcgi_read_timeout 300;' \
    '    }' \
    '' \
    '    location ~ /\.(?!well-known) {' \
    '        deny all;' \
    '    }' \
    '' \
    '    location = /favicon.ico {' \
    '        log_not_found off;' \
    '        access_log off;' \
    '    }' \
    '}' \
    | write_file /etc/nginx/sites-available/openhosting.conf 0644
}

# nginx.org packages ship /etc/nginx/nginx.conf with only
# "include /etc/nginx/conf.d/*.conf"; the Debian and Ubuntu packages add
# "include /etc/nginx/sites-enabled/*" (and include conf.d as well). A vhost
# written to a directory nginx never includes passes "nginx -t" - the file is
# valid - and then serves nothing, which is how a host ended up with a healthy
# nginx and no listener on the panel port.
nginx_conf_includes_sites_enabled() {
  local conf="${1:-/etc/nginx/nginx.conf}"
  [[ -r "$conf" ]] || return 1
  grep -Eq '^[[:space:]]*include[[:space:]]+[^;]*sites-enabled/' "$conf"
}

# The directory the installed nginx actually reads. conf.d is the safe answer
# when the configuration cannot be read: every supported packaging includes it.
nginx_enabled_dir() {
  if nginx_conf_includes_sites_enabled "${1:-}"; then
    printf '/etc/nginx/sites-enabled\n'
  else
    printf '/etc/nginx/conf.d\n'
  fi
}

configure_nginx() {
  local enabled_dir stale_dir loaded
  step "Configuring nginx (HTTP/3 enabled)"
  if is_dry_run; then
    log "DRY-RUN: write nginx globals and the panel vhost, link it into the directory nginx includes, then nginx -t and reload"
    return 0
  fi
  write_nginx_globals
  write_panel_vhost
  enabled_dir="$(nginx_enabled_dir)"
  if [[ "$enabled_dir" == "/etc/nginx/sites-enabled" ]]; then
    stale_dir="/etc/nginx/conf.d/00-openhosting.conf"
  else
    stale_dir="/etc/nginx/sites-enabled/00-openhosting.conf"
  fi
  install -d -m 0755 "$enabled_dir"
  # A previous install, or a switch between the distribution and the nginx.org
  # package, can leave the vhost in the directory this nginx does not read.
  rm -f "$stale_dir"
  ln -sfn /etc/nginx/sites-available/openhosting.conf "${enabled_dir}/00-openhosting.conf"
  if [[ -L /etc/nginx/sites-enabled/default ]]; then
    info "Disabling the distribution default site (it owns default_server on port 80)"
    rm -f /etc/nginx/sites-enabled/default
  fi
  nginx -t
  oh_run systemctl enable nginx
  reload_or_start nginx
  # "nginx -t" only proves the syntax; this proves the vhost is loaded. Without
  # it the install finished with no listener on the panel port and the failure
  # only showed up at the very end, pointing at an empty log file.
  loaded="$(nginx -T 2>/dev/null || true)"
  if ! grep -qF "listen ${OH_PANEL_PORT} ssl;" <<<"$loaded"; then
    die "nginx reloaded without a listener on ${OH_PANEL_PORT}: ${enabled_dir}/00-openhosting.conf is not part of the configuration nginx loaded. Check that /etc/nginx/nginx.conf includes ${enabled_dir}/*.conf."
  fi
  ok "Panel vhost loaded by nginx (${enabled_dir}/00-openhosting.conf, port ${OH_PANEL_PORT})"
  mark_done nginx-config
}

# ---------------------------------------------------------------------------
# Privilege separation, firewall and cron
# ---------------------------------------------------------------------------

configure_sudoers() {
  local file="/etc/sudoers.d/openhosting"
  step "Configuring the sudoers allowlist"
  if is_dry_run; then
    log "DRY-RUN: write ${file} (openhosting may run ${OH_BIN}/ohctl as root)"
    return 0
  fi
  printf '%s\n' \
    '# Managed by OpenHosting: the panel may only invoke the OpenHosting CLI.' \
    "Cmnd_Alias OPENHOSTING_CTL = ${OH_BIN}/ohctl" \
    'Defaults:openhosting !requiretty' \
    'openhosting ALL=(root) NOPASSWD: OPENHOSTING_CTL' \
    | write_file "$file" 0440
  chown root:root "$file"
  visudo -cf "$file" >/dev/null || die "Generated ${file} is not a valid sudoers file."
  ok "sudoers allowlist validated"
}

sshd_port() {
  local port
  port="$(sshd -T 2>/dev/null | awk '$1 == "port" {print $2; exit}' || true)"
  printf '%s\n' "${port:-22}"
}

configure_firewall() {
  local ssh_port
  step "Configuring the firewall (UFW)"
  if is_dry_run; then
    log "DRY-RUN: allow ssh, 80/tcp, 443/tcp, 443/udp and ${OH_PANEL_PORT}/tcp, then enable UFW"
    return 0
  fi
  ssh_port="$(sshd_port)"
  ufw allow "${ssh_port}/tcp" >/dev/null
  ufw allow 80/tcp >/dev/null
  ufw allow 443/tcp >/dev/null
  ufw allow 443/udp >/dev/null
  ufw allow "${OH_PANEL_PORT}/tcp" >/dev/null
  ufw --force enable >/dev/null
  ok "UFW enabled (ssh/${ssh_port}, 80, 443, 443/udp, ${OH_PANEL_PORT})"
}

# fail2ban 1.0.x ships "allowipv6" only as a comment in fail2ban.conf, so the
# daemon logs "allowipv6 not defined in Definition" on every start and on every
# "fail2ban-client -t". fail2ban.local is the documented override file and is
# never touched by a package upgrade, unlike fail2ban.conf.
write_fail2ban_local() {
  printf '%s\n' \
    '# Managed by OpenHosting: global fail2ban settings.' \
    '# "allowipv6" is only a comment in the shipped fail2ban.conf, which is why' \
    '# the daemon warns that it is "not defined in Definition". Defining it here' \
    '# makes the IPv6 policy explicit instead of leaving it to the internal' \
    '# default ("auto": ban IPv6 only when IPv6 is available).' \
    '[DEFAULT]' \
    'allowipv6 = auto' \
    | write_file /etc/fail2ban/fail2ban.local 0644
}

# The dashboard is a single application served from two vhosts - the panel port
# and the optional custom domain - and both write the same nginx access log. The
# panel source is not part of this repository, so the filter deliberately does
# not match a route: a POST that ends in 401 is a rejected login, 403 a rejected
# authorisation and 429 the panel's own rate limiter. GET/HEAD scans and asset
# probes are never counted.
write_fail2ban_panel_filter() {
  printf '%s\n' \
    '# Managed by OpenHosting: brute force against the dashboard.' \
    '[Definition]' \
    'failregex = ^<HOST> - \S+ \[[^\]]*\] "POST [^"]* HTTP/[0-9.]+" (?:401|403|429) ' \
    'ignoreregex =' \
    | write_file /etc/fail2ban/filter.d/openhosting-panel.conf 0644
}

# The dashboard listens on its own port and, after `ohctl panel:domain:set`, on
# 443 as well; 80 carries the ACME challenge and the redirect to it.
panel_jail_ports() {
  printf '%s\n' 80 443 "$OH_PANEL_PORT" | awk '!seen[$0]++' | paste -sd, -
}

# A jail whose logpath does not exist aborts the whole daemon on start, so the
# file the panel vhost writes must exist before fail2ban is restarted.
ensure_panel_access_log() {
  local file="${OH_LOG_DIR}/panel-access.log"
  install -d -m 0750 "$OH_LOG_DIR"
  [[ -f "$file" ]] || : >"$file"
  chmod 0640 "$file"
  # adm is the group Debian and Ubuntu use for readable system logs; nginx
  # writes the file as root, the group only matters for operators.
  chown root:adm "$file" 2>/dev/null || true
}

write_fail2ban_jail() {
  local ssh_port
  ssh_port="$(sshd_port)"
  printf '%s\n' \
    '# Managed by OpenHosting: protects the host from SSH and dashboard brute force.' \
    '# The journald backend is set explicitly on purpose. fail2ban only' \
    '# Recommends python3-pyinotify (dropped by --no-install-recommends), so' \
    '# "backend = auto" would fall back to polling /var/log/auth.log, which this' \
    '# installation never writes (no rsyslog) - the jail would be skipped while' \
    '# the host still looks protected.' \
    '[DEFAULT]' \
    'backend = systemd' \
    'bantime = 1h' \
    'findtime = 10m' \
    'maxretry = 5' \
    'bantime.increment = true' \
    'ignoreip = 127.0.0.1/8 ::1' \
    '' \
    '# journalmatch stays at the filter default: its "+" is an OR, so' \
    '# _COMM=sshd also matches hosts where the unit is called ssh.service.' \
    '[sshd]' \
    'enabled = true' \
    "port = ${ssh_port}" \
    '' \
    '# The dashboard jail reads an nginx access log, not the journal, so it must' \
    '# override the journald backend from [DEFAULT].' \
    '[openhosting-panel]' \
    'enabled = true' \
    'backend = auto' \
    'filter = openhosting-panel' \
    "logpath = ${OH_LOG_DIR}/panel-access.log" \
    "port = $(panel_jail_ports)" \
    'maxretry = 10' \
    'findtime = 10m' \
    | write_file /etc/fail2ban/jail.local 0644
}

# The distribution default ban action needs a firewall tool, and fail2ban only
# Recommends one. Without it the jail cannot start and the daemon shuts down
# right after the restart, which used to look like a successful install.
fail2ban_banaction() {
  local conf="${1:-/etc/fail2ban/jail.conf}"
  [[ -r "$conf" ]] || return 0
  sed -n 's/^[[:space:]]*banaction[[:space:]]*=[[:space:]]*//p' "$conf" | head -n 1
}

fail2ban_ban_tool() {
  local action
  action="$(fail2ban_banaction "${1:-}")"
  case "$action" in
    *nftables*) printf 'nft\n' ;;
    '')         printf '\n' ;;
    *)          printf 'iptables\n' ;;
  esac
}

assert_fail2ban_banaction() {
  local action tool
  action="$(fail2ban_banaction)"
  tool="$(fail2ban_ban_tool)"
  if [[ -z "$tool" ]]; then
    info "fail2ban names no default ban action in /etc/fail2ban/jail.conf; skipping the firewall tool check"
    return 0
  fi
  if ! command -v "$tool" >/dev/null 2>&1; then
    die "fail2ban's default ban action '${action}' needs ${tool}, which is not installed; install it (apt-get install -y ${tool}) or no jail can ban."
  fi
  ok "fail2ban bans with ${tool} (default ban action '${action}')"
}

# fail2ban shuts itself down when a jail cannot be loaded (unreadable logpath,
# missing ban tool). Ubuntu ships only a SysV script for it, so
# "systemctl is-active fail2ban" reports "active" even then: ask the daemon.
wait_for_fail2ban() {
  # 20 attempts x 0.5s: socket activation plus jail loading on a small VM.
  for _ in {1..20}; do
    if fail2ban-client ping >/dev/null 2>&1; then
      return 0
    fi
    sleep 0.5
  done
  return 1
}

log_fail2ban_failure() {
  local line
  log "---- systemctl status fail2ban ----"
  while IFS= read -r line; do
    log "  ${line}"
  done < <(systemctl --no-pager --full status fail2ban 2>&1 | tail -n 20 || true)
  log "---- journalctl -u fail2ban ----"
  log_unit_failure fail2ban
  if [[ -r /var/log/fail2ban.log ]]; then
    log "---- /var/log/fail2ban.log ----"
    while IFS= read -r line; do
      log "  ${line}"
    done < <(tail -n 40 /var/log/fail2ban.log || true)
  fi
}

die_fail2ban() {
  error "$*"
  log_fail2ban_failure
  exit 1
}

configure_fail2ban() {
  local jail
  step "Configuring fail2ban (sshd and dashboard jails)"
  if is_dry_run; then
    log "DRY-RUN: write /etc/fail2ban/fail2ban.local, filter.d/openhosting-panel.conf and jail.local, create ${OH_LOG_DIR}/panel-access.log, run fail2ban-client -t, restart fail2ban, then check 'fail2ban-client status sshd' and 'fail2ban-client status openhosting-panel'"
    return 0
  fi
  ensure_panel_access_log
  write_fail2ban_local
  write_fail2ban_panel_filter
  write_fail2ban_jail
  fail2ban-client -t >/dev/null \
    || die "The generated fail2ban configuration is not valid; see /etc/fail2ban/jail.local, /etc/fail2ban/fail2ban.local and ${OH_LOG_FILE}."
  assert_fail2ban_banaction
  oh_run systemctl enable fail2ban
  oh_run systemctl restart fail2ban
  wait_for_fail2ban || die_fail2ban "fail2ban does not answer 'fail2ban-client ping' after the restart."
  for jail in sshd openhosting-panel; do
    fail2ban-client status "$jail" >/dev/null 2>&1 \
      || die_fail2ban "fail2ban is running but the '${jail}' jail is not active."
  done
  ok "fail2ban protects sshd (journald) and the dashboard (port $(panel_jail_ports), 10 failures in 10m)"
  mark_done fail2ban
}

# The dashboard jail reads panel-access.log, so that file must not grow without
# bound. nginx reopens its logs on SIGUSR1, which is what logrotate's default
# "create" mode needs. copytruncate is deliberately not used: nginx keeps
# writing at the old offset and would leave a NUL-padded hole for fail2ban.
configure_logrotate() {
  step "Configuring log rotation for the panel logs"
  if is_dry_run; then
    log "DRY-RUN: write /etc/logrotate.d/openhosting for ${OH_LOG_DIR}/panel-access.log and ${OH_LOG_DIR}/panel-error.log"
    return 0
  fi
  printf '%s\n' \
    '# Managed by OpenHosting: rotation for the panel logs fail2ban and support read.' \
    "${OH_LOG_DIR}/panel-access.log ${OH_LOG_DIR}/panel-error.log {" \
    '    weekly' \
    '    rotate 8' \
    '    missingok' \
    '    notifempty' \
    '    compress' \
    '    delaycompress' \
    '    sharedscripts' \
    '    postrotate' \
    '        [ -s /run/nginx.pid ] && kill -USR1 "$(cat /run/nginx.pid)" || true' \
    '    endscript' \
    '}' \
    | write_file /etc/logrotate.d/openhosting 0644
  ok "Panel logs rotate weekly (8 weeks kept)"
  mark_done logrotate
}

configure_cron() {
  step "Installing cron jobs"
  if is_dry_run; then
    log "DRY-RUN: write /etc/cron.d/openhosting"
    return 0
  fi
  printf '%s\n' \
    'SHELL=/bin/bash' \
    'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin' \
    'MAILTO=""' \
    "15 3 * * * root ${OH_BIN}/ohctl db:backup --all >> ${OH_LOG_DIR}/db-backup.log 2>&1" \
    "30 4 * * * root ${OH_BIN}/ohctl backup:run --scheduled >> ${OH_LOG_DIR}/backup.log 2>&1" \
    | write_file /etc/cron.d/openhosting 0644
  ok "Nightly database dumps scheduled for 03:15"
}

# ---------------------------------------------------------------------------
# Verification and reporting
# ---------------------------------------------------------------------------

assert_time_sync() {
  local leap
  if ! command -v chronyc >/dev/null 2>&1; then
    warn "chronyc is missing; clock synchronisation could not be verified."
    return 0
  fi
  leap="$(chronyc tracking 2>/dev/null \
    | sed -n 's/^Leap status[[:space:]]*:[[:space:]]*//p' \
    | head -n 1 || true)"
  if [[ "$leap" == "Normal" ]]; then
    ok "System clock is synchronised (chrony)"
  else
    warn "chrony reports leap status '${leap:-unknown}'; the panel, TLS and cron need a correct clock. Check 'chronyc tracking'."
  fi
}

panel_http_code() {
  curl -sk -o /dev/null -w '%{http_code}' --max-time 5 \
    "https://127.0.0.1:${OH_PANEL_PORT}/" 2>/dev/null || true
}

# The panel vhost roots at releases/<ts>/public and falls back to /index.php.
# A release without that file makes nginx hand PHP-FPM a SCRIPT_FILENAME that
# does not exist: the pool logs "Primary script unknown" and every panel URL is
# a 404. Check the deployed tree before blaming nginx or the pool.
assert_panel_front_controller() {
  local current="${OH_APP_DIR}/current" index="${OH_APP_DIR}/current/public/index.php"
  [[ -f "$index" ]] \
    || die "The panel front controller is missing at ${index}; nginx would answer 404 (Primary script unknown). Redeploy a release that ships public/index.php."
  grep -q 'OpenHosting\\Panel\\FrontController' "$index" \
    || die "${index} does not bootstrap OpenHosting\\Panel\\FrontController."
  [[ -f "${current}/resources/views/layout.html.twig" ]] \
    || die "${current}/resources/views is missing; the panel cannot render a page."
}

# /health is the cheapest proof that a request reached the panel router and not
# just nginx, and that the release can talk to MariaDB.
assert_panel_health() {
  local body
  body="$(curl -sk --max-time 10 "https://127.0.0.1:${OH_PANEL_PORT}/health" 2>/dev/null || true)"
  grep -q '"status":"ok"' <<<"$body" \
    || die "Panel /health did not report status=ok (response: ${body:-<empty>}); see ${OH_LOG_DIR}/panel-error.log."
  if ! grep -q '"database":"ok"' <<<"$body"; then
    warn "Panel /health cannot reach MariaDB; check /opt/openhosting/shared/.env and the panel database grants."
  fi
  ok "Panel /health reports status=ok"
}

# Follows the redirect a fresh install makes (/login -> /setup while no account
# exists), so the same probe works before and after the administrator is
# created - and it proves the Twig views shipped with the release.
assert_panel_login_form() {
  local body code
  body="$(mktemp)"
  code="$(curl -skL -o "$body" -w '%{http_code}' --max-time 10 \
    "https://127.0.0.1:${OH_PANEL_PORT}/login" 2>/dev/null || true)"
  if [[ "$code" == "200" ]] && grep -q 'name="password"' "$body"; then
    rm -f "$body"
    ok "Panel /login renders the sign-in form"
    return 0
  fi
  rm -f "$body"
  die "Panel /login answered HTTP ${code:-000} without a password field; see ${OH_LOG_DIR}/panel-error.log."
}

# Facts that explain a 502 on the panel port: who owns the pool socket and
# which account nginx runs its workers as. Both are local, so the installer can
# report them instead of leaving the operator with "Bad Gateway" and a clean log.
describe_panel_socket() {
  local socket="/run/php/openhosting.sock" user group line
  read -r user group <<<"$(nginx_worker_account)"
  log "---- panel PHP-FPM socket ----"
  while IFS= read -r line; do
    log "  ${line}"
  done < <(ls -ld /run/php "$socket" 2>&1 || true)
  log "  nginx workers run as ${user}:${group}"
  if [[ ! -S "$socket" ]]; then
    log "  ${socket} is missing: php${OH_PHP_CLI}-fpm is not listening (journalctl -u php${OH_PHP_CLI}-fpm -n 50)"
    return 0
  fi
  # Connect(2) on a unix socket needs write permission on the inode and search
  # permission on /run/php; "test -w" as that account checks exactly that.
  if runuser -u "$user" -- test -w "$socket" 2>/dev/null; then
    log "  ${user} can write to ${socket}"
  else
    log "  ${user} cannot write to ${socket}: listen.owner/listen.group in /etc/php/${OH_PHP_CLI}/fpm/pool.d/openhosting.conf must name ${user}:${group}"
  fi
}

# Waits for the panel pool socket and proves the account nginx workers run as
# can use it. The socket is created by PHP-FPM a moment after "systemctl
# restart" returns, hence the wait; a mismatch between the socket owner and the
# nginx worker account is fatal because every panel request would answer 502.
assert_panel_socket_access() {
  local user="$1" socket="/run/php/openhosting.sock" exists=0
  if is_dry_run; then
    log "DRY-RUN: wait for ${socket} and check that ${user} can use it"
    return 0
  fi
  for _ in {1..20}; do
    if [[ -S "$socket" ]]; then
      exists=1
      if runuser -u "$user" -- test -w "$socket" 2>/dev/null; then
        ok "Panel socket ${socket} is usable by ${user}"
        return 0
      fi
    fi
    sleep 0.5
  done
  describe_panel_socket
  if ((exists)); then
    die "php${OH_PHP_CLI}-fpm created ${socket} but ${user} cannot use it; check listen.owner/listen.group in /etc/php/${OH_PHP_CLI}/fpm/pool.d/openhosting.conf."
  fi
  die "php${OH_PHP_CLI}-fpm did not create ${socket}; see journalctl -u php${OH_PHP_CLI}-fpm -n 100."
}

# "not reachable, check panel-error.log" pointed at a file that stays empty when
# the vhost is never included (nginx never opens its error_log) or when nothing
# was ever bound. Show what nginx actually listens on and which vhosts it loaded.
describe_panel_endpoint() {
  local line enabled_dir loaded
  enabled_dir="$(nginx_enabled_dir)"
  log "---- sockets listening on ${OH_PANEL_PORT} ----"
  while IFS= read -r line; do
    log "  ${line}"
  done < <(ss -ltn "sport = :${OH_PANEL_PORT}" 2>/dev/null || true)
  loaded="$(nginx -T 2>/dev/null || true)"
  log "---- nginx -T, listeners on ${OH_PANEL_PORT} ----"
  if grep -qF "listen ${OH_PANEL_PORT}" <<<"$loaded"; then
    while IFS= read -r line; do
      log "  ${line}"
    done < <(grep -nF "listen ${OH_PANEL_PORT}" <<<"$loaded")
  else
    log "  none: the panel vhost is not part of the configuration nginx loaded (enabled directory: ${enabled_dir})"
  fi
  describe_panel_socket
  if [[ -r "${OH_LOG_DIR}/panel-error.log" ]]; then
    log "---- ${OH_LOG_DIR}/panel-error.log ----"
    while IFS= read -r line; do
      log "  ${line}"
    done < <(tail -n 20 "${OH_LOG_DIR}/panel-error.log" || true)
  fi
}

verify_installation() {
  local code
  step "Verifying the installation"
  if is_dry_run; then
    log "DRY-RUN: nginx -t, MariaDB connectivity, panel HTTPS response, chronyc tracking"
    return 0
  fi
  nginx -t
  mariadb --defaults-file="$(mariadb_root_cnf)" -e 'SELECT 1' >/dev/null
  assert_panel_db_connectivity
  systemctl is-active --quiet nginx || die "nginx is not running; see journalctl -u nginx"
  systemctl is-active --quiet mariadb || die "MariaDB is not running; see journalctl -u mariadb"
  systemctl is-active --quiet "php${OH_PHP_CLI}-fpm" || die "PHP-FPM ${OH_PHP_CLI} is not running"
  assert_panel_front_controller
  # A reload is asynchronous: give nginx a moment to accept connections before
  # declaring the panel unreachable.
  code=""
  for _ in {1..10}; do
    code="$(panel_http_code)"
    if [[ -n "$code" && "$code" != "000" ]]; then
      break
    fi
    sleep 1
  done
  case "$code" in
    000|'')
      describe_panel_endpoint
      die "The panel did not answer on https://127.0.0.1:${OH_PANEL_PORT}/; see the diagnostics above."
      ;;
    200|302|303) ok "Panel responded with HTTP ${code}" ;;
    502|503|504)
      # A gateway error is nginx answering without PHP: the pool socket, not the
      # vhost, is the usual culprit.
      describe_panel_socket
      warn "Panel responded with HTTP ${code}; see the socket diagnostics above and ${OH_LOG_DIR}/panel-error.log"
      ;;
    *) warn "Panel responded with HTTP ${code}; check ${OH_LOG_DIR}/panel-error.log" ;;
  esac
  assert_panel_health
  assert_panel_login_form
  if nginx_has_http3; then
    ok "nginx $(nginx_version) supports HTTP/3 (QUIC on 443/udp)"
  else
    warn "nginx does not support HTTP/3; switch to nginx.org, then run 'ohctl site:update:php --domain=<domain> --http3' for each site"
  fi
  assert_time_sync
  mark_done verified
}

print_summary() {
  local fqdn url panel_engine
  fqdn="$(hostname -f 2>/dev/null || hostname)"
  url="https://${fqdn}:${OH_PANEL_PORT}"
  panel_engine="$(sed -n 's/^PANEL_DB_ENGINE=//p' "${OH_APP_DIR}/shared/.env" 2>/dev/null | tail -n 1 || true)"
  panel_engine="${panel_engine:-${OH_PANEL_DB_ENGINE:-mariadb}}"
  printf '\n' >&2
  printf '%s%s is installed%s\n' "$c_green$c_bold" "$OH_NAME" "$c_reset" >&2
  printf '  Panel:      %s\n' "$url" >&2
  printf '  Docs:       /opt/openhosting/current/docs\n' >&2
  printf '  Logs:       %s\n' "$OH_LOG_DIR" >&2
  printf '  PHP:        sites %s | panel %s\n' "${OH_PHP_VERSIONS// /, }" "$OH_PHP_CLI" >&2
  printf '  Platform:   %s %s (%s) %s\n' "$OH_OS_ID" "$OH_OS_VERSION" "$OH_OS_CODENAME" "$OH_ARCH" >&2
  printf '  Database:   MariaDB %s (site databases)\n' "$(mariadb_series)" >&2
  printf '  Panel DB:   %s\n' "$panel_engine" >&2
  printf '  Cache:      Valkey (127.0.0.1:6379)\n' >&2
  printf '  HTTP/3:     enabled by default (443/udp), activates with a trusted certificate\n' >&2
  printf '\n' >&2
  printf 'Next steps:\n' >&2
  printf '  1. Open %s and accept the self-signed certificate.\n' "$url" >&2
  printf '  2. Create the administrator account in the setup wizard.\n' >&2
  printf "  3. Point your domain at this server, add the site, then issue a Let's Encrypt certificate from the panel.\n" >&2
  printf '  4. Serve the dashboard on a real hostname: sudo ohctl panel:domain:set --domain=cp.example.com --email=you@example.com\n' >&2
  printf '\n' >&2
}

# ---------------------------------------------------------------------------
# Orchestration
# ---------------------------------------------------------------------------

require_root() {
  [[ "$(id -u)" -eq 0 ]] || die "Run as root: sudo bash install.sh"
}

preflight() {
  step "Preflight checks"
  require_root
  install -d -m 0755 "$OH_LOG_DIR" 2>/dev/null || true
  assert_panel_port
  detect_os
  assert_supported_platform
  validate_db_engine >/dev/null
  assert_panel_php
  if [[ "$OH_UPDATE" != "1" ]]; then
    assert_disk_space
    assert_ports_free
  fi
  assert_hostname_resolves
  ok "Preflight checks passed"
}

run_install() {
  configure_repositories
  step "Installing system packages"
  install_base_packages
  setup_swap
  install_mariadb
  install_valkey
  install_php_versions
  install_nginx
  install_node_runtime
  install_python_runtime
  mark_done services
  create_panel_user
  configure_mariadb
  deploy_panel
  write_panel_config
  run_migrations
  configure_panel_fpm
  ensure_panel_certificate
  configure_nginx
  configure_sudoers
  configure_firewall
  configure_fail2ban
  configure_logrotate
  configure_cron
  verify_installation
}

run_update() {
  info "Updating ${OH_NAME}; sites, databases and certificates are preserved"
  configure_repositories
  install_base_packages
  install_php_versions
  install_nginx
  if ! command -v valkey-server >/dev/null 2>&1; then
    install_valkey
  fi
  # Repairs the panel grants on installations created before the loopback TCP
  # account existed; no MariaDB restart, so live sites are not interrupted.
  if command -v mariadb >/dev/null 2>&1 \
    && [[ -f "$(mariadb_root_cnf)" && -f "$(panel_db_cnf)" ]]; then
    ensure_panel_db_account
  fi
  deploy_panel
  write_panel_config
  run_migrations
  configure_panel_fpm
  ensure_panel_certificate
  configure_nginx
  configure_sudoers
  configure_firewall
  configure_fail2ban
  configure_logrotate
  configure_cron
  oh_run systemctl restart "php${OH_PHP_CLI}-fpm"
  verify_installation
}

trap_handler() {
  local exit_code=$?
  progress_abort
  error "Installer failed with exit code ${exit_code}. Full log: ${OH_LOG_FILE}"
  exit "$exit_code"
}

main() {
  parse_args "$@"
  printf '\n%s%s installer%s\n' "$c_bold" "$OH_NAME" "$c_reset" >&2
  printf 'mode=%s dry-run=%s panel-port=%s nginx=%s valkey=%s php=%s\n' \
    "$([[ "$OH_UPDATE" == "1" ]] && echo update || echo install)" \
    "$OH_DRY_RUN" "$OH_PANEL_PORT" "$OH_NGINX_SOURCE" "$OH_VALKEY_SOURCE" "${OH_PHP_VERSIONS// /, }" >&2
  if [[ "$OH_UPDATE" == "1" ]]; then
    progress_begin "$OH_PROGRESS_STEPS_UPDATE"
  else
    progress_begin "$OH_PROGRESS_STEPS_INSTALL"
  fi
  preflight
  if [[ "$OH_UPDATE" == "1" ]]; then
    run_update
  else
    run_install
  fi
  progress_finish
  print_summary
  if is_dry_run; then
    info "Dry run finished; no changes were made."
  fi
}

if [[ "${OPENHOSTING_LIB_ONLY:-0}" != "1" ]]; then
  # Safety net: whatever ends the script, the pinned bar line must not eat the
  # shell prompt. progress_abort is a no-op once progress_finish froze the bar.
  trap 'progress_abort' EXIT
  trap 'trap_handler' ERR
  main "$@"
fi
