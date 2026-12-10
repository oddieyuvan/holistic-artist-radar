# Artist Radar (v2)

Pemantau kata kunci di X untuk tim koordinator. Post publik yang cocok dengan kata kunci masuk ke dashboard, diberi warna **merah / kuning / biasa**, lalu dikirim ke grup Telegram sesuai warnanya.

> **Koordinator yang baru diundang:** mulai dari [PASANG-SENDIRI.md](PASANG-SENDIRI.md) (buat salinan sendiri, lalu pasang dengan bantuan Claude Code). Baca juga [KETENTUAN.md](KETENTUAN.md).

Batasan sistem (tidak berubah dari v1):
- Yang diambil hanya post publik yang cocok dengan kata kunci, lewat endpoint X `GET /2/tweets/search/recent`. Satu-satunya endpoint lain: `GET /2/tweets?ids=` (hanya `public_metrics`) untuk memperbarui angka suka/repost/balasan/kutipan post yang **sudah** ada di dashboard, tiap `metrics_refresh_hours` (default 12 jam).
- Tidak ada fitur mencari identitas pemilik akun, memprofil akun (riwayat, follower), atau memposting/membalas ke X.
- Draf respons dari Claude **hanya draf**: dibuat kalau ada orang yang menekan tombol, dan tidak pernah dikirim ke X. Orang yang menyalin dan memposting.
- Biaya X dibatasi `monthly_budget_usd`, biaya Claude dibatasi `claude_monthly_budget_usd`.

## Yang baru di v2

| Fitur | Ringkasnya |
|---|---|
| Akun per member | Peran **Koordinator** dan **Member**. Semua perubahan tercatat di **Log aktivitas** (siapa, apa, kapan). Akun Telegram bisa ditautkan ke akun web (Menu → Tautkan akun Telegram). |
| Kata kunci di database | Member **mengusulkan**, koordinator **menyetujui/menolak**. Usulan tidak memicu pencarian. Kata yang disetujui dipakai mulai siklus cron berikutnya. Ada statistik 7/30 hari dan tanda **kandidat dihapus** (>70% hasil diabaikan). |
| Warna | Otomatis dari tabel **Aturan warna** (tanpa AI). Kuning naik jadi merah kalau suka + repost + kutipan ≥ 50. Bisa diubah satu tombol di web dan Telegram. |
| Pengiriman Telegram | 🔴 merah langsung (balasan di thread yang sama dikirim sebagai reply ke pesan thread), 🟡 kuning dirangkum per jam (balasan satu thread digabung), ⚪ biasa hanya dashboard + rangkuman harian. |
| Perintah bot | `/cari`, `/merah`, `/kuning`, `/bantuan`. Hanya membaca database dan hanya di grup terdaftar. Tiap pesan temuan diakhiri hashtag (#merah #post #utama #katakunci…). |
| Arsip bukti | Saat temuan jadi merah: JSON asli dari X, data post, gambar yang diunduh, dan `SHA256SUMS.txt`. Bisa diunduh .zip oleh pengguna yang login. Koordinator bisa mengarsip manual. |
| Backup | Backup database mingguan, 8 terakhir disimpan. Opsional dikirim ke chat pribadi koordinator. Gagal → laporan ke grup. |
| Draf Claude | Tombol ✍️ di web dan di pesan merah Telegram. Output: balasan singkat, thread 2–5 post, pernyataan resmi, klaim yang dibantah (dengan sumber dari `knowledge/`), perlu data, catatan risiko. Bisa diedit, disalin, dinilai 👍/👎, ditandai dipakai + link X. Ekspor JSONL/CSV. |
| Tindakan & hasil | Per temuan: klarifikasi / report ke X / pengacara / didiamkan → post dihapus / report diterima / tidak berubah / belum diketahui. Rangkuman mingguan ke grup. |

## Tampilan (revisi Des 2026)

- **Kartu angka** (Temuan 24 jam, Merah belum ditangani, Perlu ditinjau, Ditangani 24 jam) bisa diklik → `room.php?k=24jam|merah|perlu|ditangani`, halaman yang isinya hanya kelompok itu.
- **Perlu ditinjau** = status Baru. Klik 👁 Ditinjau → kartu pindah ke tab/kelompok **Ditinjau**; ✓ Ditangani / ⦸ Abaikan → **Selesai**. Ganti warna → kartu langsung pindah ke kelompok warnanya. Tanpa muat ulang halaman, dengan notifikasi **Batalkan** (data lama disimpan di sesi).
- Menu = halaman **Semua Fitur** (kotak ikon), navigasi bawah di HP. Ikon garis dibuat sendiri di `src/ui.php` (`icon()`), interaksi di `public/assets/app.js`.

## Alur

```
Member mengusulkan kata ─► keywords (menunggu) ─► 1 pesan singkat ke grup (tanpa pencarian)
Koordinator menyetujui  ─► keywords (aktif)    ─► ikut query di siklus cron berikutnya

cron tiap 5 menit ─► cron/fetch.php
   1. Cek batas biaya X bulan ini
   2. Bangun query dari kata AKTIF:  utama   = (kata utama… OR to:akun) -is:retweet
                                     terkait = (pemicu…) (konteks…) -kata utama… -pengecualian… -is:retweet
      Query > 512 karakter → kelompok itu dilewati + 1 peringatan ke grup
   3. X API recent search → simpan post, quote, balasan (+ post induk)
   4. Warna otomatis dari Aturan warna (+ naik ke merah kalau jangkauan ≥ 50)
   5. 🔴 merah: arsip bukti + kirim langsung ke grup (reply ke pesan thread kalau ada)
      🟡 kuning: tunggu ringkasan per jam     ⚪ biasa: hanya dashboard

cron tiap jam   ─► cron/digest.php   ─► ringkasan kuning (maks. 15 baris, balasan satu thread digabung)
cron 08.00 WIB  ─► cron/summary.php  ─► rangkuman 24 jam (jumlah per warna, contoh biasa, biaya Claude)
cron Senin      ─► cron/weekly.php   ─► rangkuman tindakan & hasil minggu lalu
cron Minggu     ─► cron/backup.php   ─► backup database, simpan 8 terakhir

Tombol di Telegram (status / warna / ✍️ Draf) ─► public/webhook.php ─► DB + log aktivitas
Perintah /cari /merah /kuning                ─► public/webhook.php ─► baca DB, balas di grup
Tombol di dashboard                          ─► DB + tombol di pesan Telegram ikut berubah
```

## Peran

| Bisa | Member | Koordinator |
|---|:-:|:-:|
| Lihat temuan, ubah status/warna/catatan/tindakan, unduh arsip | ✓ | ✓ |
| Usulkan kata kunci, buat draf Claude | ✓ | ✓ |
| Setujui/tolak/nonaktifkan kata kunci | | ✓ |
| Aturan warna, kelola akun, log aktivitas, ekspor draf, arsip manual | | ✓ |

Koordinator utama = `owner_email` di config. Koordinator lain: tambahkan di halaman **Kelola member**, atau lewat terminal `php cron/buat_koordinator.php email@contoh.com "Nama"`.

## Draf Claude

- Model: `claude-sonnet-5-5` (ubah di `claude_model`). Output JSON terstruktur, prompt caching untuk aturan + panduan + knowledge, token dan biaya dicatat per draf.
- **Aturan wajib ada di kode** (`src/claude.php` → `CLAUDE_RULES`), tidak bisa dihapus lewat file.
- **Panduan gaya**: `prompts/klarifikasi.md`. Sekarang masih placeholder, isi dengan gaya resmi tim.
- **Fakta resmi**: folder `knowledge/` (lihat `knowledge/README.md`). Klaim yang sumbernya bukan file di folder ini otomatis dipindah ke **Perlu data**.
- Setiap draf menyimpan hash panduan dan hash knowledge, jadi kelihatan versi mana yang dipakai.
- Batas: `claude_monthly_budget_usd` (default $10, tombol mati kalau tercapai) dan `claude_drafts_per_hour` (default 10 per member).

## Struktur

```
radar-jruhub/            ← DI LUAR public_html, mis. /home/USER/radar-jruhub
  config.php             ← rahasia (token, password); dari config.example.php
  schema.sql             ← MySQL lengkap v2 (instalasi baru)
  data/data-awal.sql     ← data awal opsional (temuan, kata kunci, aturan warna)
  src/  cron/  tests/
  prompts/klarifikasi.md ← panduan gaya draf (tidak bisa dibuka dari browser)
  knowledge/             ← fakta resmi untuk draf (tidak bisa dibuka dari browser)
  arsip/                 ← arsip bukti (dibuat otomatis)
  cadangan/db/           ← backup mingguan (dibuat otomatis)
  public/                ← isi folder ini disalin ke public_html/radar/
```

Semua folder selain `public/` diblok `.htaccess`, tetapi tetap taruh folder proyek di luar `public_html`.

## Pasang baru di Hostinger

1. **Database:** hPanel → Databases → buat database MySQL, lalu impor `schema.sql` lewat phpMyAdmin. Opsional: impor juga `data/data-awal.sql` (temuan, kata kunci, dan aturan warna yang sudah ada).
2. **Upload:** folder proyek ke `/home/USER/radar-jruhub`. Isi `public/` ke `public_html/radar/`. Ubah `public_html/radar/app_path.php` → `define('APP_ROOT', '/home/USER/radar-jruhub');`.
3. **Config:** salin `config.example.php` → `config.php`, isi nilai yang bukan rahasia. Rahasia diisi lewat terminal tanpa tampil di layar: `php cron/set_secret.php generate`, `... db`, `... x`, `... telegram`, `... telegram-chat`, `php cron/set_mail_pass.php`, `php cron/set_anthropic_key.php`.
4. **Kata kunci & aturan warna awal:** `php /home/USER/radar-jruhub/cron/migrate_v2.php` (mengisi kata dari `x_queries` dan aturan warna contoh).
5. **Bot Telegram:** buat lewat @BotFather, masukkan ke grup, jadikan **admin**. Lalu:
   `php cron/tg_setup.php --webhook --commands`
6. **Cron:** lihat daftar di bawah.

## Upgrade dari v1

1. **Backup dulu**: phpMyAdmin → Export database v1 (format SQL), simpan di komputer.
2. Upload file v2: timpa `src/`, `cron/`, `tests/`, `schema.sql`, `config.example.php`, tambahkan folder `prompts/` dan `knowledge/`, lalu timpa isi `public_html/radar/` dengan isi `public/` (**kecuali** `app_path.php` yang sudah berisi path server).
3. Tambahkan kunci baru dari `config.example.php` ke `config.php` (bagian "v2"). Dua nilai bisa diisi lewat terminal:
   - `php cron/set_anthropic_key.php` → tempel kunci Claude API (tidak tampil di layar, dicek dulu ke Anthropic).
   - `php cron/tg_setup.php --invite` → bot membuat link undangan grup (perlu izin "Undang pengguna lewat link") dan mengisi `tg_invite_url`.
4. Jalankan migrasi (aman diulang, tidak menghapus data):
   `php /home/USER/radar-jruhub/cron/migrate_v2.php`
   Perhatikan baris "panjang query". Kalau ada yang melewati 512, kelompok itu dilewati cron sampai beberapa kata dinonaktifkan di halaman **Kata kunci**.
5. Pasang ulang webhook (sekarang juga menerima pesan untuk perintah bot) dan daftarkan perintah:
   `php /home/USER/radar-jruhub/cron/tg_setup.php --webhook --commands`
6. Tambahkan cron baru (lihat di bawah).
7. Buka dashboard, cek halaman **Kata kunci** dan **Aturan warna**.

## Daftar cron (hPanel → Advanced → Cron Jobs)

| Jadwal | Perintah | Untuk |
|---|---|---|
| `*/5 * * * *` | `/usr/bin/php /home/USER/radar-jruhub/cron/fetch.php` | ambil post baru, kirim merah |
| `0 * * * *` | `/usr/bin/php /home/USER/radar-jruhub/cron/digest.php` | ringkasan kuning per jam |
| `0 1 * * *` | `/usr/bin/php /home/USER/radar-jruhub/cron/summary.php` | rangkuman harian 08.00 WIB |
| `0 1 * * 1` | `/usr/bin/php /home/USER/radar-jruhub/cron/weekly.php` | rangkuman tindakan Senin 08.00 WIB |
| `0 20 * * 6` | `/usr/bin/php /home/USER/radar-jruhub/cron/backup.php` | backup Minggu 03.00 WIB |

Server memakai UTC; jam WIB = UTC + 7.

## Perkiraan biaya bulanan

**X API** (tidak berubah dari v1): tiap post yang dibaca $0,005, profil $0,010. Satu temuan bisa sampai ±$0,03. Dengan `monthly_budget_usd` = $25 ≈ 800 temuan/bulan. Sistem berhenti sendiri sebelum batas. v2 **tidak menambah** pemanggilan X API: arsip gambar diunduh dari server gambar X (pbs.twimg.com), bukan dari API berbayar.

**Claude API** (baru, hanya kalau tombol draf ditekan). Harga Sonnet 5.5: input $2, output $10, tulis cache $2,50, baca cache $0,10 per 1 juta token. Perkiraan per draf (aturan + panduan + knowledge ±8 ribu token, post ±1 ribu, output termasuk berpikir ±3 ribu):

| | Draf pertama dalam 5 menit | Draf berikutnya (cache) |
|---|---|---|
| Biaya per draf | ±$0,05 | ±$0,035 |
| $10/bulan cukup untuk | | ±200–280 draf |

Angka nyata tercatat per draf di halaman detail dan di rangkuman harian. Pasang juga *spend limit* di console.anthropic.com.

**Telegram**: gratis. **Hosting**: paket Hostinger yang sudah ada.

## Tes lokal (tanpa kredensial asli)

```
php tests/run.php          # 194 cek: v1 + 9 skenario v2 + migrasi v1 → v2
php tests/run.php --keep   # sama, lalu dashboard tiruan tetap jalan di http://127.0.0.1:8765
```

Tes memakai SQLite sementara dan X/Telegram/Anthropic tiruan (`tests/mock_http.php`), jadi tidak ada koneksi keluar. Butuh PHP 8.1+ dengan `pdo_sqlite`, `curl`, dan `zip`.

## Jalankan di localhost

`config.php` lokal memakai SQLite (`radar.sqlite`). Jalankan `php cron/migrate_v2.php` sekali. Telegram tidak bisa mengirim webhook ke komputer lokal, jadi tombol dan perintah diambil lewat `php cron/tg_poll.php` (getUpdates). Dashboard: `php -S 127.0.0.1:8090 -t public`.

Kebutuhan server: PHP 8.1+ dengan `curl`, `pdo_mysql`, `mbstring`, `zip` (untuk unduh arsip). Semuanya default di Hostinger.
