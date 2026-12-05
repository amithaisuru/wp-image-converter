#!/bin/sh
# End-to-end test in Docker: WordPress + MySQL + WP-CLI.
# Usage (from repo root, Git Bash): sh tests/integration/run.sh
set -e
ROOT=$(cd "$(dirname "$0")/../.." && pwd -W 2>/dev/null || pwd)
NET=wpmig-test-net
DB=wpmig-test-db
WP=wpmig-test-wp
export MSYS_NO_PATHCONV=1

cleanup() {
	docker rm -f "$WP" "$DB" >/dev/null 2>&1 || true
	docker network rm "$NET" >/dev/null 2>&1 || true
	docker volume rm wpmig-test-html >/dev/null 2>&1 || true
}
cleanup
trap cleanup EXIT

docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" \
	-e MYSQL_ROOT_PASSWORD=root -e MYSQL_ROOT_HOST=% -e MYSQL_DATABASE=wp -e MYSQL_USER=wp -e MYSQL_PASSWORD=wp \
	mysql/mysql-server:8.0 >/dev/null

docker run -d --name "$WP" --network "$NET" --entrypoint sleep \
	-v wpmig-test-html:/var/www/html \
	-v "$ROOT/webp-migrator:/plugin-src:ro" \
	-v "$ROOT/tests/integration:/tests:ro" \
	wordpress:cli infinity >/dev/null

echo "Waiting for MySQL…"
for i in $(seq 1 60); do
	if docker exec "$DB" mysqladmin ping -uroot -proot --silent >/dev/null 2>&1; then break; fi
	sleep 2
done
sleep 5

X() { docker exec -w /var/www/html "$WP" "$@"; }
docker exec -u root "$WP" sh -c 'echo "memory_limit=1024M" > /usr/local/etc/php/conf.d/zz-test.ini'

X wp core download --quiet
X wp config create --dbname=wp --dbuser=wp --dbpass=wp --dbhost="$DB" --skip-check --quiet
X wp config set WP_DEBUG true --raw --quiet
X wp config set WP_DEBUG_LOG true --raw --quiet
X wp config set WP_DEBUG_DISPLAY false --raw --quiet
X wp core install --url=http://example.com --title=Test --admin_user=admin --admin_password=admin --admin_email=admin@example.com --skip-email --quiet
X sh -c 'cp -r /plugin-src wp-content/plugins/webp-migrator'
X wp plugin activate webp-migrator

X mkdir -p /tmp/img
X php /tests/make-images.php /tmp/img
JPG=$(X wp media import /tmp/img/photo.jpg --porcelain)
PNG=$(X wp media import /tmp/img/photo.png --porcelain)
GIF=$(X wp media import /tmp/img/logo.gif --porcelain)
ANIM=$(X wp media import /tmp/img/anim.gif --porcelain)
BANNER=$(X wp media import /tmp/img/banner.jpg --porcelain)
IDS="$JPG $PNG $GIF $ANIM $BANNER"
echo "Attachments: $IDS"
X wp eval-file /tests/fixtures.php $IDS
X cp /tmp/img/banner.jpg /tmp/img/skipme.jpg
SKIP=$(X wp media import /tmp/img/skipme.jpg --porcelain)
X wp eval-file /tests/extra.php exclude "$SKIP"

echo "== check"
X wp webp-migrator check
echo "== start + run (auto)"
X wp webp-migrator start --auto --yes
X wp webp-migrator run
X wp webp-migrator status
echo "== verify converted"
X wp eval-file /tests/verify.php converted $IDS | tee /tmp/wpmig-converted.txt

echo "== admin pages smoke test"
X wp eval-file /tests/admin-smoke.php | tee /tmp/wpmig-admin.txt

echo "== check-images (pixel comparison)"
X wp webp-migrator check-images
X wp eval-file /tests/extra.php pixels "$BANNER" | tee /tmp/wpmig-pixels.txt

echo "== trash"
X wp webp-migrator trash --yes
X wp eval-file /tests/verify.php trashed $IDS | tee /tmp/wpmig-trashed.txt
X wp eval-file /tests/extra.php excluded "$SKIP" | tee /tmp/wpmig-excluded.txt
X wp eval-file /tests/extra.php redirect "$BANNER" | tee /tmp/wpmig-redirect.txt

echo "== rollback photo.jpg"
X wp webp-migrator rollback "$JPG"
X wp eval-file /tests/verify.php rolledback $IDS | tee /tmp/wpmig-rolledback.txt

echo "== convert new uploads"
X wp option patch update wpmig_settings convert_uploads 1
X cp /tmp/img/banner.jpg /tmp/img/fresh.jpg
FRESH=$(X wp media import /tmp/img/fresh.jpg --porcelain)
X wp eval-file /tests/extra.php upload "$FRESH" | tee /tmp/wpmig-upload.txt

echo "== local encoding (tools/wpmig_local_encode.py)"
X wp option patch update wpmig_settings convert_uploads 0
X wp config set WP_ENVIRONMENT_TYPE local --quiet
X cp /tmp/img/photo.jpg /tmp/img/local.jpg
X cp /tmp/img/photo.png /tmp/img/local.png
LJPG=$(X wp media import /tmp/img/local.jpg --porcelain)
LPNG=$(X wp media import /tmp/img/local.png --porcelain)
APPPW=$(X wp user application-password create admin local-encoder --porcelain)
docker exec -d -w /var/www/html "$WP" php -S 0.0.0.0:8080
sleep 2
docker run --rm --network "$NET" -e WPMIG_APP_PASSWORD="$APPPW" -v "$ROOT/tools:/tools:ro" python:3.12-slim \
	sh -c "pip install -q --root-user-action=ignore pillow && python /tools/wpmig_local_encode.py --site http://$WP:8080 --user admin --only $LJPG,$LPNG,$JPG" \
	| tee /tmp/wpmig-local-encode.log
X wp eval-file /tests/extra.php precoded-before "$LJPG" "$LPNG" "$JPG" | tee /tmp/wpmig-precoded-before.txt
X wp webp-migrator start --yes
X wp webp-migrator run
X wp webp-migrator status
X wp webp-migrator cancel
X wp eval-file /tests/extra.php statuses "$LJPG" "$LPNG" "$JPG"
X wp webp-migrator start --auto --yes
X wp webp-migrator run
X wp eval-file /tests/extra.php precoded-after "$LJPG" "$LPNG" "$JPG" | tee /tmp/wpmig-precoded-after.txt

echo "== media usage"
X wp webp-migrator finish || true
X wp eval-file /tests/usage.php setup $IDS
X wp webp-migrator usage scan
X wp webp-migrator usage list --status=stray
X wp webp-migrator usage where "$JPG"
X wp eval-file /tests/usage.php verify $IDS "$LJPG" | tee /tmp/wpmig-usage.txt
X wp eval-file /tests/admin-smoke.php | tee /tmp/wpmig-admin-usage.txt

echo "== remove unused images, then restore them"
X wp eval-file /tests/usage.php prepare-remove $IDS
X wp webp-migrator usage remove --status=unused --yes
X wp eval '$u = wp_upload_dir(); echo file_exists( $u["basedir"] . "/2020/01/stray.jpg" ) ? "ok:   stray file kept when only Media Library images were removed\n" : "FAIL: stray file was removed together with Media Library images\n";' | tee /tmp/wpmig-keep-stray.txt
X wp webp-migrator usage remove --status=stray --yes
X wp eval-file /tests/usage.php removed $IDS | tee /tmp/wpmig-removed.txt
X wp eval-file /tests/admin-smoke.php | tee /tmp/wpmig-admin-removed.txt
for R in $(X cat /tmp/wpmig-removal-runs); do X wp webp-migrator usage restore "$R"; done
X wp eval-file /tests/usage.php restored $IDS | tee /tmp/wpmig-restored.txt
X wp eval-file /tests/usage.php edit-post $IDS
if X wp webp-migrator usage remove --status=stray --yes; then echo "FAIL: removal allowed after a post was edited"; else echo "ok:   removal blocked after a post was edited"; fi | tee /tmp/wpmig-stale.txt

echo "== PHP notices/warnings from the plugin"
X sh -c 'test -f wp-content/debug.log && grep -i "webp-migrator" wp-content/debug.log || echo "(none)"'

grep -h "checks," /tmp/wpmig-*.txt
if grep -q "FAIL" /tmp/wpmig-*.txt; then exit 1; fi
