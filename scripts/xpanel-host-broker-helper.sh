#!/usr/bin/env bash
set -Eeuo pipefail
umask 027

fail() { echo "xpanel-host-broker-helper: $*" >&2; exit 1; }

[[ "$(id -u)" == "0" ]] || fail "must run as root"
if [[ "${1:-}" == "inspect" ]]; then
  shift
  [[ $# -eq 6 ]] || fail "invalid inspection argument count"
  UUID="$1"; PANEL_USER="$2"; INSTANCE_ROOT="$3"; KIND="$4"; FIRST="$5"; SECOND="$6"
  [[ "$UUID" =~ ^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$ ]] || fail "invalid UUID"
  INSTANCE_HEX="${UUID//-/}"
  [[ "$PANEL_USER" == "xhi${INSTANCE_HEX:0:12}" ]] || fail "invalid panel user"
  [[ "$INSTANCE_ROOT" == "/var/lib/xpanel-vps/instances/$UUID" ]] || fail "invalid instance root"
  [[ -d "$INSTANCE_ROOT" && ! -L "$INSTANCE_ROOT" && -d "$INSTANCE_ROOT/database" && ! -L "$INSTANCE_ROOT/database" ]] || fail "instance database directory unavailable"
  DB_PATH="$INSTANCE_ROOT/database/database.sqlite"
  [[ -f "$DB_PATH" && ! -L "$DB_PATH" ]] || fail "instance database unavailable"
  [[ "$KIND" =~ ^(site|profile|profile-site|database|database-name|aliases|engine|usage-counts)$ ]] || fail "inspection query not allowed"
  [[ "$FIRST" =~ ^[a-zA-Z0-9_.-]{1,253}$ ]] || fail "invalid inspection key"
  if [[ "$KIND" == "database" ]]; then
    [[ "$SECOND" =~ ^[a-zA-Z0-9_]{1,64}$ ]] || fail "invalid second inspection key"
  else
    [[ -z "$SECOND" ]] || fail "unexpected second inspection key"
  fi
  INSPECTOR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/xpanel-host-sqlite-inspect.php"
  [[ -f "$INSPECTOR" && ! -L "$INSPECTOR" ]] || fail "inspector unavailable"
  exec /usr/bin/php "$INSPECTOR" "$DB_PATH" "$KIND" "$FIRST" "$SECOND"
fi
[[ "${1:-}" == "execute" ]] || fail "unsupported broker command"
shift
[[ $# -ge 5 ]] || fail "missing broker arguments"

UUID="$1"
PANEL_USER="$2"
RELEASE_PATH="$3"
INSTANCE_ROOT="$4"
ACTION="$5"
shift 5

[[ "$UUID" =~ ^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$ ]] || fail "invalid UUID"
[[ "$PANEL_USER" =~ ^xhi[a-f0-9]{12}$ ]] || fail "invalid panel user"
[[ "$RELEASE_PATH" =~ ^/opt/xpanel-host/releases/[A-Za-z0-9._-]+$ ]] || fail "invalid release path"
[[ "$INSTANCE_ROOT" == "/var/lib/xpanel-vps/instances/$UUID" ]] || fail "invalid instance root"
[[ -f "$INSTANCE_ROOT/runtime.sh" && ! -L "$INSTANCE_ROOT/runtime.sh" ]] || fail "runtime environment unavailable"
[[ -x "/usr/bin/php8.3" || -x "/usr/bin/php8.4" ]] || fail "host PHP runtime unavailable"
[[ -f "$RELEASE_PATH/scripts/xpanel-site-helper.sh" && ! -L "$RELEASE_PATH/scripts/xpanel-site-helper.sh" ]] || fail "host helper unavailable"
id "$PANEL_USER" >/dev/null 2>&1 || fail "panel user unavailable"

case "$ACTION" in
  apply|remove|site-restart|site-diagnose|resource-snapshot|access-log-read|traffic-rate-set|ssl-issue|ssl-wildcard-issue|ssl-delete|ssl-inspect|database-create|database-password|database-remove|database-export|database-export-remove|database-remote-create|database-remote-remove|database-remote-sync|database-engine-status|backup-create|backup-restore|backup-delete|git-deploy|git-preview|git-preview-file|git-remove|git-key-public|git-key-generate|php-profile-remove|access-sync|access-remove|access-stage-prepare|ownership-fix|ownership-sync-path|ownership-sync-tree|file-permissions-set|mail-sync|mail-outbound-sync|mail-ssl-issue|codex-auth-start|codex-auth-status|codex-auth-logout|codex-install-start|codex-install-status|codex-job-start|codex-job-status) ;;
  *) fail "action is not brokered" ;;
esac

# This file was installed root-owned by xpanel-instance-helper. It exports the
# per-instance Laravel paths and never contains user-controlled shell code.
# shellcheck disable=SC1090
source "$INSTANCE_ROOT/runtime.sh"
[[ "${XPANEL_INSTANCE_ID:-}" == "$UUID" && "${XPANEL_INSTANCE_ROOT:-}" == "$INSTANCE_ROOT" ]] || fail "runtime does not belong to the requested instance"
export XPANEL_INSTANCE_ROOT="$INSTANCE_ROOT"
export XPANEL_SITE_USER="$PANEL_USER"
export XPANEL_SITE_GROUP="$PANEL_USER"
export XPANEL_PROJECT_QUOTA_HELPER="$(dirname "${BASH_SOURCE[0]}")/xpanel-project-quota.sh"

if [[ "$ACTION" == "mail-sync" || "$ACTION" == "mail-outbound-sync" ]]; then
  [[ $# -eq 0 ]] || fail "invalid mail synchronization arguments"
  exec bash "$(dirname "${BASH_SOURCE[0]}")/xpanel-mail-reconcile.sh" "${ACTION#mail-}"
fi
if [[ "$ACTION" == "mail-ssl-issue" ]]; then
  [[ $# -eq 0 ]] || fail "invalid mail SSL arguments"
  [[ "${XPANEL_MAIL_HOSTNAME:-}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$ ]] || fail "invalid managed mail hostname"
  exec bash "$RELEASE_PATH/scripts/xpanel-site-helper.sh" mail-ssl-issue
fi

INSTANCE_HEX="${UUID//-/}"
if [[ "$ACTION" == "apply" || "$ACTION" == "remove" || "$ACTION" == "site-restart" ]]; then
    if [[ "$ACTION" == "apply" ]]; then [[ $# -eq 13 ]] || fail "invalid site argument count"; else [[ $# -eq 6 ]] || fail "invalid site argument count"; fi
  DOMAIN="$1"; ENGINE="$2"; TYPE="$3"; PHP_VERSION="$4"; DOCUMENT_ROOT="$5"; SITE_USER="$6"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid site domain"
  [[ "$ENGINE" == "nginx" || "$ENGINE" == "apache" || "$ENGINE" == "openlitespeed" ]] || fail "invalid web engine"
  [[ "$TYPE" == "php" || "$TYPE" == "static" || "$TYPE" == "node" ]] || fail "invalid site type"
  [[ "$PHP_VERSION" =~ ^8\.[2-4]$ ]] || fail "invalid PHP version"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/"* && "$DOCUMENT_ROOT" != *".."* ]] || fail "site root escaped the account home"
  [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "site user escaped the instance"
  if [[ "$ACTION" == "apply" ]]; then
    [[ "$7" == "$DOCUMENT_ROOT" || "$7" == "$DOCUMENT_ROOT/"* ]] || fail "web root escaped the site"
    if [[ "$TYPE" == "node" ]]; then
      [[ "$8" =~ ^(20|22|24)$ ]] || fail "invalid Node.js version"
      [[ "$9" =~ ^[0-9]{5}$ ]] && (( 10#$9 >= 20000 && 10#$9 <= 49999 )) || fail "invalid runtime port"
    else
      [[ "$8" == "-" && "$9" == "0" ]] || fail "unexpected application runtime"
    fi
    [[ "${10}" == "active" || "${10}" == "suspended" ]] || fail "invalid site status"
    [[ "${11}" == "system" || "${11}" =~ ^i${INSTANCE_HEX:0:12}-p[1-9][0-9]*$ ]] || fail "invalid PHP profile"
    [[ "${12}" == "-" || "${12}" =~ ^(bcmath|curl|gd|imagick|intl|mbstring|mysql|opcache|pgsql|redis|soap|sqlite3|xml|zip)(,(bcmath|curl|gd|imagick|intl|mbstring|mysql|opcache|pgsql|redis|soap|sqlite3|xml|zip))*$ ]] || fail "invalid PHP extensions"
    [[ "${13}" != *$'\n'* && "${13}" != *$'\r'* && ${#13} -ge 1 && ${#13} -le 80 ]] || fail "invalid site display name"
  fi
elif [[ "$ACTION" == "resource-snapshot" ]]; then
  [[ $# -ge 4 ]] || fail "invalid resource snapshot arguments"
  DOMAIN="$1"; DOCUMENT_ROOT="$2"; SITE_USER="$3"; ENGINE="$4"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid resource domain"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/$DOMAIN" && ! -L "$DOCUMENT_ROOT" ]] || fail "resource root escaped the account"
  [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "resource user escaped the account"
  [[ "$ENGINE" =~ ^(nginx|apache|openlitespeed)$ ]] || fail "invalid resource engine"
  for database in "${@:5}"; do
    [[ "$database" =~ ^(mariadb|postgresql|mongodb):xp_${INSTANCE_HEX:0:6}_[a-z0-9_]+$ || "$database" =~ ^xp_${INSTANCE_HEX:0:6}_[a-z0-9_]+$ ]] \
      || fail "database escaped the account"
  done
elif [[ "$ACTION" == "access-log-read" ]]; then
  [[ $# -eq 2 ]] || fail "invalid analytics argument count"
  DOMAIN="$1"; ENGINE="$2"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid analytics domain"
  [[ "$ENGINE" =~ ^(nginx|apache|openlitespeed)$ ]] || fail "invalid analytics engine"
elif [[ "$ACTION" == "traffic-rate-set" ]]; then
  [[ $# -eq 1 && ( "$1" == normal || "$1" == reduced ) ]] || fail "invalid traffic rate"
  exec bash "$(dirname "${BASH_SOURCE[0]}")/xpanel-traffic-rate.sh" apply "$UUID" "$1"
elif [[ "$ACTION" == "site-diagnose" ]]; then
  [[ $# -eq 8 ]] || fail "invalid diagnostic argument count"
  DOMAIN="$1"; DOCUMENT_ROOT="$2"; SITE_USER="$3"; ENGINE="$4"; TYPE="$5"; PHP_VERSION="$6"; EXPECTED_IP="$7"; RUNTIME_PORT="$8"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid diagnostic domain"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/"* && "$DOCUMENT_ROOT" != *".."* ]] || fail "diagnostic root escaped the account home"
  [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "diagnostic user escaped the instance"
  [[ "$ENGINE" =~ ^(nginx|apache|openlitespeed)$ && "$TYPE" =~ ^(php|static|node)$ && "$PHP_VERSION" =~ ^8\.[2-4]$ ]] || fail "invalid diagnostic runtime"
  [[ "$EXPECTED_IP" == "-" || "$EXPECTED_IP" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]] || fail "invalid diagnostic IP"
  if [[ "$TYPE" == "node" ]]; then [[ "$RUNTIME_PORT" =~ ^[0-9]{5}$ ]]; else [[ "$RUNTIME_PORT" == "0" ]]; fi || fail "invalid diagnostic port"
elif [[ "$ACTION" == "ssl-inspect" ]]; then
  [[ $# -eq 1 ]] || fail "invalid certificate inspection argument count"
  [[ "$1" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid certificate inspection domain"
elif [[ "$ACTION" == "ssl-issue" || "$ACTION" == "ssl-wildcard-issue" || "$ACTION" == "ssl-delete" ]]; then
  [[ $# -eq 5 ]] || fail "invalid certificate argument count"
  DOMAIN="$1"; ENGINE="$2"; WEB_ROOT="$3"; EMAIL="$4"; SITE_USER="$5"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid certificate domain"
  [[ "$ENGINE" == "nginx" || "$ENGINE" == "apache" || "$ENGINE" == "openlitespeed" ]] || fail "invalid web engine"
  [[ "$WEB_ROOT" == "/home/$PANEL_USER/public_html/"* && "$WEB_ROOT" != *".."* ]] || fail "certificate root escaped the account home"
  [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "certificate user escaped the instance"
  if [[ "$ACTION" == "ssl-delete" ]]; then
    [[ "$EMAIL" == "-" ]] || fail "invalid certificate deletion"
  else
    [[ "$EMAIL" =~ ^[^[:space:]@]+@[^[:space:]@]+\.[^[:space:]@]+$ ]] || fail "invalid ACME email"
  fi
elif [[ "$ACTION" == "php-profile-remove" ]]; then
  [[ $# -eq 1 && "$1" =~ ^i${INSTANCE_HEX:0:12}-p[1-9][0-9]*$ ]] || fail "invalid PHP profile removal"
elif [[ "$ACTION" == "access-remove" || "$ACTION" == "access-sync" || "$ACTION" == "access-stage-prepare" ]]; then
  if [[ "$ACTION" == "access-sync" ]]; then
    [[ $# -eq 6 ]] || fail "invalid access sync argument count"
    for access_flag in "${@:3}"; do [[ "$access_flag" == "0" || "$access_flag" == "1" ]] || fail "invalid access flag"; done
  else
    [[ $# -eq 2 ]] || fail "invalid access removal argument count"
  fi
  SITE_USER="$1"; DOCUMENT_ROOT="$2"
  [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "access user escaped the instance"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/"* && "$DOCUMENT_ROOT" != *".."* && "$DOCUMENT_ROOT" != *'\'* ]] || fail "access root escaped the account home"
  DOMAIN="${DOCUMENT_ROOT##*/}"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/$DOMAIN" && "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid access site root"
  [[ ! -L "$DOCUMENT_ROOT" ]] || fail "access site root is a symlink"
elif [[ "$ACTION" == "ownership-fix" || "$ACTION" == "ownership-sync-path" || "$ACTION" == "ownership-sync-tree" || "$ACTION" == "file-permissions-set" ]]; then
  if [[ "$ACTION" == "ownership-fix" ]]; then [[ $# -eq 3 ]] || fail "invalid ownership argument count"; elif [[ "$ACTION" == "file-permissions-set" ]]; then [[ $# -eq 5 ]] || fail "invalid permission argument count"; else [[ $# -eq 4 ]] || fail "invalid ownership argument count"; fi
  DOMAIN="$1"; DOCUMENT_ROOT="$2"; SITE_USER="$3"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid ownership domain"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/$DOMAIN" && -d "$DOCUMENT_ROOT" && ! -L "$DOCUMENT_ROOT" ]] || fail "invalid ownership site root"
  [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "ownership user escaped the instance"
  if [[ "$ACTION" != "ownership-fix" ]]; then
    TARGET="$4"
    [[ "$TARGET" == "$DOCUMENT_ROOT" || "$TARGET" == "$DOCUMENT_ROOT/"* ]] || fail "ownership target escaped the site"
    [[ "$TARGET" != *".."* && "$TARGET" != *'\\'* && -e "$TARGET" && ! -L "$TARGET" ]] || fail "invalid ownership target"
    RESOLVED_ROOT="$(realpath -e -- "$DOCUMENT_ROOT")"
    RESOLVED_TARGET="$(realpath -e -- "$TARGET")"
    [[ "$RESOLVED_TARGET" == "$RESOLVED_ROOT" || "$RESOLVED_TARGET" == "$RESOLVED_ROOT/"* ]] || fail "ownership target follows a link outside the site"
    if [[ "$ACTION" == "file-permissions-set" ]]; then
      [[ "$TARGET" != "$DOCUMENT_ROOT" && "$5" =~ ^[0-7]{3}$ ]] || fail "invalid file permission mode or root"
    fi
  fi
elif [[ "$ACTION" == "backup-create" || "$ACTION" == "backup-restore" || "$ACTION" == "backup-delete" ]]; then
  if [[ "$ACTION" == "backup-create" ]]; then [[ $# -eq 3 ]] || fail "invalid backup argument count"
  elif [[ "$ACTION" == "backup-restore" ]]; then [[ $# -eq 4 ]] || fail "invalid restore argument count"
  else [[ $# -eq 2 ]] || fail "invalid backup deletion argument count"; fi
  DOMAIN="$1"; DOCUMENT_ROOT="${2:-}"; TOKEN="${3:-}"
  if [[ "$ACTION" == "backup-delete" ]]; then DOCUMENT_ROOT="/home/$PANEL_USER/public_html/$DOMAIN"; TOKEN="$2"; fi
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid backup domain"
  [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/$DOMAIN" && -d "$DOCUMENT_ROOT" && ! -L "$DOCUMENT_ROOT" ]] || fail "backup root escaped the account"
  [[ "$TOKEN" =~ ^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$ ]] || fail "invalid backup token"
  if [[ "$ACTION" == "backup-restore" ]]; then
    [[ "$4" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "restore user escaped the instance"
  fi
elif [[ "$ACTION" == "git-deploy" || "$ACTION" == "git-preview" || "$ACTION" == "git-preview-file" || "$ACTION" == "git-remove" || "$ACTION" == "git-key-public" || "$ACTION" == "git-key-generate" ]]; then
  if [[ "$ACTION" == "git-deploy" ]]; then [[ $# -eq 7 ]] || fail "invalid Git argument count"
  elif [[ "$ACTION" == "git-preview" ]]; then [[ $# -eq 6 ]] || fail "invalid Git argument count"
  elif [[ "$ACTION" == "git-preview-file" ]]; then [[ $# -eq 8 ]] || fail "invalid Git argument count"
  elif [[ "$ACTION" == "git-remove" ]]; then [[ $# -eq 1 ]] || fail "invalid Git argument count"
  else [[ $# -eq 2 ]] || fail "invalid Git argument count"; fi
  DOMAIN="$1"
  [[ "$DOMAIN" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]] || fail "invalid Git domain"
  if [[ "$ACTION" == "git-deploy" || "$ACTION" == "git-preview" || "$ACTION" == "git-preview-file" ]]; then
    DOCUMENT_ROOT="$2"; REPOSITORY_URL="$3"; BRANCH="$4"; SITE_USER="$5"; ACCESS_MODE="$6"
    [[ "$DOCUMENT_ROOT" == "/home/$PANEL_USER/public_html/$DOMAIN" && -d "$DOCUMENT_ROOT" && ! -L "$DOCUMENT_ROOT" ]] || fail "Git root escaped the account"
    [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "Git user escaped the instance"
    [[ "$REPOSITORY_URL" =~ ^https://(github\.com|gitlab\.com|bitbucket\.org)/[A-Za-z0-9_.-]+(/[A-Za-z0-9_.-]+){1,5}(\.git)?$ ]] || fail "invalid Git repository"
    [[ "$BRANCH" =~ ^[A-Za-z0-9][A-Za-z0-9._/-]{0,127}$ && "$BRANCH" != *..* && "$BRANCH" != */ && "$BRANCH" != *'@{'* ]] || fail "invalid Git branch"
    [[ "$ACCESS_MODE" == public || "$ACCESS_MODE" == private ]] || fail "invalid Git access mode"
    if [[ "$ACTION" == "git-deploy" || "$ACTION" == "git-preview-file" ]]; then [[ "$7" =~ ^[a-f0-9]{40}$ ]] || fail "invalid Git commit"; fi
    if [[ "$ACTION" == "git-preview-file" ]]; then [[ -n "$8" && ${#8} -le 4096 ]] || fail "invalid Git review path"; fi
  elif [[ "$ACTION" == "git-key-public" || "$ACTION" == "git-key-generate" ]]; then
    SITE_USER="$2"
    [[ "$SITE_USER" =~ ^xps${INSTANCE_HEX:0:6}[a-z0-9]{9,20}$ ]] || fail "Git key user escaped the instance"
  fi
elif [[ "$ACTION" == database-engine-status ]]; then
  [[ $# -eq 1 && "$1" =~ ^(mariadb|postgresql|mongodb|adminer)$ ]] || fail "invalid database engine"
elif [[ "$ACTION" == database-remote-sync ]]; then
  [[ $# -eq 0 ]] || fail "invalid remote database sync"
elif [[ "$ACTION" == codex-auth-start || "$ACTION" == codex-auth-status || "$ACTION" == codex-auth-logout || "$ACTION" == codex-install-start || "$ACTION" == codex-install-status ]]; then
  [[ $# -eq 0 ]] || fail "invalid Codex authentication arguments"
elif [[ "$ACTION" == codex-job-start ]]; then
  [[ $# -eq 3 ]] || fail "invalid Codex job arguments"
  [[ "$1" == "/home/$PANEL_USER/public_html" || "$1" == "/home/$PANEL_USER/public_html/"* ]] || fail "Codex workspace escaped the account"
  [[ "$2" =~ ^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$ ]] || fail "invalid Codex job ID"
  [[ "$3" == new || "$3" =~ ^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$ ]] || fail "invalid Codex thread ID"
elif [[ "$ACTION" == codex-job-status ]]; then
  [[ $# -eq 1 && "$1" =~ ^[a-f0-9]{8}-[a-f0-9]{4}-[1-8][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$ ]] || fail "invalid Codex job ID"
elif [[ "$ACTION" == database-export-remove ]]; then
  [[ $# -eq 1 && "$1" =~ ^[a-f0-9]{32}$ ]] || fail "invalid export token"
else
  if [[ "$ACTION" == database-remote-create || "$ACTION" == database-remote-remove || "$ACTION" == database-export ]]; then [[ $# -eq 4 ]] || fail "invalid database argument count"; else [[ $# -eq 3 ]] || fail "invalid database argument count"; fi
  DB_PREFIX="xp_${INSTANCE_HEX:0:6}_"
  [[ "$1" =~ ^(mariadb|postgresql|mongodb)$ ]] || fail "invalid database engine"
  [[ "$2" =~ ^[a-z0-9_]{1,64}$ && "$2" == "$DB_PREFIX"* ]] || fail "database escaped the instance"
  [[ "$3" =~ ^[a-z0-9_]{1,32}$ && "$3" == "$DB_PREFIX"* ]] || fail "database user escaped the instance"
  if [[ "$ACTION" == database-export ]]; then
    [[ "$4" =~ ^[a-f0-9]{32}$ ]] || fail "invalid export token"
  elif [[ $# -eq 4 ]]; then
    [[ "$4" =~ ^([0-9]{1,3}\.){3}[0-9]{1,3}$ ]] || fail "invalid remote address"
  fi
fi

if [[ "$ACTION" == "access-stage-prepare" ]]; then
  for access_path in "$INSTANCE_ROOT/storage" "$INSTANCE_ROOT/storage/app" "$INSTANCE_ROOT/storage/app/access" "$INSTANCE_ROOT/storage/app/access/$SITE_USER"; do
    [[ ! -L "$access_path" ]] || fail "access staging directory is a symlink"
    if [[ -e "$access_path" ]]; then
      [[ -d "$access_path" ]] || fail "access staging path is not a directory"
      access_owner="$(stat -c %U -- "$access_path")"
      [[ "$access_owner" == root || "$access_owner" == "$PANEL_USER" ]] || fail "access staging has an unexpected owner"
    fi
    install -d -m 0750 -o "$PANEL_USER" -g "$PANEL_USER" "$access_path"
    chown "$PANEL_USER:$PANEL_USER" "$access_path"
    chmod 0750 "$access_path"
  done
  exit 0
fi

if [[ "$ACTION" == database-create || "$ACTION" == database-remove ]]; then
  bash "$RELEASE_PATH/scripts/xpanel-site-helper.sh" "$ACTION" "$@"
  # Host removes its SQLite catalog row after this broker call returns. A
  # reconciliation here would still measure the deleted PostgreSQL database
  # and turn an otherwise successful delete into an error.
  if [[ "$ACTION" == database-create ]]; then
    marker_root="/etc/xpanel-vps/instances/$UUID"
    if [[ -f "$marker_root/project-quota-applied" ]]; then project_id="$(<"$marker_root/project-quota-applied")"; else project_id=100000; fi
    bash "$(dirname "${BASH_SOURCE[0]}")/xpanel-project-quota.sh" reconcile-total "$UUID" "$PANEL_USER" "$project_id" >/dev/null
  fi
  exit 0
fi

exec bash "$RELEASE_PATH/scripts/xpanel-site-helper.sh" "$ACTION" "$@"
