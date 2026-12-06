#!/usr/bin/env bash
# Checks the .htaccess files on real Apache (php:8.4-apache, mod_rewrite + mod_headers, AllowOverride All),
# in both layouts: document root = public/ (correct) and document root = the whole project (the
# common cPanel mistake). Needs Docker. Usage: tests/apache/check.sh   (from the project root)
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
WORK="$(mktemp -d)"
trap 'docker rm -f psb-apache-a psb-apache-b >/dev/null 2>&1 || true; rm -rf "$WORK"' EXIT

# A copy of the project with a fake .env, a fake deploy state and a log, each holding a marker string.
rsync -a --exclude node_modules "$ROOT/" "$WORK/app/"
MARK="SECRET-MARKER-$RANDOM$RANDOM"
cat > "$WORK/app/.env" <<ENV
APP_ENV=production
APP_DEBUG=true
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
DB_CONNECTION=cms
CMS_DB_DRIVER=sqlite
CMS_DB_DATABASE=:memory:
CACHE_STORE=array
SESSION_DRIVER=array
LOG_CHANNEL=stderr
CLOUDFLARE_PAGES_DEPLOY_HOOK=https://example.invalid/$MARK
PUBLIC_API_BUILD_TOKEN=$MARK-0123456789abcdef
ENV
mkdir -p "$WORK/app/storage/app/private" "$WORK/app/storage/logs"
echo "{\"built\":\"$MARK\"}" > "$WORK/app/storage/app/private/deploy-state.json"
echo "$MARK" > "$WORK/app/storage/logs/laravel.log"
chmod -R a+rX "$WORK/app"; chmod -R a+rwX "$WORK/app/storage" "$WORK/app/bootstrap/cache"

start() { # name port docroot
  docker run -d --name "$1" -p "127.0.0.1:$2:80" -v "$WORK/app:/var/www/project" \
    -e APACHE_DOCUMENT_ROOT="$3" php:8.4-apache bash -c '
      a2enmod rewrite headers >/dev/null
      sed -ri "s!/var/www/html!${APACHE_DOCUMENT_ROOT}!g" /etc/apache2/sites-available/*.conf
      sed -ri "s!AllowOverride None!AllowOverride All!g" /etc/apache2/apache2.conf
      printf "<Directory /var/www/project>\n AllowOverride All\n Require all granted\n</Directory>\n" > /etc/apache2/conf-enabled/project.conf
      exec apache2-foreground' >/dev/null
}
start psb-apache-a 18081 /var/www/project/public
start psb-apache-b 18082 /var/www/project
sleep 4

fail=0
check() { # base path expected ("blocked" = 403 or 404); the marker must never appear in a body
  local out code ok
  out="$(curl -s -o /dev/stdout -w '\n%{http_code}' --path-as-is "http://127.0.0.1:$1$2")"
  code="${out##*$'\n'}"
  if [[ "$3" == blocked ]]; then [[ "$code" == 403 || "$code" == 404 ]] && ok=1 || ok=0; else [[ "$code" == "$3" ]] && ok=1 || ok=0; fi
  if [[ $ok == 0 ]] || grep -q "$MARK" <<<"$out"; then
    echo "FAIL  :$1$2 -> $code (expected $3$(grep -q "$MARK" <<<"$out" && echo ', LEAKED SECRET'))"; fail=1
  else
    echo "ok    :$1$2 -> $code"
  fi
}
for port in 18081 18082; do
  check $port /api/v1/health 200
  check $port /api/v1/public/settings 401
  for p in /.env /.env.example /.git/config /.git/HEAD /.htaccess /composer.json /composer.lock \
           /storage/logs/laravel.log /storage/app/private/deploy-state.json /vendor/autoload.php \
           /content/settings.json /config/site.php /docs/backend.md /README.md /artisan /phpunit.xml \
           /public/.htaccess /bootstrap/app.php /routes/api.php /tests/Pest.php; do
    check $port "$p" blocked
  done
done
# The stock Laravel trailing-slash rule would redirect this to //evil.example (open redirect).
code="$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' --path-as-is 'http://127.0.0.1:18081//evil.example/')"
[[ "$code" == 3* ]] && { echo "FAIL  open redirect: $code"; fail=1; } || echo "ok    no redirect for //evil.example/ ($code)"
# No 3xx anywhere: directories without a slash, odd slashes, real folders (mod_dir would add a slash).
for port in 18081 18082; do
  for p in /api /api/v1 /api/v1/ /api/v1/public /api/v1/public/ /api/v1/health/ /public /storage /vendor /content \
           '//evil.example' '//evil.example/' '/\\evil.example/' /api/v1/public/content/x/ '/api/v1//public/settings'; do
    code="$(curl -s -o /dev/null -w '%{http_code}' --path-as-is "http://127.0.0.1:$port$p")"
    [[ "$code" == 3* ]] && { echo "FAIL  :$port$p -> $code (a redirect)"; fail=1; } || echo "ok    :$port$p -> $code (no redirect)"
  done
done
# No version headers.
hdrs="$(curl -sI http://127.0.0.1:18081/api/v1/health)"
grep -qi '^x-powered-by' <<<"$hdrs" && { echo "FAIL  X-Powered-By sent"; fail=1; } || echo "ok    no X-Powered-By"
exit $fail
