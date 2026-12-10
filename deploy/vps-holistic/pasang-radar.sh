#!/usr/bin/env bash
# Pemasangan Holistic Artist Radar di VPS Holistic (Ubuntu). Dijalankan SEKALI oleh admin server (root):
#   sudo bash deploy/vps-holistic/pasang-radar.sh
# Aman diulang. Tidak menyentuh /opt/holistic, PM2, atau database aplikasi Holistic lain.
# Yang dipasang: paket PHP (CLI + FPM, sqlite, curl, mbstring, zip), user sistem "radar",
# kode di /opt/holistic-radar, pool PHP-FPM sendiri, situs nginx, dan crontab user radar.
set -euo pipefail
DOMAIN="${DOMAIN:-radar.holisticecosystem.id}"
REPO="${REPO:-https://github.com/oddieyuvan/holistic-artist-radar.git}"
BRANCH="${BRANCH:-main}"
OWNER_EMAIL="${OWNER_EMAIL:-}"
DIR=/opt/holistic-radar
HERE="$(cd "$(dirname "$0")" && pwd)"

[ "$(id -u)" = 0 ] || { echo "Jalankan dengan sudo/root."; exit 1; }
[ -f "$DIR/config.php" ] || [[ "$OWNER_EMAIL" == *@* ]] || { echo "Isi email koordinator utama: sudo OWNER_EMAIL=nama@email.com bash $0"; exit 1; }

echo "== 1. Paket PHP"
apt-get update -qq
apt-get install -y -qq php-cli php-fpm php-sqlite3 php-curl php-mbstring php-zip git >/dev/null
PHPV="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
php -r 'exit(version_compare(PHP_VERSION, "8.1", ">=") ? 0 : 1);' || { echo "PHP $PHPV terlalu lama, butuh 8.1+"; exit 1; }
echo "   PHP $PHPV"

echo "== 2. User dan kode"
id radar >/dev/null 2>&1 || useradd --system --home "$DIR" --shell /usr/sbin/nologin radar
if [ -d "$DIR/.git" ]; then
  sudo -u radar git -C "$DIR" fetch -q origin "$BRANCH" && sudo -u radar git -C "$DIR" merge -q --ff-only "origin/$BRANCH"
else
  [ -d "$DIR" ] && [ -n "$(ls -A "$DIR" 2>/dev/null)" ] && { echo "$DIR sudah ada dan tidak kosong, berhenti."; exit 1; }
  mkdir -p "$DIR" && chown radar:radar "$DIR"
  echo "   Clone $REPO (repo privat: siapkan deploy key atau token baca-saja)"
  sudo -u radar git clone -q -b "$BRANCH" "$REPO" "$DIR"
fi
mkdir -p "$DIR/db" "$DIR/log" "$DIR/arsip" "$DIR/cadangan/db"
chown -R radar:radar "$DIR"
# nginx (www-data) hanya boleh melewati folder proyek dan membaca public/. config, db, arsip tetap tertutup.
chmod 751 "$DIR"; chmod 750 "$DIR/db" "$DIR/arsip" "$DIR/cadangan"
chmod -R o+rX "$DIR/public"

echo "== 3. Database SQLite dan config"
if [ ! -f "$DIR/db/radar.sqlite" ]; then
  sudo -u radar php -r '$p=new PDO("sqlite:'"$DIR"'/db/radar.sqlite"); $p->exec(file_get_contents("'"$DIR"'/schema.sqlite.sql"));'
  echo "   Database baru (kosong) dibuat"
fi
if [ ! -f "$DIR/config.php" ]; then
  sudo -u radar php -r '
    $c = require "'"$DIR"'/config.example.php";
    $c["db"] = ["driver" => "sqlite", "path" => "'"$DIR"'/db/radar.sqlite"];
    $c["dashboard_url"] = "https://'"$DOMAIN"'/";
    $c["archive_dir"] = "'"$DIR"'/arsip"; $c["backup_dir"] = "'"$DIR"'/cadangan/db"; $c["backup_method"] = "php";
    $c["owner_email"] = "'"$OWNER_EMAIL"'";
    $c["app_secret"] = bin2hex(random_bytes(32));
    $c["mail"]["from_name"] = $c["app_name"];
    // Mulai tanpa kata kunci: tidak ada pencarian ke X (dan tidak ada biaya) sampai kata disetujui di dashboard
    $c["x_queries"] = ["utama" => "", "terkait" => ""];
    $c["x_reply_to"] = ""; $c["hidden_terms"] = []; unset($c["terkait_negate_utama"]);
    file_put_contents("'"$DIR"'/config.php", "<?php\n// Dibuat pasang-radar.sh. Rahasia diisi lewat php cron/set_secret.php dll.\nreturn " . var_export($c, true) . ";\n");'
  chmod 640 "$DIR/config.php"; chown radar:radar "$DIR/config.php"
  sudo -u radar php "$DIR/cron/migrate_v2.php" > "$DIR/log/migrate.log" 2>&1 || { cat "$DIR/log/migrate.log"; exit 1; }
  echo "   config.php dibuat (tanpa kata kunci, koordinator utama $OWNER_EMAIL). Isi mail.user dan mail.from, lalu rahasia lewat skrip."
fi

echo "== 4. PHP-FPM pool"
install -m 644 "$HERE/php-fpm-radar.conf" "/etc/php/$PHPV/fpm/pool.d/holistic-radar.conf"
systemctl enable -q "php$PHPV-fpm" && systemctl restart "php$PHPV-fpm"

echo "== 5. nginx"
sed "s/radar.holisticecosystem.id/$DOMAIN/g" "$HERE/nginx-radar.conf" > "/etc/nginx/sites-available/$DOMAIN"
ln -sf "/etc/nginx/sites-available/$DOMAIN" "/etc/nginx/sites-enabled/$DOMAIN"
nginx -t && systemctl reload nginx

echo "== 6. Cron"
if [ "${CRON:-0}" = 1 ]; then crontab -u radar "$HERE/crontab-radar.txt"; echo "   crontab terpasang"
else echo "   dilewati. Pasang setelah semua kunci terisi: sudo CRON=1 bash $0"; fi

cat <<MSG

Selesai. Langkah berikutnya:
  1. DNS: A record $DOMAIN -> IP VPS ini (kalau belum).
  2. HTTPS: certbot --nginx -d $DOMAIN
  3. Rahasia (diketik tersembunyi), dari $DIR:
       sudo -u radar php cron/set_secret.php x
       sudo -u radar php cron/set_secret.php telegram
       sudo -u radar php cron/set_secret.php telegram-chat
       sudo -u radar php cron/set_mail_pass.php
       sudo -u radar php cron/set_anthropic_key.php   (opsional)
  4. Kata kunci: diusulkan dan disetujui lewat halaman Kata kunci di dashboard.
  5. Telegram: sudo -u radar php cron/tg_setup.php --webhook --commands --invite
MSG
