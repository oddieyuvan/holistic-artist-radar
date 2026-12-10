# Pasang Holistic Artist Radar di VPS Holistic

Untuk admin server (Brian). Radar dipasang terpisah dari aplikasi Holistic yang sudah jalan:
folder sendiri, user sistem sendiri, pool PHP-FPM sendiri, dan database SQLite sendiri.
`/opt/holistic`, PM2 `md-app`, dan database Holistic tidak disentuh.

| Bagian | Nilai |
|---|---|
| Alamat | `radar.holisticecosystem.id` (bisa diganti lewat `DOMAIN=...`) |
| Folder | `/opt/holistic-radar` (hanya `public/` yang dibuka nginx) |
| User | `radar` (tanpa shell login) |
| PHP | paket Ubuntu `php-fpm` 8.1+ dengan sqlite3, curl, mbstring, zip |
| Database | SQLite di `/opt/holistic-radar/db/radar.sqlite`, mulai kosong |
| Backup | mingguan ke `/opt/holistic-radar/cadangan/db`, 8 terakhir disimpan |
| Biaya | X API maks. $10/bulan, Claude API opsional maks. $10/bulan (batas di config) |

## Langkah

1. DNS: tambah A record `radar.holisticecosystem.id` ke IP VPS.
2. Repo privat: beri server akses baca ke `oddieyuvan/holistic-artist-radar` (deploy key baca-saja), atau salin foldernya manual ke `/opt/holistic-radar`.
3. Jalankan: `sudo OWNER_EMAIL=<email koordinator utama> bash deploy/vps-holistic/pasang-radar.sh`. Radar mulai tanpa kata kunci, jadi belum ada pencarian ke X sampai kata kunci disetujui di dashboard.
4. HTTPS: `sudo certbot --nginx -d radar.holisticecosystem.id`
5. Isi `config.php` yang non-rahasia (owner_email, kata kunci, akun X Holistic, mail.user), lalu rahasia lewat skrip yang dicetak di akhir langkah 3. Rahasia diketik oleh pemilik akunnya sendiri, tidak lewat chat.
6. Setelah semua kunci terisi: `sudo CRON=1 bash deploy/vps-holistic/pasang-radar.sh` untuk memasang cron.

## Update berikutnya

`sudo -u radar git -C /opt/holistic-radar pull --ff-only`. Database, config, arsip, dan backup tidak ikut di git.

## Mencabut

`crontab -r -u radar`, hapus `/etc/nginx/sites-enabled/radar.holisticecosystem.id` dan
`/etc/php/*/fpm/pool.d/holistic-radar.conf`, reload nginx dan php-fpm, lalu hapus `/opt/holistic-radar` dan user `radar`.
