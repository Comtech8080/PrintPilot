#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
VERSION="$(tr -d '[:space:]' < "$SCRIPT_DIR/VERSION")"

APP_BASE=/opt/printpilot
RELEASE_DIR="$APP_BASE/releases/$VERSION"
CURRENT_LINK="$APP_BASE/current"
CONFIG_DIR=/etc/printpilot
ENV_FILE="$CONFIG_DIR/printpilot.env"
DATA_DIR=/var/lib/printpilot
LOG_DIR=/var/log/printpilot
BACKUP_DIR=/var/backups/printpilot
MODEL_ROOT=/srv/printpilot
MODEL_DIR="$MODEL_ROOT/models"
MANAGED_LIBRARY_ROOT="$MODEL_ROOT/libraries"

LEGACY_APP_BASE=/opt/printory
LEGACY_CONFIG_DIR=/etc/printory
LEGACY_ENV_FILE="$LEGACY_CONFIG_DIR/printory.env"
LEGACY_DATA_DIR=/var/lib/printory
LEGACY_LOG_DIR=/var/log/printory
LEGACY_BACKUP_DIR=/var/backups/printory
LEGACY_MODEL_ROOT=/srv/printory

FQDN="$(hostname -f 2>/dev/null || hostname)"
APP_URL=""
DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=printpilot
DB_USER=printpilot
DB_PASSWORD=""
SKIP_APT=false
NON_INTERACTIVE=false
NO_START=false
TAILSCALE_HTTPS=true
TAILSCALE_UPSTREAM_PORT=80
EXPLICIT_TAILSCALE=false
EXPLICIT_APP_URL=false
PREVIOUS_RELEASE=""
INSTALL_COMPLETE=false
SOURCE_ENV_FILE=""
APACHE_WAS_ACTIVE=false
DATABASE_RENAMED=false
ROLE_RENAMED=false

usage() {
  cat <<USAGE
PrintPilot cumulative installer v$VERSION

Usage: sudo ./install.sh [options]

Options:
  --fqdn NAME              Apache ServerName (default: detected hostname)
  --app-url URL            Public application URL (default: http://FQDN)
  --db-name NAME           PostgreSQL database name (fresh install only)
  --db-user NAME           PostgreSQL role name (fresh install only)
  --db-password PASSWORD   PostgreSQL password (fresh install only)
  --skip-apt               Do not install operating-system dependencies
  --non-interactive        Set DEBIAN_FRONTEND=noninteractive
  --no-start               Install without enabling or starting services
  --with-tailscale         Install/configure private Tailscale HTTPS (default)
  --without-tailscale      Do not install or configure Tailscale HTTPS
  --help                    Show this help
USAGE
}

while (($#)); do
  case "$1" in
    --fqdn) FQDN="${2:?Missing value for --fqdn}"; shift 2 ;;
    --app-url) APP_URL="${2:?Missing value for --app-url}"; EXPLICIT_APP_URL=true; shift 2 ;;
    --db-name) DB_NAME="${2:?Missing value for --db-name}"; shift 2 ;;
    --db-user) DB_USER="${2:?Missing value for --db-user}"; shift 2 ;;
    --db-password) DB_PASSWORD="${2:?Missing value for --db-password}"; shift 2 ;;
    --skip-apt) SKIP_APT=true; shift ;;
    --non-interactive) NON_INTERACTIVE=true; shift ;;
    --no-start) NO_START=true; shift ;;
    --with-tailscale) TAILSCALE_HTTPS=true; EXPLICIT_TAILSCALE=true; shift ;;
    --without-tailscale) TAILSCALE_HTTPS=false; EXPLICIT_TAILSCALE=true; shift ;;
    --help|-h) usage; exit 0 ;;
    *) echo "Unknown option: $1" >&2; usage >&2; exit 2 ;;
  esac
done

[[ $EUID -eq 0 ]] || { echo "Run this installer as root." >&2; exit 1; }
[[ "$DB_NAME" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] || { echo "Invalid database name." >&2; exit 1; }
[[ "$DB_USER" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]] || { echo "Invalid database user." >&2; exit 1; }
[[ -n "$FQDN" ]] || FQDN=localhost
[[ -n "$APP_URL" ]] || APP_URL="http://$FQDN"

log() { printf '\n[%s] %s\n' "$(date '+%H:%M:%S')" "$*"; }
fail() { echo "ERROR: $*" >&2; exit 1; }

source_env_get() {
  local key="$1" default="${2:-}" value=""
  if [[ -n "$SOURCE_ENV_FILE" && -r "$SOURCE_ENV_FILE" ]]; then
    value="$(awk -F= -v key="$key" '$1 == key {sub(/^[^=]*=/, ""); print; exit}' "$SOURCE_ENV_FILE")"
  fi
  [[ -n "$value" ]] && printf '%s' "$value" || printf '%s' "$default"
}

sql_escape_literal() { printf '%s' "$1" | sed "s/'/''/g"; }

path_target() {
  local path="$1"
  if [[ -L "$path" ]]; then
    readlink -f "$path"
  else
    printf '%s' "$path"
  fi
}

repair_directory() {
  local path="$1" owner="$2" group="$3" mode="$4" actual
  actual="$(path_target "$path")"
  [[ -n "$actual" ]] || fail "Unable to resolve managed directory: $path"
  if [[ -e "$actual" && ! -d "$actual" ]]; then
    fail "Managed directory path exists but is not a directory: $path"
  fi
  install -d -o "$owner" -g "$group" -m "$mode" "$actual"
  if command -v setfacl >/dev/null 2>&1; then
    setfacl -b "$actual" >/dev/null 2>&1 || true
  fi
  chown "$owner:$group" "$actual"
  chmod "$mode" "$actual"
}

bridge_root() {
  local canonical="$1" legacy="$2" owner="$3" group="$4" mode="$5"
  if [[ ! -e "$canonical" && ! -L "$canonical" ]]; then
    if [[ -d "$legacy" && ! -L "$legacy" ]]; then
      ln -s "$legacy" "$canonical"
    else
      install -d -o "$owner" -g "$group" -m "$mode" "$canonical"
    fi
  fi
  repair_directory "$canonical" "$owner" "$group" "$mode"
  if [[ ! -e "$legacy" && ! -L "$legacy" ]]; then
    ln -s "$canonical" "$legacy"
  fi
}

verify_www_data_write() {
  local directory="$1" probe
  probe="$directory/.printpilot-write-test-$$"
  runuser -u www-data -- /usr/bin/touch "$probe" || fail "The www-data account cannot create files in $directory"
  runuser -u www-data -- /usr/bin/rm -f "$probe" || fail "The www-data account cannot remove files from $directory"
}

repair_managed_library_storage() {
  local directory="$1" actual
  actual="$(path_target "$directory")"
  repair_directory "$directory" www-data www-data 2770
  if command -v setfacl >/dev/null 2>&1; then
    setfacl -m u::rwx,g::rwx,o::--- "$actual"
    setfacl -m d:u::rwx,d:g::rwx,d:o::--- "$actual"
    setfacl -m m::rwx,d:m::rwx "$actual"
  fi
  chown www-data:www-data "$actual"
  chmod 2770 "$actual"
}

verify_www_data_directory_create() {
  local directory="$1" probe
  probe="$directory/.printpilot-library-test-$$"
  runuser -u www-data -- /usr/bin/mkdir "$probe" || fail "The www-data account cannot create managed-library folders in $directory"
  runuser -u www-data -- /usr/bin/touch "$probe/write-test" || fail "The www-data account cannot create files in a new managed-library folder under $directory"
  runuser -u www-data -- /usr/bin/rm -f "$probe/write-test" || fail "The www-data account cannot remove test files from $probe"
  runuser -u www-data -- /usr/bin/rmdir "$probe" || fail "The www-data account cannot remove test folders from $directory"
}

upsert_env() {
  local file="$1" key="$2" value="$3" temp
  temp="${file}.tmp.$$"
  if [[ -f "$file" ]]; then
    awk -v key="$key" 'index($0, key "=") != 1 {print}' "$file" > "$temp"
  else
    : > "$temp"
  fi
  printf '%s=%s\n' "$key" "$value" >> "$temp"
  mv "$temp" "$file"
}


validate_upload_limits_csv() {
  [[ "${1:-}" =~ ^[0-9]+,[0-9]+,[0-9]+,[0-9]+,[0-9]+,[0-9]+$ ]]
}

write_php_upload_limits() {
  local payload="$1" upload post memory execution input files version_dir version sapi directory target temporary found_apache=0
  validate_upload_limits_csv "$payload" || fail "Invalid PHP upload-limit values."
  IFS=',' read -r upload post memory execution input files <<< "$payload"
  (( upload >= 1 && upload <= 8192 )) || fail "Invalid upload_max_filesize."
  (( post > upload && post <= 16384 )) || fail "post_max_size must be larger than upload_max_filesize."
  (( memory >= 128 && memory <= 16384 )) || fail "Invalid memory_limit."
  (( execution >= 30 && execution <= 3600 )) || fail "Invalid max_execution_time."
  (( input >= 30 && input <= 3600 )) || fail "Invalid max_input_time."
  (( files >= 1 && files <= 1000 )) || fail "Invalid max_file_uploads."

  for version_dir in /etc/php/*; do
    [[ -d "$version_dir" ]] || continue
    version="$(basename "$version_dir")"
    for sapi in apache2 cli; do
      directory="/etc/php/$version/$sapi/conf.d"
      [[ -d "$directory" ]] || continue
      [[ "$sapi" == apache2 ]] && found_apache=1
      target="$directory/99-printpilot-uploads.ini"
      temporary="$directory/.99-printpilot-uploads.ini.$$"
      cat > "$temporary" <<EOF
; Managed by PrintPilot. Change through Settings > Models & Uploads.
upload_max_filesize = ${upload}M
post_max_size = ${post}M
memory_limit = ${memory}M
max_execution_time = ${execution}
max_input_time = ${input}
max_file_uploads = ${files}
pcre.jit = 0
EOF
      chown root:root "$temporary"
      chmod 0644 "$temporary"
      mv -f "$temporary" "$target"
    done
  done
  (( found_apache == 1 )) || fail "No Apache PHP configuration directory was found."
  rm -f /etc/php/*/apache2/conf.d/99-printpilot-error-log.ini
}

postgres_role_exists() {
  runuser -u postgres -- psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='$(sql_escape_literal "$1")'" | grep -q 1
}

postgres_database_exists() {
  runuser -u postgres -- psql -tAc "SELECT 1 FROM pg_database WHERE datname='$(sql_escape_literal "$1")'" | grep -q 1
}

rollback() {
  local exit_code=$?
  if [[ "$INSTALL_COMPLETE" == false ]]; then
    echo "Installation failed. Restoring the previous application release when possible." >&2
    if [[ -n "$PREVIOUS_RELEASE" && -d "$PREVIOUS_RELEASE" ]]; then
      ln -sfn "$PREVIOUS_RELEASE" "$CURRENT_LINK"
      systemctl reload apache2 >/dev/null 2>&1 || true
    fi
    if [[ "$DATABASE_RENAMED" == true || "$ROLE_RENAMED" == true ]]; then
      local recovery_env="$ENV_FILE"
      [[ -f "$recovery_env" ]] || recovery_env="$LEGACY_ENV_FILE"
      if [[ -f "$recovery_env" ]]; then
        upsert_env "$recovery_env" DB_NAME "$DB_NAME" || true
        upsert_env "$recovery_env" DB_USER "$DB_USER" || true
      fi
    fi
    if [[ "$APACHE_WAS_ACTIVE" == true ]]; then
      systemctl start apache2 >/dev/null 2>&1 || true
    fi
  fi
  exit "$exit_code"
}
trap rollback ERR

log "Validating package integrity"
[[ -f "$SCRIPT_DIR/MANIFEST.sha256" ]] || fail "MANIFEST.sha256 is missing."
(
  cd "$SCRIPT_DIR"
  sha256sum --check --quiet MANIFEST.sha256
) || fail "Package checksum validation failed."

if [[ -r /etc/os-release ]]; then
  OS_ID="$(awk -F= '$1 == "ID" {gsub(/"/, "", $2); print $2; exit}' /etc/os-release)"
  case "$OS_ID" in
    ubuntu|debian) ;;
    *) echo "Warning: this package is tested for Ubuntu/Debian systems; detected ${OS_ID:-unknown}." >&2 ;;
  esac
fi

if [[ -r "$ENV_FILE" ]]; then
  SOURCE_ENV_FILE="$ENV_FILE"
elif [[ -r "$LEGACY_ENV_FILE" ]]; then
  SOURCE_ENV_FILE="$LEGACY_ENV_FILE"
fi

if [[ -n "$SOURCE_ENV_FILE" ]]; then
  log "Loading existing installation settings"
  DB_HOST="$(source_env_get DB_HOST "$DB_HOST")"
  DB_PORT="$(source_env_get DB_PORT "$DB_PORT")"
  DB_NAME="$(source_env_get DB_NAME "$DB_NAME")"
  DB_USER="$(source_env_get DB_USER "$DB_USER")"
  DB_PASSWORD="$(source_env_get DB_PASSWORD "$DB_PASSWORD")"
  if [[ "$EXPLICIT_APP_URL" == false ]]; then
    APP_URL="$(source_env_get APP_URL "$APP_URL")"
  fi
  if [[ "$EXPLICIT_TAILSCALE" == false ]]; then
    TAILSCALE_HTTPS="$(source_env_get TAILSCALE_HTTPS "$TAILSCALE_HTTPS")"
  fi
fi

[[ "$TAILSCALE_HTTPS" == true || "$TAILSCALE_HTTPS" == false ]] || fail "TAILSCALE_HTTPS must be true or false."

if [[ -z "$DB_PASSWORD" ]]; then
  DB_PASSWORD="$(openssl rand -hex 32)"
fi

if [[ "$NON_INTERACTIVE" == true ]]; then
  export DEBIAN_FRONTEND=noninteractive
fi

if [[ "$SKIP_APT" == false ]]; then
  log "Installing operating-system dependencies"
  apt-get update
  apt-get install -y --no-install-recommends \
    apache2 libapache2-mod-php php-cli php-pgsql php-mbstring php-curl php-zip php-xml php-gd \
    postgresql postgresql-client curl rsync unzip ca-certificates openssl sudo acl qrencode poppler-utils openscad gmsh imagemagick potrace
fi

if [[ "$TAILSCALE_HTTPS" == true && "$SKIP_APT" == false && ! -x /usr/bin/tailscale ]]; then
  log "Installing Tailscale for trusted mobile HTTPS"
  if ! curl -fsSL https://tailscale.com/install.sh | sh; then
    echo "Warning: Tailscale installation could not be completed. PrintPilot installation will continue." >&2
  fi
fi

command -v php >/dev/null || fail "PHP is not installed."
command -v psql >/dev/null || fail "PostgreSQL client is not installed."
command -v pg_dump >/dev/null || fail "pg_dump is not installed."
command -v gmsh >/dev/null || fail "Gmsh is not installed. It is required for STEP to 3MF conversion."
php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' || fail "PrintPilot requires PHP 8.2 or newer."
php -m | grep -qi '^pdo_pgsql$' || fail "The PHP PostgreSQL PDO extension is not enabled."
php -r 'exit(class_exists("ZipArchive") ? 0 : 1);' || fail "The PHP ZIP extension is required for 3MF conversion."

if [[ "$NO_START" == false ]]; then
  systemctl enable --now postgresql apache2
fi
systemctl is-active --quiet apache2 && APACHE_WAS_ACTIVE=true || true

if [[ -L "$CURRENT_LINK" ]]; then
  PREVIOUS_RELEASE="$(readlink -f "$CURRENT_LINK" || true)"
elif [[ -L "$LEGACY_APP_BASE/current" ]]; then
  PREVIOUS_RELEASE="$(readlink -f "$LEGACY_APP_BASE/current" || true)"
fi

log "Creating and repairing PrintPilot directories"
bridge_root "$APP_BASE" "$LEGACY_APP_BASE" root root 0755
bridge_root "$CONFIG_DIR" "$LEGACY_CONFIG_DIR" root www-data 0750
bridge_root "$DATA_DIR" "$LEGACY_DATA_DIR" www-data www-data 0770
bridge_root "$LOG_DIR" "$LEGACY_LOG_DIR" www-data www-data 0770
bridge_root "$BACKUP_DIR" "$LEGACY_BACKUP_DIR" root root 0750
repair_directory /srv root root 0755
bridge_root "$MODEL_ROOT" "$LEGACY_MODEL_ROOT" root www-data 2775

repair_directory "$APP_BASE/releases" root root 0755
repair_directory "$DATA_DIR/locks" www-data www-data 0770
repair_directory "$DATA_DIR/previews" www-data www-data 0770
repair_directory "$DATA_DIR/geometry-cache" www-data www-data 0770
repair_directory "$DATA_DIR/svg-conversions" www-data www-data 0770
repair_directory "$DATA_DIR/trash" www-data www-data 0770
repair_directory "$DATA_DIR/packages" root www-data 0770
repair_directory "$DATA_DIR/packages/incoming" www-data www-data 0770
repair_directory "$DATA_DIR/packages/validated" root www-data 0770
repair_directory "$DATA_DIR/packages/installed" root www-data 0770
repair_directory "$DATA_DIR/packages/failed" root www-data 0770
repair_directory "$DATA_DIR/packages/logs" root www-data 0770
repair_directory "$DATA_DIR/packages/requests" www-data www-data 0770
repair_directory "$DATA_DIR/packages/request-processing" root root 0750
repair_directory "$DATA_DIR/packages/request-failures" root www-data 0770
repair_directory "$DATA_DIR/package-staging" root root 0750
repair_directory "$MODEL_DIR" www-data www-data 2770
repair_managed_library_storage "$MANAGED_LIBRARY_ROOT"

verify_www_data_write "$DATA_DIR"
verify_www_data_write "$DATA_DIR/previews"
verify_www_data_write "$DATA_DIR/geometry-cache"
verify_www_data_write "$DATA_DIR/svg-conversions"
verify_www_data_write "$DATA_DIR/trash"
verify_www_data_write "$DATA_DIR/packages/incoming"
verify_www_data_write "$DATA_DIR/packages/requests"
verify_www_data_write "$LOG_DIR"
verify_www_data_write "$MODEL_DIR"
verify_www_data_write "$MANAGED_LIBRARY_ROOT"
verify_www_data_directory_create "$MANAGED_LIBRARY_ROOT"

if [[ -n "$PREVIOUS_RELEASE" && -x "$PREVIOUS_RELEASE/bin/backup.php" ]]; then
  log "Creating pre-upgrade database backup"
  PREUPGRADE_DIR="$BACKUP_DIR/preupgrade-$(date -u +%Y%m%d-%H%M%S)"
  install -d -o root -g root -m 0750 "$PREUPGRADE_DIR"
  PGPASSWORD="$DB_PASSWORD" pg_dump --format=custom --no-owner --no-privileges \
    --host="$DB_HOST" --port="$DB_PORT" --username="$DB_USER" --file="$PREUPGRADE_DIR/database.dump" "$DB_NAME"
fi

# Quiesce old and current application workers before changing database identities or service names.
systemctl stop printory-scanner.timer printory-backup.timer printory-health.timer   printory-scanner.service printory-backup.service printory-health.service >/dev/null 2>&1 || true
systemctl stop printpilot-scanner.timer printpilot-backup.timer printpilot-health.timer   printpilot-scanner.service printpilot-backup.service printpilot-health.service   printpilot-package-queue.path printpilot-package-queue.timer printpilot-package-worker.service printpilot-mobile-https-recovery.path printpilot-mobile-https-recovery.timer printpilot-mobile-https-recovery.service >/dev/null 2>&1 || true

# Safely rename the original default database and role. Custom database names are retained.
if [[ "$DB_HOST" == "127.0.0.1" || "$DB_HOST" == "localhost" ]]; then
  if [[ "$DB_NAME" == "printory" ]] && postgres_database_exists printory && ! postgres_database_exists printpilot; then
    log "Renaming the legacy PostgreSQL database"
    if [[ "$NO_START" == false ]]; then systemctl stop apache2; fi
    runuser -u postgres -- psql -v ON_ERROR_STOP=1 -c "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname='printory' AND pid <> pg_backend_pid();"
    runuser -u postgres -- psql -v ON_ERROR_STOP=1 -c 'ALTER DATABASE "printory" RENAME TO "printpilot";'
    DB_NAME=printpilot
    DATABASE_RENAMED=true
  fi
  if [[ "$DB_USER" == "printory" ]] && postgres_role_exists printory && ! postgres_role_exists printpilot; then
    log "Renaming the legacy PostgreSQL role"
    runuser -u postgres -- psql -v ON_ERROR_STOP=1 -c 'ALTER ROLE "printory" RENAME TO "printpilot";'
    DB_USER=printpilot
    ROLE_RENAMED=true
  fi
fi

APP_KEY="$(source_env_get APP_KEY '')"
[[ -n "$APP_KEY" ]] || APP_KEY="$(openssl rand -hex 32)"
if [[ -n "$SOURCE_ENV_FILE" && "$SOURCE_ENV_FILE" != "$ENV_FILE" ]]; then
  cp -a "$SOURCE_ENV_FILE" "$ENV_FILE"
elif [[ ! -f "$ENV_FILE" ]]; then
  : > "$ENV_FILE"
fi

upsert_env "$ENV_FILE" APP_NAME PrintPilot
upsert_env "$ENV_FILE" APP_URL "$APP_URL"
upsert_env "$ENV_FILE" FQDN "$FQDN"
upsert_env "$ENV_FILE" APP_KEY "$APP_KEY"
upsert_env "$ENV_FILE" APP_SECRET "$APP_KEY"
upsert_env "$ENV_FILE" DB_HOST "$DB_HOST"
upsert_env "$ENV_FILE" DB_PORT "$DB_PORT"
upsert_env "$ENV_FILE" DB_NAME "$DB_NAME"
upsert_env "$ENV_FILE" DB_USER "$DB_USER"
upsert_env "$ENV_FILE" DB_PASSWORD "$DB_PASSWORD"
upsert_env "$ENV_FILE" DATA_DIR "$DATA_DIR"
upsert_env "$ENV_FILE" LOG_DIR "$LOG_DIR"
upsert_env "$ENV_FILE" BACKUP_DIR "$BACKUP_DIR"
upsert_env "$ENV_FILE" MANAGED_LIBRARY_ROOT "$MANAGED_LIBRARY_ROOT"
upsert_env "$ENV_FILE" BACKUP_RETENTION_DAYS "$(source_env_get BACKUP_RETENTION_DAYS 14)"
upsert_env "$ENV_FILE" MAX_UPLOAD_MB "$(source_env_get MAX_UPLOAD_MB 256)"
upsert_env "$ENV_FILE" MAX_PACKAGE_UPLOAD_MB "$(source_env_get MAX_PACKAGE_UPLOAD_MB 256)"
upsert_env "$ENV_FILE" VIEWER_MAX_FILE_MB "$(source_env_get VIEWER_MAX_FILE_MB 250)"
VIEWER_MAX_TRIANGLES_VALUE="$(source_env_get VIEWER_MAX_TRIANGLES 500000)"
if [[ "$VIEWER_MAX_TRIANGLES_VALUE" == "120000" ]]; then
  VIEWER_MAX_TRIANGLES_VALUE=500000
fi
upsert_env "$ENV_FILE" VIEWER_MAX_TRIANGLES "$VIEWER_MAX_TRIANGLES_VALUE"
upsert_env "$ENV_FILE" VIEWER_MAX_INSTANCED_TRIANGLES "$(source_env_get VIEWER_MAX_INSTANCED_TRIANGLES 2000000)"
upsert_env "$ENV_FILE" FORCE_SECURE_COOKIE "$(source_env_get FORCE_SECURE_COOKIE false)"
upsert_env "$ENV_FILE" TAILSCALE_HTTPS "$TAILSCALE_HTTPS"
chown root:www-data "$ENV_FILE"
chmod 0640 "$ENV_FILE"

# Keep only hidden compatibility aliases needed by old releases and an in-flight legacy Package Manager.
if [[ "$LEGACY_ENV_FILE" != "$ENV_FILE" ]]; then
  rm -f "$LEGACY_ENV_FILE"
  ln -s "$ENV_FILE" "$LEGACY_ENV_FILE"
fi

log "Provisioning PostgreSQL database"
if ! postgres_role_exists "$DB_USER"; then
  runuser -u postgres -- createuser "$DB_USER"
fi
ESCAPED_PASSWORD="$(sql_escape_literal "$DB_PASSWORD")"
runuser -u postgres -- psql -v ON_ERROR_STOP=1 -c "ALTER ROLE \"$DB_USER\" WITH LOGIN PASSWORD '$ESCAPED_PASSWORD';"
if ! postgres_database_exists "$DB_NAME"; then
  runuser -u postgres -- createdb --owner="$DB_USER" "$DB_NAME"
else
  runuser -u postgres -- psql -v ON_ERROR_STOP=1 -c "ALTER DATABASE \"$DB_NAME\" OWNER TO \"$DB_USER\";"
fi

log "Installing application release $VERSION"
TMP_RELEASE="$APP_BASE/releases/.${VERSION}.new.$$"
rm -rf "$TMP_RELEASE"
install -d -o root -g root -m 0755 "$TMP_RELEASE"
rsync -a --delete "$SCRIPT_DIR/app/" "$TMP_RELEASE/"
install -o root -g root -m 0644 "$SCRIPT_DIR/VERSION" "$TMP_RELEASE/VERSION"
find "$TMP_RELEASE" -type d -exec chmod 0755 {} +
find "$TMP_RELEASE" -type f -exec chmod 0644 {} +
chmod 0755 "$TMP_RELEASE"/bin/*.php "$TMP_RELEASE/bin/printpilotctl"   "$TMP_RELEASE/bin/printpilot-package-helper" "$TMP_RELEASE/bin/printpilot-package-worker" "$TMP_RELEASE/bin/printpilot-mobile-https-recovery"
log "Validating every PHP file before activating the release"
find "$TMP_RELEASE" -type f -name '*.php' -print0 | xargs -0 -r -n1 /usr/bin/php -l >/dev/null
/usr/bin/php "$TMP_RELEASE/tests/test-file-utilities.php"
rm -rf "$RELEASE_DIR"
mv "$TMP_RELEASE" "$RELEASE_DIR"
ln -sfn "$RELEASE_DIR" "$CURRENT_LINK"

log "Applying database migrations"
runuser -u www-data -- /usr/bin/php "$CURRENT_LINK/bin/migrate.php"

UPLOAD_LIMITS_CSV="$(runuser -u www-data -- /usr/bin/php -r '
require $argv[1] . "/src/bootstrap.php";
$limits = configured_php_upload_limits();
echo implode(",", [
    $limits["upload_max_filesize_mb"],
    $limits["post_max_size_mb"],
    $limits["memory_limit_mb"],
    $limits["max_execution_time"],
    $limits["max_input_time"],
    $limits["max_file_uploads"],
]);
' "$CURRENT_LINK")"
log "Applying PrintPilot PHP upload limits"
write_php_upload_limits "$UPLOAD_LIMITS_CSV"

log "Invalidating generated geometry caches"
find "$DATA_DIR/geometry-cache" -maxdepth 1 -type f -name '*.ppg' -delete

log "Installing Apache and systemd integration"
sed "s/__SERVER_NAME__/$FQDN/g" "$CURRENT_LINK/apache/printpilot.conf.template" > /etc/apache2/sites-available/000-printpilot.conf
ln -sfn /etc/apache2/sites-available/000-printpilot.conf /etc/apache2/sites-enabled/000-printpilot.conf
rm -f /etc/apache2/sites-enabled/000-printory.conf
rm -f /etc/apache2/sites-available/000-printory.conf
a2dissite 000-default >/dev/null 2>&1 || true
cat > /etc/apache2/conf-available/printpilot-servername.conf <<SERVERNAME
ServerName $FQDN
SERVERNAME
a2enconf printpilot-servername >/dev/null
rm -f /etc/apache2/conf-enabled/printory-servername.conf /etc/apache2/conf-available/printory-servername.conf
a2enmod headers >/dev/null
apache2ctl configtest

for kind in scanner backup health; do
  install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-${kind}.service" "/etc/systemd/system/printpilot-${kind}.service"
  install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-${kind}.timer" "/etc/systemd/system/printpilot-${kind}.timer"
done
install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-package-worker.service" /etc/systemd/system/printpilot-package-worker.service
install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-package-queue.path" /etc/systemd/system/printpilot-package-queue.path
install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-package-queue.timer" /etc/systemd/system/printpilot-package-queue.timer
install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-mobile-https-recovery.service" /etc/systemd/system/printpilot-mobile-https-recovery.service
install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-mobile-https-recovery.path" /etc/systemd/system/printpilot-mobile-https-recovery.path
install -o root -g root -m 0644 "$CURRENT_LINK/systemd/printpilot-mobile-https-recovery.timer" /etc/systemd/system/printpilot-mobile-https-recovery.timer
install -o root -g root -m 0755 "$CURRENT_LINK/bin/printpilotctl" /usr/local/sbin/printpilotctl
install -o root -g root -m 0755 "$CURRENT_LINK/bin/printpilot-package-helper" /usr/local/sbin/printpilot-package-helper
install -o root -g root -m 0755 "$CURRENT_LINK/bin/printpilot-package-worker" /usr/local/sbin/printpilot-package-worker
install -o root -g root -m 0755 "$CURRENT_LINK/bin/printpilot-mobile-https-recovery" /usr/local/sbin/printpilot-mobile-https-recovery

cat > /usr/local/sbin/printoryctl <<'COMPATCTL'
#!/usr/bin/env bash
exec /usr/local/sbin/printpilotctl "$@"
COMPATCTL
cat > /usr/local/sbin/printory-package-helper <<'COMPATHELPER'
#!/usr/bin/env bash
exec /usr/local/sbin/printpilot-package-helper "$@"
COMPATHELPER
chmod 0755 /usr/local/sbin/printoryctl /usr/local/sbin/printory-package-helper

# PrintPilot 0.5.1 removes web-server sudo access. Package actions are queued by
# www-data and processed by a root-owned systemd worker.
rm -f /etc/sudoers.d/printpilot-package-manager /etc/sudoers.d/printory-package-manager

install -o root -g root -m 0644 "$CURRENT_LINK/logrotate/printpilot" /etc/logrotate.d/printpilot
rm -f /etc/logrotate.d/printory

systemctl disable --now printory-scanner.timer printory-backup.timer printory-health.timer >/dev/null 2>&1 || true
rm -f /etc/systemd/system/printory-scanner.service /etc/systemd/system/printory-scanner.timer \
      /etc/systemd/system/printory-backup.service /etc/systemd/system/printory-backup.timer \
      /etc/systemd/system/printory-health.service /etc/systemd/system/printory-health.timer
systemctl daemon-reload
if [[ "$NO_START" == false ]]; then
  systemctl enable --now printpilot-scanner.timer printpilot-backup.timer printpilot-health.timer     printpilot-package-queue.path printpilot-package-queue.timer printpilot-mobile-https-recovery.path printpilot-mobile-https-recovery.timer
  systemctl start --no-block printpilot-scanner.service || true
  systemctl start apache2
  systemctl reload apache2
fi

TAILSCALE_URL=""
TAILSCALE_PENDING=false
if [[ "$TAILSCALE_HTTPS" == true ]]; then
  if command -v tailscale >/dev/null 2>&1; then
    if [[ "$NO_START" == false ]]; then
      systemctl enable --now tailscaled
    fi
    if tailscale ip -4 >/dev/null 2>&1; then
      log "Configuring Tailscale HTTPS for mobile Bluetooth printing"
      TAILSCALE_UPSTREAM_PORT="$(source_env_get TAILSCALE_UPSTREAM_PORT 80)"
      [[ "$TAILSCALE_UPSTREAM_PORT" =~ ^[0-9]+$ ]] || TAILSCALE_UPSTREAM_PORT=80
      if tailscale serve --bg "http://127.0.0.1:$TAILSCALE_UPSTREAM_PORT"; then
        TAILSCALE_URL="$(tailscale serve status 2>/dev/null | awk '$1 ~ /^https:\/\// {print $1; exit}')"
      fi
      if [[ -n "$TAILSCALE_URL" ]]; then
        APP_URL="$TAILSCALE_URL"
        upsert_env "$ENV_FILE" APP_URL "$APP_URL"
        upsert_env "$ENV_FILE" FORCE_SECURE_COOKIE true
        chown root:www-data "$ENV_FILE"
        chmod 0640 "$ENV_FILE"
      else
        TAILSCALE_PENDING=true
        echo "Warning: Tailscale is connected, but HTTPS Serve still needs setup. Run sudo printpilotctl tailscale-setup." >&2
      fi
    else
      TAILSCALE_PENDING=true
    fi
  else
    TAILSCALE_PENDING=true
    echo "Warning: Tailscale was requested but could not be installed. Run sudo printpilotctl tailscale-setup after network access is available." >&2
  fi
fi

# Exercise the exact unprivileged request path used by the browser. The request
# must be writable by www-data and consumable by the root-owned worker.
PACKAGE_TEST_ID="$(cat /proc/sys/kernel/random/uuid)"
PACKAGE_TEST_REQUEST="$DATA_DIR/packages/requests/$PACKAGE_TEST_ID.request.json"
PACKAGE_TEST_TEMP="$DATA_DIR/packages/requests/.$PACKAGE_TEST_ID.tmp"
runuser -u www-data -- /usr/bin/php -r '
  $temp=$argv[1]; $final=$argv[2]; $id=$argv[3];
  $payload=json_encode(["request_id"=>$id,"action"=>"self-test","value"=>"","requested_by"=>0,"requested_at"=>gmdate("c")], JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
  if (file_put_contents($temp, $payload, LOCK_EX) === false) exit(1);
  chmod($temp, 0660);
  if (!rename($temp, $final)) exit(2);
' "$PACKAGE_TEST_TEMP" "$PACKAGE_TEST_REQUEST" "$PACKAGE_TEST_ID" || fail "The web account could not queue a Package Manager request."
if [[ "$NO_START" == false ]]; then
  systemctl start printpilot-package-worker.service
else
  /usr/local/sbin/printpilot-package-worker
fi
[[ ! -e "$PACKAGE_TEST_REQUEST" ]] || fail "The Package Manager worker did not consume its self-test request."
[[ ! -e "$DATA_DIR/packages/request-failures/$PACKAGE_TEST_ID.request.json" ]] || fail "The Package Manager request self-test failed."

log "Running installation validation"
runuser -u www-data -- test -r "$MODEL_DIR"
runuser -u www-data -- test -w "$MODEL_DIR"
runuser -u www-data -- test -w "$MANAGED_LIBRARY_ROOT"
runuser -u www-data -- /usr/bin/php "$CURRENT_LINK/bin/healthcheck.php"
runuser -u www-data -- /usr/bin/php "$CURRENT_LINK/tests/test-multipart-3mf.php"
runuser -u www-data -- /usr/bin/php "$CURRENT_LINK/tests/test-high-poly-stl.php"
runuser -u www-data -- /usr/bin/php "$CURRENT_LINK/tests/test-file-utilities.php"
runuser -u www-data -- /usr/bin/php "$CURRENT_LINK/tests/test-filament-tags-and-file-metadata.php"
if [[ "$NO_START" == false ]]; then
  HEALTH_FILE="/tmp/printpilot-health-$$.json"
  curl --fail --silent --show-error --header "Host: $FQDN" http://127.0.0.1/api/health.php > "$HEALTH_FILE"
  grep -q '"status": "ok"' "$HEALTH_FILE" || fail "HTTP health endpoint did not return an OK status."
  rm -f "$HEALTH_FILE"
fi

INSTALL_COMPLETE=true
trap - ERR
cat <<COMPLETE

PrintPilot $VERSION installation completed successfully.

Application URL:       $APP_URL
Apache ServerName:     $FQDN
Application path:      $CURRENT_LINK
Configuration:         $ENV_FILE
Default model library: $MODEL_DIR
Managed libraries:     $MANAGED_LIBRARY_ROOT
Backups:               $BACKUP_DIR
Health command:        sudo printpilotctl health
Scan command:          sudo printpilotctl scan --all

Open the application URL and sign in. The Main Model Library is registered automatically.
COMPLETE

if [[ "$TAILSCALE_PENDING" == true ]]; then
  cat <<'TAILSCALE_NEXT'

Mobile HTTPS is installed but needs one-time Tailscale authorization.
Run: sudo printpilotctl tailscale-setup
Open the authorization URL it displays, then use the reported https://*.ts.net address on your phone.
TAILSCALE_NEXT
elif [[ -n "$TAILSCALE_URL" ]]; then
  printf '\nMobile HTTPS URL:     %s\n' "$TAILSCALE_URL"
fi
