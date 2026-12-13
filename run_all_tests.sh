#!/bin/bash
# Local regression checks. Database tests use a disposable schema and mock all sends.
set -euo pipefail
cd "$(dirname "$0")"
while IFS= read -r -d '' file; do
    php -l "$file" >/dev/null
done < <(rg --files -0 src scripts tests -g '*.php')
node --check public/dashboard/js/app.js
node --check public/chat/js/app.js
node tests/dashboard_notifications.test.js
php tests/notification_regression.php
echo 'All syntax and notification regression checks passed. No WhatsApp messages sent.'
