#!/usr/bin/env bash
# Deploy or roll back the production stack. Runs ON the production server.
# Jenkins calls it over SSH; in an emergency (Jenkins down) a person can run the SAME script
# by hand ("break-glass"), so both paths do exactly the same steps.
#
#   ./deploy.sh deploy   <tag>              # e.g. sha-1a2b3c4: backup DB -> migrate -> switch -> health check
#   ./deploy.sh rollback [<tag>|previous]   # switch to an older image only: NO migrations, NO down()
#   ./deploy.sh seed                        # ONCE, on an empty database: demo accounts and data
#   ./deploy.sh status
#
# Files next to this script: compose.prod.yaml, .env (production secrets),
# and the state it keeps: current_tag, previous_tag, releases.log, backups/
#
# Why a rollback never touches the database: migrations are written backward compatible
# (expand -> contract), so the previous version still works with the newer schema.
set -euo pipefail

cd "$(dirname "$0")"
ACTION=${1:?usage: deploy.sh deploy <tag> | rollback [<tag>|previous] | seed | status}
TAG=${2:-previous}
COMPOSE="docker compose -f compose.prod.yaml"
HEALTH_TRIES=${HEALTH_TRIES:-30}       # x 2 s
KEEP_BACKUPS=${KEEP_BACKUPS:-10}

log() { echo "[deploy $(date -u +%FT%TZ)] $*"; }
current() { cat current_tag 2>/dev/null || true; }
previous() { cat previous_tag 2>/dev/null || true; }

# Only one deploy/rollback at a time (also blocks a manual run while Jenkins is deploying)
exec 9>.deploy.lock
flock -n 9 || { log "another deploy is running"; exit 1; }

# Switch the running app to $1 and wait until /up answers (Laravel's health route).
# The web container calls the app through nginx, so this checks nginx + PHP-FPM + Laravel boot.
switch_to() {
    APP_TAG=$1 $COMPOSE up -d --remove-orphans app web
    for _ in $(seq 1 "$HEALTH_TRIES"); do
        if APP_TAG=$1 $COMPOSE exec -T web wget -qO- http://127.0.0.1/up >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    return 1
}

# Free the server's disk: keep only the images of current_tag and previous_tag.
# Older versions stay in the registry; a rollback to one of them pulls it again.
prune_images() {
    local keep img; keep=" $(current) $(previous) "
    docker image ls --format '{{.Repository}}:{{.Tag}}' \
      | grep -E '/course-registrations-(app|web):sha-' \
      | while read -r img; do
            case "$keep" in *" ${img##*:} "*) ;; *) docker image rm "$img" >/dev/null 2>&1 && log "removed old image $img" ;; esac
        done || true
}

# Mark the release on the Grafana dashboards (a vertical line "deploy: sha-a -> sha-b"), so
# "errors started right after this deploy" is visible at a glance -> roll back.
# Optional: only if GRAFANA_URL and GRAFANA_ANNOTATION_TOKEN are in .env. It NEVER fails a deploy.
env_value() { grep -E "^$1=" .env 2>/dev/null | tail -n 1 | cut -d= -f2- || true; }
annotate() {  # annotate <action> <tag> <text>
    local url token project text
    url=$(env_value GRAFANA_URL); token=$(env_value GRAFANA_ANNOTATION_TOKEN)
    [ -n "$url" ] && [ -n "$token" ] && command -v curl >/dev/null || return 0
    project=$(sed -n 's/^name: *\([A-Za-z0-9_-]*\).*/\1/p' compose.prod.yaml | head -n 1)
    text=$(printf '%s' "$3" | tr -cd 'A-Za-z0-9 ._:>()/-')   # keep the JSON below valid
    if curl -fsS --max-time 5 -o /dev/null -X POST "$url/api/annotations" \
         -H "Authorization: Bearer $token" -H "Content-Type: application/json" \
         -d "{\"tags\":[\"deploy\",\"$project\",\"action:$1\",\"$2\"],\"text\":\"$text\"}"; then
        log "marked '$1 $2' on the Grafana dashboards"
    else
        log "warning: could not add the Grafana annotation (the deploy itself is fine)"
    fi
}

record() {  # record <action> <new tag>
    local old; old=$(current)
    # After a rollback, "previous" keeps pointing to a known-good version, never to the bad one
    if [ "$1" = deploy ] && [ -n "$old" ] && [ "$old" != "$2" ]; then echo "$old" > previous_tag; fi
    echo "$2" > current_tag
    echo "$(date -u +%FT%TZ) $1 ${old:-none} -> $2 by ${DEPLOY_USER:-$USER}" >> releases.log
    annotate "$1" "$2" "$1: ${old:-none} -> $2 by ${DEPLOY_USER:-$USER}"
}

case "$ACTION" in
deploy)
    [ "$TAG" != previous ] || { log "deploy needs an explicit tag"; exit 1; }
    cur=$(current); log "deploying $TAG (current: ${cur:-none})"

    APP_TAG=$TAG $COMPOSE pull app web
    APP_TAG=$TAG $COMPOSE up -d --wait mysql

    # 1. Backup before any schema change. A restore is the LAST resort (it loses newer writes).
    mkdir -p backups
    backup="backups/$(date -u +%Y%m%dT%H%M%SZ)-before-$TAG.sql.gz"
    APP_TAG=$TAG $COMPOSE exec -T mysql sh -c \
        'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines "$MYSQL_DATABASE"' \
        | gzip > "$backup"
    log "backup: $backup"
    ls -1t backups/*.sql.gz | tail -n +$((KEEP_BACKUPS + 1)) | xargs -r rm --

    # 2. Migrate with the NEW image, while the old version is still serving
    #    (that is why migrations must be backward compatible: expand -> contract).
    APP_TAG=$TAG $COMPOSE run --rm --no-deps app php artisan migrate --force

    # 3. Switch + verify. If the new version is unhealthy, go back to the old image automatically.
    if switch_to "$TAG"; then
        record deploy "$TAG"
        log "OK: $TAG is live"
        prune_images
    else
        old=$(current)
        log "FAILED: $TAG did not pass the health check"
        echo "$(date -u +%FT%TZ) deploy-failed $TAG by ${DEPLOY_USER:-$USER}" >> releases.log
        annotate deploy-failed "$TAG" "deploy-failed: $TAG did not pass the health check"
        APP_TAG=$TAG $COMPOSE logs --tail 50 app web || true
        if [ -n "$old" ]; then
            log "auto-rollback to $old (image only, the schema stays)"
            switch_to "$old" && record auto-rollback "$old"
        fi
        exit 1
    fi
    ;;
rollback)
    [ "$TAG" != previous ] || TAG=$(previous)
    [ -n "$TAG" ] || { log "no previous version recorded, pass a tag"; exit 1; }
    log "rolling back $(current) -> $TAG (no migrations run)"
    APP_TAG=$TAG $COMPOSE pull app web
    if switch_to "$TAG"; then
        record rollback "$TAG"
        log "OK: $TAG is live"
        prune_images
    else
        log "FAILED: $TAG is not healthy either, check the logs / restore a backup by hand"
        exit 1
    fi
    ;;
seed)
    # Demo data (database/seeders/DatabaseSeeder.php, no Faker needed) with the running version.
    # Safe to retry by mistake: the second run stops at the first duplicate e-mail (unique index).
    cur=$(current)
    [ -n "$cur" ] || { log "nothing deployed yet, run deploy first"; exit 1; }
    log "seeding demo data with $cur"
    APP_TAG=$cur $COMPOSE run --rm --no-deps app php artisan db:seed --force
    echo "$(date -u +%FT%TZ) seed $cur by ${DEPLOY_USER:-$USER}" >> releases.log
    log "OK: demo accounts created (password: \"password\")"
    ;;
status)
    echo "current:  $(current)"; echo "previous: $(previous)"; tail -n 10 releases.log 2>/dev/null || true
    ;;
*)
    echo "usage: deploy.sh deploy <tag> | rollback [<tag>|previous] | seed | status" >&2; exit 2
    ;;
esac
