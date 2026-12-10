#!/bin/sh
set -eu
case "${APP_STAND:-}" in ui|integrations) ;; *) echo 'Invalid APP_STAND' >&2; exit 1;; esac
# No worker, scheduler, outbox or inherited external admission is enabled here.
if env | grep -Eq '^(IPPHP_|APP_.*ADMISSION|APP_INTEGRATION_)'; then
  echo 'Unexpected external/admission environment' >&2; exit 1
fi
mkdir -p /opt/app/runtime/sessions /opt/app/runtime/logs /opt/app/runtime/tmp /opt/app/runtime/upload-tmp
chown -R www-data:www-data /opt/app/runtime
if [ "$APP_STAND" = ui ]; then
  renderer_root=/opt/app/artifacts/word-renderer
  if [ -L "$renderer_root" ] || [ -L /opt/app/artifacts ]; then
    echo 'Invalid Word renderer artifact directory' >&2
    exit 1
  fi
  install -d -o www-data -g www-data -m 0700 "$renderer_root"
fi
php /opt/app/bin/server-diagnostics.php --check
exec docker-php-entrypoint "$@"

