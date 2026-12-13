#!/usr/bin/env bash
# Run with sudo after configuring .env. Installs a release, smoke-tests, then enables cron.
set -euo pipefail
project_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
if [[ "${EUID}" -ne 0 ]]; then
    echo "Run: sudo bash ${project_dir}/scripts/deploy_local.sh" >&2
    exit 1
fi
web_root=/var/www/html/FiberAssist
cron_file=/etc/cron.d/fiberassist-notifications
release_id="$(TZ=Asia/Jakarta date +%Y%m%d-%H%M%S)-$$"
release_dir="/var/lib/fiberassist/releases/${release_id}"
backup_dir="/var/backups/fiberassist/${release_id}"
env_source="${project_dir}/.env"
# Preserve a previously deployed configuration; initial legacy deployment has no .env.
if [[ -f "${web_root}/.env" ]]; then env_source="${web_root}/.env"; fi
[[ -f "$env_source" ]] || { echo 'Missing .env configuration.' >&2; exit 1; }
# Validate before changing the current website. Never output secrets.
/usr/bin/php -r 'require $argv[1]."/src/config/env.php"; $_ENV=[]; foreach (["WA_APP_SECRET","WA_ACCESS_TOKEN","WA_WEBHOOK_VERIFY_TOKEN","DB_NAME"] as $key) { putenv($key); unset($_SERVER[$key]); } loadEnv($argv[2]); foreach (["WA_APP_SECRET","WA_ACCESS_TOKEN","WA_WEBHOOK_VERIFY_TOKEN","DB_NAME"] as $key) { $value=env($key, ""); if (!$value || str_starts_with($value,"your_")) { fwrite(STDERR,"Configure ".$key." in .env before deployment.\n"); exit(1); } }' "$project_dir" "$env_source"
apache2ctl -t
apache2ctl -M 2>/dev/null | grep -q rewrite_module || { echo 'Apache rewrite_module is required.' >&2; exit 1; }
install -d -m 0755 /var/lib/fiberassist/releases
install -d -m 0700 /var/backups/fiberassist "$backup_dir"
install -d -m 0755 "$release_dir" "$release_dir/scripts"
cp -a "$project_dir/src" "$project_dir/public" "$project_dir/database" "$release_dir/"
cp "$project_dir/.htaccess" "$project_dir/index.php" "$release_dir/"
for file in process_notifications.php check_whatsapp.php migrate_notifications.php smoke_deployment.php; do
    cp "$project_dir/scripts/$file" "$release_dir/scripts/"
done
install -m 0640 "$env_source" "$release_dir/.env"
chown -R root:www-data "$release_dir"
find "$release_dir" -type d -exec chmod 0755 {} +
find "$release_dir" -type f ! -name .env -exec chmod 0644 {} +
install -d -o www-data -g www-data -m 0750 "$release_dir/logs"
if [[ -d "$web_root/logs" ]]; then
    cp -a "$web_root/logs/." "$release_dir/logs/"
    chown -R www-data:www-data "$release_dir/logs"
    find "$release_dir/logs" -type f -exec chmod 0640 {} +
fi
if [[ -e "$cron_file" ]]; then cp -a "$cron_file" "$backup_dir/cron.previous"; fi
/usr/bin/php "$release_dir/scripts/migrate_notifications.php"
runuser -u www-data -- /usr/bin/php "$release_dir/scripts/process_notifications.php" --check
# Pause only the task's existing cron file during activation; all other schedules stay intact.
if [[ -e "$cron_file" ]]; then rm -- "$cron_file"; fi
switched=0
rollback() {
    status=$?
    trap - ERR
    if [[ "$switched" = 1 ]]; then
        if [[ -L "$web_root" && "$(readlink "$web_root")" = "$release_dir" ]]; then rm -- "$web_root"; fi
        if [[ -e "$backup_dir/web.previous" || -L "$backup_dir/web.previous" ]]; then mv -- "$backup_dir/web.previous" "$web_root"; fi
    fi
    if [[ -e "$backup_dir/cron.previous" ]]; then cp -a "$backup_dir/cron.previous" "$cron_file"; else rm -f -- "$cron_file"; fi
    apache2ctl graceful >/dev/null 2>&1 || true
    echo "Deployment failed; previous website restored. Backup: ${backup_dir}" >&2
    exit "$status"
}
trap rollback ERR
if [[ -e "$web_root" || -L "$web_root" ]]; then mv -- "$web_root" "$backup_dir/web.previous"; fi
switched=1
ln -s "$release_dir" "$web_root"
apache2ctl graceful
runuser -u www-data -- /usr/bin/php "$release_dir/scripts/smoke_deployment.php"
cron_tmp="$(mktemp /etc/cron.d/.fiberassist-notifications.XXXXXX)"
cat > "$cron_tmp" <<'CRON'
# FiberAssist notification retry worker. Managed by scripts/deploy_local.sh.
SHELL=/bin/bash
PATH=/usr/bin:/bin
* * * * * www-data /usr/bin/php /var/www/html/FiberAssist/scripts/process_notifications.php >> /var/www/html/FiberAssist/logs/notifications.log 2>&1
CRON
chown root:root "$cron_tmp"
chmod 0644 "$cron_tmp"
mv -- "$cron_tmp" "$cron_file"
systemctl enable --now cron >/dev/null
trap - ERR
printf 'Deployment active: %s\nBackup: %s\nCron: %s\n' "$release_dir" "$backup_dir" "$cron_file"
echo 'Check template approval: sudo -u www-data php /var/www/html/FiberAssist/scripts/check_whatsapp.php'
