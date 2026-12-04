#!/usr/bin/env bash
# Deploy a verified Jiuxiang compatibility package. No action is taken by default.
set -Eeuo pipefail
umask 077
# Inherited tar exclusions must never silently omit hidden files from a backup.
unset TAR_OPTIONS GZIP

usage() {
    cat <<'USAGE'
Usage: bash upgrade_jiuxiang_app_backend.sh SITE [PHP_CONTAINER] [MYSQL_CONTAINER] [CONTAINER_SITE] [--check|--apply] [--full]
  Default: merge the SmartRoute score fix only into an installed App site.
  --full   Opt in to the complete App upgrade on compatible sites.
  --check  Verify the package and target; do not change the site (default).
  --apply  Back up the entire site and database, then deploy the listed files.

Examples:
  bash upgrade_jiuxiang_app_backend.sh /www/wwwroot/v2board --check
  bash upgrade_jiuxiang_app_backend.sh /www/wwwroot/v2board --apply
  bash upgrade_jiuxiang_app_backend.sh /opt/www/v2board php mariadb /var/www/v2board --check

The legacy MYSQL_CONTAINER argument is accepted for command-line compatibility.
Database access and backup use the target application's PDO configuration inside
the PHP environment, not a separately selected MySQL command/container.
USAGE
}

SCOPE=fix
LOCK_DIR=
MODE=check
MODE_SET=0
STEP=arguments
BACKUP_DIR=
TMP_WORK=
CONTAINER_WORK=
PHP_CONTAINER=
MUTATED=0
MAINTENANCE_STARTED=0

die() { printf 'ERROR: %s\n' "$*" >&2; exit 1; }
info() { printf '%s\n' "$*"; }
cleanup() {
    local rc=$?
    trap - EXIT
    if [[ -n "$LOCK_DIR" ]]; then rmdir -- "$LOCK_DIR" || true; fi
    if [[ -n "$CONTAINER_WORK" && "$CONTAINER_WORK" == /tmp/jiuxiang-upgrade.* ]]; then
        docker exec "$PHP_CONTAINER" rm -rf -- "$CONTAINER_WORK" >/dev/null 2>&1 || true
    fi
    if [[ -n "$TMP_WORK" && "${TMP_WORK##*/}" == jiuxiang-installer.* ]]; then
        rm -rf -- "$TMP_WORK" || true
    fi
    if (( rc != 0 )); then
        printf 'FAILED during %s. Deployment was not completed.\n' "$STEP" >&2
        if [[ -n "$BACKUP_DIR" ]]; then
            printf 'Backup location: %s\n' "$BACKUP_DIR" >&2
        fi
        if (( MUTATED )); then
            printf 'Site files/configuration may have changed. Restore from the backup manually before retrying; database changes are not automatically rolled back.\n' >&2
        fi
        if (( MAINTENANCE_STARTED )); then
            printf 'The site remains in maintenance mode. Bring it up only after recovery and verification.\n' >&2
        fi
    fi
    exit "$rc"
}
trap cleanup EXIT

if (( $# == 0 )); then usage; exit 2; fi
if [[ "$1" == --help || "$1" == -h ]]; then usage; exit 0; fi
TARGET_INPUT=$1
shift
POSITIONAL=()
while (( $# )); do
    case "$1" in
        --full) SCOPE=full ;;
        --check|--apply)
            (( MODE_SET == 0 )) || die 'Specify only one of --check or --apply.'
            MODE=${1#--}; MODE_SET=1 ;;
        --help|-h) usage; exit 0 ;;
        --*) die "Unknown option: $1" ;;
        *) POSITIONAL+=("$1") ;;
    esac
    shift
done
(( ${#POSITIONAL[@]} <= 3 )) || die 'Too many positional arguments.'
PHP_CONTAINER=${POSITIONAL[0]:-}
MYSQL_CONTAINER=${POSITIONAL[1]:-}
PHP_SITE=${POSITIONAL[2]:-}
[[ -z "$PHP_CONTAINER" || "$PHP_CONTAINER" =~ ^[a-zA-Z0-9][a-zA-Z0-9_.-]*$ ]] || die 'PHP_CONTAINER must be a Docker container name or ID.'
if [[ -n "$MYSQL_CONTAINER" ]]; then
    info 'Legacy MYSQL_CONTAINER argument accepted. Actual database checks and backup use the target application PDO connection.'
fi
[[ -n "$PHP_CONTAINER" || -z "$PHP_SITE" ]] || die 'CONTAINER_SITE requires PHP_CONTAINER.'

for executable in realpath sha256sum tar find stat install mktemp cp mv chmod chown tail mkdir gzip xargs cmp ln grep; do
    command -v "$executable" >/dev/null || die "Required command not found: $executable"
done
(( BASH_VERSINFO[0] >= 4 )) || die 'Bash 4 or newer is required.'
[[ -d "$TARGET_INPUT" && ! -L "$TARGET_INPUT" ]] || die 'SITE must be an existing real directory, not a symlink.'
TARGET=$(realpath -e -- "$TARGET_INPUT")
[[ "$TARGET" != / ]] || die 'The filesystem root cannot be a site.'
[[ -f "$TARGET/artisan" && -f "$TARGET/.env" ]] || die 'SITE must contain an installed application (artisan and .env).'
PACKAGE=$(cd -P -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
[[ "$PACKAGE" != "$TARGET" && "$PACKAGE" != "$TARGET/"* ]] || die 'Extract the package outside the target site.'
if [[ -n "$PHP_CONTAINER" ]]; then
    command -v docker >/dev/null || die 'Docker is required for PHP_CONTAINER.'
    [[ -n "$PHP_SITE" ]] || PHP_SITE=$TARGET
    [[ "$PHP_SITE" == /* && "$PHP_SITE" != / && "$PHP_SITE" != *$'\n'* ]] || die 'CONTAINER_SITE must be an absolute application path.'
    docker exec "$PHP_CONTAINER" test -f "$PHP_SITE/artisan" || die 'The PHP container site path is invalid.'
else
    command -v php >/dev/null || die 'PHP CLI is required.'
    PHP_SITE=$TARGET
fi

safe_relative() {
    local p=$1
    [[ -n "$p" && "$p" =~ ^[a-zA-Z0-9_./@+-]+$ && "$p" != /* && "$p" != */ && "$p" != *//* ]] || return 1
    [[ "/$p/" != */../* && "/$p/" != */./* ]]
}
no_symlink_components() {
    local base=$1 relative=$2 component current=$1
    local -a components
    IFS=/ read -r -a components <<< "$relative"
    for component in "${components[@]}"; do
        current="$current/$component"
        [[ ! -L "$current" ]] || die "Symlink path is not allowed: $current"
    done
}
protected_payload() {
    case "$1" in
        config/appclient.php|config/ip2region.php|config/smartroute.php) return 1 ;;
        config|config/*|artisan|public/assets/admin/custom.css) return 0 ;;
        .env|.env.*|.git|.git/*|vendor|vendor/*|composer.json|composer.lock|config/v2board.php|config/horizon.php|config/database.php|bootstrap/*) return 0 ;;
        storage/app/ip2region/v4.xdb|storage/app/ip2region/v6.xdb) return 1 ;;
        storage|storage/*) return 0 ;;
    esac
    return 1
}

STEP='package integrity verification'
[[ -f "$PACKAGE/checksums.sha256" && ! -L "$PACKAGE/checksums.sha256" ]] || die 'Missing checksums.sha256.'
declare -A CHECKED=()
while IFS= read -r line || [[ -n "$line" ]]; do
    [[ -n "$line" ]] || continue
    digest=${line:0:64}; marker=${line:64:2}; relative=${line:66}
    [[ "$digest" =~ ^[[:xdigit:]]{64}$ && ( "$marker" == '  ' || "$marker" == ' *' ) ]] || die 'Malformed checksum record.'
    safe_relative "$relative" || die "Unsafe checksum path: $relative"
    [[ "$relative" != checksums.sha256 && -z "${CHECKED[$relative]+present}" ]] || die "Duplicate or invalid checksum entry: $relative"
    no_symlink_components "$PACKAGE" "$relative"
    [[ -f "$PACKAGE/$relative" ]] || die "Missing package file: $relative"
    CHECKED[$relative]=1
done < "$PACKAGE/checksums.sha256"
for relative in upgrade_jiuxiang_app_backend.sh merge.php plan.php upgrade-helper.php manifest.json migrations.txt schema-contract.json composer-required.json README-UPGRADE.txt; do
    [[ -n "${CHECKED[$relative]+present}" ]] || die "Required file is not checksummed: $relative"
done
while IFS= read -r -d '' relative; do
    relative=${relative#./}
    safe_relative "$relative" || die "Unsafe package filename: $relative"
    [[ "$relative" == checksums.sha256 || -n "${CHECKED[$relative]+present}" ]] || die "Unlisted package file: $relative"
done < <(cd "$PACKAGE" && find . -type f -print0)
[[ -z "$(find "$PACKAGE" -type l -print -quit)" ]] || die 'Package symlinks are not supported.'
(cd "$PACKAGE" && sha256sum --check --strict --status checksums.sha256) || die 'Package checksum verification failed.'
info 'Package checksums verified.'

TMP_PARENT=$(realpath -e -- "${TMPDIR:-/tmp}")
[[ "$TMP_PARENT" != "$TARGET" && "$TMP_PARENT" != "$TARGET/"* && "$TARGET" != "$PACKAGE/"* ]] || die 'Unsafe working directory.'
TMP_WORK=$(mktemp -d "$TMP_PARENT/jiuxiang-installer.XXXXXX")
PHP_WORK=$TMP_WORK
if [[ "$MODE" == apply ]]; then
    mkdir -m 700 -- "${TARGET}.jiuxiang-upgrade.lock" || die 'Another upgrade is running, or a previous lock needs inspection.'
    LOCK_DIR="${TARGET}.jiuxiang-upgrade.lock"
fi
PHP_PACKAGE=$PACKAGE
if [[ -n "$PHP_CONTAINER" ]]; then
    CONTAINER_WORK=$(docker exec "$PHP_CONTAINER" mktemp -d /tmp/jiuxiang-upgrade.XXXXXX)
    [[ "$CONTAINER_WORK" =~ ^/tmp/jiuxiang-upgrade\.[a-zA-Z0-9]+$ ]] || die 'Invalid container temporary path.'
    PHP_PACKAGE=$CONTAINER_WORK
    PHP_WORK=$CONTAINER_WORK
    for relative in merge.php plan.php upgrade-helper.php manifest.json migrations.txt schema-contract.json composer-required.json; do
        docker cp "$PACKAGE/$relative" "$PHP_CONTAINER:$CONTAINER_WORK/$relative" >/dev/null
    done
fi
run_php() {
    if [[ -n "$PHP_CONTAINER" ]]; then docker exec "$PHP_CONTAINER" php "$@"; else php "$@"; fi
}
run_helper() { run_php "$PHP_PACKAGE/upgrade-helper.php" "$1" "--site=$PHP_SITE" "--package=$PHP_PACKAGE" "--scope=$SCOPE" "${@:2}"; }
run_artisan() {
    if [[ -n "$PHP_CONTAINER" ]]; then
        docker exec "$PHP_CONTAINER" sh -c 'umask 027; exec php "$@"' sh "$PHP_SITE/artisan" "$@"
    else
        (umask 027; php "$PHP_SITE/artisan" "$@")
    fi
}

if [[ -n "$PHP_CONTAINER" ]]; then
    STEP='Docker site mount verification'
    # Two valid-looking site paths may point at unrelated deployments. Require
    # the container site to resolve through an actual mount onto the host site.
    PHP_SITE=$(run_php -r '$p=realpath($argv[1]); if($p===false){exit(1);} echo $p;' "$PHP_SITE")
    docker inspect --format '{{json .Mounts}}' "$PHP_CONTAINER" > "$TMP_WORK/mounts.json"
    docker cp "$TMP_WORK/mounts.json" "$PHP_CONTAINER:$CONTAINER_WORK/mounts.json" >/dev/null
    mounted_host=$(run_php "$PHP_PACKAGE/plan.php" --site-mount "$CONTAINER_WORK/mounts.json" "$PHP_SITE")
    [[ -d "$mounted_host" && "$(realpath -e -- "$mounted_host")" == "$TARGET" ]] || die 'Host SITE and CONTAINER_SITE do not identify the same mounted application.'
fi

STEP='manifest and target path verification'
run_php -r '$m=json_decode(file_get_contents($argv[1]),true,512,JSON_THROW_ON_ERROR); if(($m["format"]??null)!==1 || !isset($m["files"]) || !is_array($m["files"]) || !$m["files"]) {fwrite(STDERR,"Invalid manifest\n");exit(1);} foreach($m["files"] as $f) {if(!is_string($f)||strpbrk($f,"\r\n")!==false){exit(1);} echo $f,"\n";}' "$PHP_PACKAGE/manifest.json" > "$TMP_WORK/files"
declare -A FILE_SET=()
FILES=()
while IFS= read -r relative || [[ -n "$relative" ]]; do
    safe_relative "$relative" || die "Unsafe manifest path: $relative"
    protected_payload "$relative" && die "Protected file cannot appear in payload: $relative"
    [[ -z "${FILE_SET[$relative]+present}" ]] || die "Duplicate manifest path: $relative"
    [[ -n "${CHECKED[payload/$relative]+present}" ]] || die "Payload is missing or unchecked: $relative"
    FILE_SET[$relative]=1
    FILES+=("$relative")
done < "$TMP_WORK/files"
(( ${#FILES[@]} > 0 )) || die 'The manifest has no files.'
for relative in "${!CHECKED[@]}"; do
    if [[ "$relative" == payload/* ]]; then
        [[ -n "${FILE_SET[${relative#payload/}]+present}" ]] || die "Payload file is not in manifest: $relative"
    fi
done
for relative in .env artisan config/v2board.php config/appclient.php config/horizon.php bootstrap/cache storage storage/framework/down storage/framework/cache storage/framework/views storage/framework/sessions storage/logs; do
    no_symlink_components "$TARGET" "$relative"
done
MIGRATIONS=()
declare -A MIGRATION_SET=()
while IFS= read -r relative || [[ -n "$relative" ]]; do
    [[ -n "$relative" && "$relative" != \#* ]] || continue
    safe_relative "$relative" || die 'Unsafe migration path.'
    [[ "$relative" == database/migrations/*.php && -n "${FILE_SET[$relative]+present}" ]] || die "Migration must be a listed payload PHP file: $relative"
    [[ -z "${MIGRATION_SET[$relative]+present}" ]] || die "Duplicate migration: $relative"
    MIGRATION_SET[$relative]=1
    MIGRATIONS+=("$relative")
done < "$PACKAGE/migrations.txt"
(( ${#MIGRATIONS[@]} > 0 )) || die 'No targeted migrations were provided.'

FIX_FILES=(
    "app/Services/SmartRoute/BehaviorTrustScorer.php"
    "app/Services/SmartRoute/TelemetryIngestService.php"
    "app/Http/Controllers/V1/Admin/SmartRouteController.php"
    "resources/views/admin/smart-route.blade.php"
    "database/migrations/2026_12_05_000001_add_smartroute_probe_review.php"
)
if [[ "$SCOPE" == fix ]]; then
    FILES=("${FIX_FILES[@]}")
    MIGRATIONS=("${FIX_FILES[4]}")
fi
declare -A SELECTED=()
snapshot_files() {
    local p
    (
        cd "$TARGET"
        for p in "${FILES[@]}"; do
            no_symlink_components "$TARGET" "$p"
            if [[ -e "$p" ]]; then
                [[ -f "$p" ]] || die "Not a regular file: $p"
                printf '%s\0' "$p"
            fi
        done | xargs -0 -r sha256sum --
    )
}
snapshot_config() {
    (
        cd "$TARGET"
        local p
        for p in .env .env.* config resources/rules resources/views/mail resources/lang public/assets/admin/custom.css; do
            [[ -e "$p" || -L "$p" ]] || continue
            no_symlink_components "$TARGET" "$p"
            [[ -z "$(find "$p" -type l -print -quit)" ]] || die "External configuration or template symlinks at $p. Back up and deploy separately."
            find "$p" -type f -print0
        done | xargs -0 -r sha256sum --
    )
}
for relative in "${FILES[@]}"; do
    [[ -n "${FILE_SET[$relative]+present}" ]] || die "Required payload is missing: $relative"
    SELECTED[$relative]=1
done
snapshot_files > "$TMP_WORK/before.sha256"
snapshot_config > "$TMP_WORK/config.sha256"
[[ -s "$TMP_WORK/config.sha256" ]] || die 'Cannot snapshot configuration.'
[[ -z "$(find "$TARGET/bootstrap/cache" -type l -print -quit)" ]] || die 'Cache symlinks are not supported.'
STEP='read-only application preflight'
run_helper preflight
STEP='brand-specific file planning'
SOURCE="$PACKAGE/payload"
if [[ "$SCOPE" == fix ]]; then
    if [[ -n "$PHP_CONTAINER" ]]; then
        mkdir "$TMP_WORK/payload"
        (cd "$PACKAGE/payload"; cp --parents -- "${FIX_FILES[@]}" "$TMP_WORK/payload/")
        docker cp "$TMP_WORK/payload" "$PHP_CONTAINER:$CONTAINER_WORK/payload" >/dev/null
        docker cp "$PACKAGE/reference" "$PHP_CONTAINER:$CONTAINER_WORK/reference" >/dev/null
    fi
    run_php "$PHP_PACKAGE/merge.php" "--site=$PHP_SITE" "--package=$PHP_PACKAGE" "--output=$PHP_WORK/merged"
    if [[ -n "$PHP_CONTAINER" ]]; then
        docker cp "$PHP_CONTAINER:$CONTAINER_WORK/merged" "$TMP_WORK/merged" >/dev/null
    fi
    SOURCE="$TMP_WORK/merged"
fi
run_php "$PHP_PACKAGE/plan.php" "$PHP_SITE" "$PHP_PACKAGE" "$SCOPE" "$PHP_WORK" > "$TMP_WORK/plan"
declare -A ORIGINAL=() EXPECTED=()
WRITE_FILES=()
while read -r action before after relative; do
    safe_relative "$relative" || die 'Invalid plan path.'
    [[ -n "${SELECTED[$relative]+present}" && -z "${ORIGINAL[$relative]+present}" ]] || die 'Plan/manifest mismatch.'
    [[ "$after" =~ ^[a-f0-9]{64}$ && ( "$before" == - || "$before" =~ ^[a-f0-9]{64}$ ) ]] || die 'Invalid plan hash.'
    ORIGINAL[$relative]=$before
    EXPECTED[$relative]=$after
    case "$action" in
        write)
            case "$relative" in
                config/*|resources/rules/*|resources/views/mail/*|resources/lang/*|storage/*|database/schema/app-smartroute-settings.json)
                    [[ "$before" == - ]] || die "Cannot replace site configuration: $relative" ;;
            esac
            WRITE_FILES+=("$relative")
            echo "Plan: $relative" ;;
        keep) EXPECTED[$relative]=$before ;;
        *) die 'Invalid file plan.' ;;
    esac
    printf '%s  %s\n' "${EXPECTED[$relative]}" "$relative" >> "$TMP_WORK/after.sha256"
done < "$TMP_WORK/plan"
[[ ${#ORIGINAL[@]} == ${#FILES[@]} ]] || die 'Incomplete plan.'
info "Scope=$SCOPE; files to write: ${#WRITE_FILES[@]}; existing configuration stays in place."
if (( ${#WRITE_FILES[@]} == 0 )); then
    if run_helper current; then
        info 'ALREADY CURRENT: no deployment, backup or service restart needed.'
        exit 0
    else
        rc=$?
        [[ $rc == 10 ]] || die 'Existing files do not match the installed database contract.'
    fi
fi
if [[ "$MODE" == check ]]; then
    info "CHECK PASSED. No changes made. Use --apply with the same scope in a maintenance window."
    exit 0
fi

STEP='complete site backup'
BACKUP_DIR=$(mktemp -d "${TARGET}_jiuxiang_app_backend_backup_$(date +%Y%m%d_%H%M%S).XXXXXX")
chmod 700 "$BACKUP_DIR"
info "Backup location: $BACKUP_DIR"
tar -czpf "$BACKUP_DIR/site-files.tar.gz" -C "$TARGET" .
gzip -t "$BACKUP_DIR/site-files.tar.gz"
tar -tzf "$BACKUP_DIR/site-files.tar.gz" >/dev/null
cp -- "$PACKAGE/manifest.json" "$TMP_WORK/plan" "$TMP_WORK/config.sha256" "$TMP_WORK/before.sha256" "$TMP_WORK/after.sha256" "$BACKUP_DIR/"
STEP='complete database backup'
PHP_BACKUP=$BACKUP_DIR
[[ -z "$PHP_CONTAINER" ]] || PHP_BACKUP=$CONTAINER_WORK
run_helper backup-database "--output=$PHP_BACKUP/database.sql" "--settings-snapshot=$PHP_BACKUP/settings.json"
if [[ -n "$PHP_CONTAINER" ]]; then
    for f in database.sql settings.json; do docker cp "$PHP_CONTAINER:$CONTAINER_WORK/$f" "$BACKUP_DIR/$f" >/dev/null; done
fi
[[ -s "$BACKUP_DIR/settings.json" && -s "$BACKUP_DIR/database.sql" ]] || die 'Backup is incomplete.'
[[ "$(tail -n 1 "$BACKUP_DIR/database.sql")" == '-- JIUXIANG_BACKUP_COMPLETE' ]] || die 'Incomplete SQL dump.'
(
    cd "$BACKUP_DIR"
    chmod 600 ./*
    sha256sum site-files.tar.gz database.sql settings.json config.sha256 before.sha256 after.sha256 plan manifest.json > SHA256SUMS
    sha256sum -c --strict --status SHA256SUMS
)
info 'Verified backups. Site files and database are private. Do not publish this directory.'
STEP='checking for concurrent edits'
snapshot_files > "$TMP_WORK/recheck.sha256"
cmp -s "$TMP_WORK/before.sha256" "$TMP_WORK/recheck.sha256" || die 'Site changed during planning/backup.'
(cd "$TARGET"; sha256sum --check --strict --status "$TMP_WORK/config.sha256") || die 'Site configuration changed.'

STEP='entering maintenance mode'
if [[ ! -f "$TARGET/storage/framework/down" ]]; then
    run_artisan down
    MAINTENANCE_STARTED=1
fi
# Do not run "up" on a site already under maintenance.
HAS_HORIZON=0
run_artisan list --raw > "$TMP_WORK/commands"
if grep -q '^horizon:terminate[[:space:]]' "$TMP_WORK/commands"; then
    HAS_HORIZON=1
    run_artisan horizon:terminate
fi
MUTATED=1
write_target() {
    local relative=$1 parent current component destination stage
    local -a components
    no_symlink_components "$TARGET" "$relative"
    parent=${relative%/*}
    current=$TARGET
    IFS=/ read -r -a components <<< "$parent"
    for component in "${components[@]}"; do
        next="$current/$component"
        if [[ ! -d "$next" ]]; then
            install -d -m 0755 -- "$next"
            chown --reference="$current" -- "$next"
        fi
        current=$next
    done
    destination="$TARGET/$relative"
    stage=$(mktemp "${destination}.jiuxiang-XXXXXX")
    cp -- "$SOURCE/$relative" "$stage"
    local sum
    sum=$(sha256sum < "$stage")
    [[ "${sum:0:64}" == "${EXPECTED[$relative]}" ]] || die "Staged content changed: $relative"
    if [[ "${ORIGINAL[$relative]}" == - ]]; then
        chmod 0644 "$stage"
        chown --reference="$current" -- "$stage"
        # Never clobber a newly created local config even if a concurrent writer appeared.
        ln -T -- "$stage" "$destination"
        rm -- "$stage"
    else
        sum=$(sha256sum < "$destination")
        [[ "${sum:0:64}" == "${ORIGINAL[$relative]}" ]] || die "Site changed: $relative"
        chown --reference="$destination" -- "$stage"
        chmod --reference="$destination" -- "$stage"
        mv -fT -- "$stage" "$destination"
    fi
}
STEP='targeted schema and application changes'
if [[ "$SCOPE" == fix ]]; then
    migration=${MIGRATIONS[0]}
    if [[ "${ORIGINAL[$migration]}" != "${EXPECTED[$migration]}" ]]; then write_target "$migration"; fi
    run_artisan migrate "--path=$migration" --force
    for relative in "${WRITE_FILES[@]}"; do
        if [[ "$relative" != "$migration" ]]; then write_target "$relative"; fi
    done
else
    for relative in "${WRITE_FILES[@]}"; do write_target "$relative"; done
    cache="$TARGET/bootstrap/cache/config.php"
    if [[ -f "$cache" ]]; then
        metadata=$(stat -c '%u:%g:%a' -- "$cache")
        run_artisan config:cache
        IFS=: read -r uid gid permissions <<< "$metadata"
        chown "$uid:$gid" -- "$cache"
        chmod "$permissions" -- "$cache"
    fi
    run_artisan route:clear
    for relative in "${MIGRATIONS[@]}"; do run_artisan migrate "--path=$relative" --force; done
fi
run_artisan view:clear
STEP='verifying files, original site settings and database'
(cd "$TARGET"; sha256sum --check --strict --status "$TMP_WORK/after.sha256" && sha256sum --check --strict --status "$TMP_WORK/config.sha256") || die 'Deployed files or protected settings failed verification.'
run_helper verify "--settings-snapshot=$PHP_BACKUP/settings.json"
if (( HAS_HORIZON )); then run_artisan horizon:terminate; fi
if (( MAINTENANCE_STARTED )); then
    STEP='leaving maintenance mode'
    run_artisan up
    MAINTENANCE_STARTED=0
fi
info "DEPLOYMENT COMPLETED ($SCOPE). Backup: $BACKUP_DIR"
info 'Restart site PHP-FPM/Webman if needed. Confirm workers, next hourly score and live App routes.'
