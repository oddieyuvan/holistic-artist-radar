# Pasang Artist Radar versi sendiri

Panduan ini untuk koordinator yang diundang ke repo ini. Hasil akhirnya: Artist Radar milik Anda sendiri,
dengan server, bot Telegram, kunci API, dan tagihan Anda sendiri.

**Claude Code yang mengerjakan hampir semuanya**, termasuk membuka situs-situs (Telegram, X, Hostinger,
Google, Anthropic) dan mengklik langkah-langkahnya. Anda hanya perlu:
- **login** ke situs yang diminta (password dan kode verifikasi selalu Anda yang isi),
- **membayar** kredit X API (dan Claude API kalau dipakai),
- **menyetujui** syarat layanan kalau ditanya,
- **menempelkan kunci/token** di terminal saat diminta (tampilannya tersembunyi, Claude tidak melihatnya).

> **Jangan mengubah repo template ini.** Semua perubahan dilakukan di repo salinan milik Anda sendiri
> (langkah 1). Akses Anda di repo template hanya untuk membaca.

## Langkah 1. Buat salinan repo milik Anda

1. Terima undangan GitHub (email dari GitHub → **View invitation → Accept invitation**).
2. Buka halaman repo template, klik tombol hijau **Use this template → Create a new repository**.
3. **Owner**: akun GitHub Anda. **Repository name**: bebas, mis. `artist-radar-saya`. Pilih **Private**, lalu **Create repository**.
4. Di repo baru Anda, klik **Code → Download ZIP**, lalu ekstrak di laptop.

## Langkah 2. Siapkan aplikasi Claude

- Pakai **aplikasi desktop Claude** (tab **Code**), paket Pro atau Max. Aplikasi ini punya **browser bawaan**
  yang dipakai Claude Code untuk membuka dan mengklik situs-situs. (Alternatif: Claude Code di terminal +
  ekstensi **Claude in Chrome**.)
- Buka folder hasil ekstrak dari langkah 1 di Claude Code.
- Siapkan HP: untuk login Telegram Web (scan QR) dan kode verifikasi.

## Langkah 3. Tempel prompt ini ke Claude Code

Salin seluruh isi kotak di bawah, tempel ke Claude Code, lalu ikuti arahannya.

```text
Halo Claude. Folder ini adalah salinan Artist Radar milik saya sendiri, dibuat dari template bersama para
koordinator. Tolong pasang sampai jalan 100%, dari nol, dengan bahasa awam. Saya tidak paham teknis.

CARA KERJA YANG SAYA MAU
- Kamu yang mengerjakan. Kalau kamu punya browser (browser bawaan aplikasi Claude atau Claude in Chrome),
  buka sendiri situs-situsnya dan lakukan klik-kliknya. Untuk perintah di laptop/server, jalankan sendiri.
- Saya hanya: login (password & kode verifikasi saya isi sendiri), membayar, menyetujui syarat layanan,
  dan menempelkan kunci/token di terminal saat kamu minta. Kalau perlu saya melakukan sesuatu, tulis
  langkahnya singkat lalu tunggu saya bilang "sudah".
- Jangan pernah minta saya menempelkan password, token, atau API key ke chat, dan jangan mengetiknya ke
  kolom mana pun. Untuk mengisi rahasia ke server, suruh saya menjalankan sendiri di terminal:
    php cron/set_secret.php generate | db | x | telegram | telegram-chat
    php cron/set_anthropic_key.php      (kunci Claude API)
    php cron/set_mail_pass.php          (App Password Gmail)
  Rahasia diketik tersembunyi dan dicek dulu sebelum disimpan. Kalau saya tidak punya terminal ke server,
  pandu saya mengisi config.php sendiri lewat File Manager hosting.
- Sebelum mengubah server/database yang sudah berisi data, buat backup dulu.
- Jangan push, membuka pull request, atau mengubah apa pun di repo template. Remote git harus repo saya.
- Di akhir setiap tahap, beri tahu singkat: apa yang sudah jadi, apa berikutnya.

MULAI
1. Baca README.md, PASANG-SENDIRI.md, KETENTUAN.md, config.example.php, schema.sql, folder data/ dan cron/.
2. Tanyakan ke saya sekaligus (boleh dijawab "belum tahu"):
   - link repo GitHub salinan saya
   - hosting: Hostinger (paket apa), VPS lain, atau belum punya? Domain/subdomain untuk dashboard?
   - nama tim/brand, akun X yang dibalas/dipantau, dan kata kunci. Data contoh di data/ dipakai, diganti,
     atau dikosongkan?
   - email saya (untuk login dashboard) dan apakah sudah punya Gmail dengan verifikasi 2 langkah
   - mau pakai fitur draf Claude (perlu Claude API, berbayar) atau tidak
3. Sampaikan rencana tahapannya, lalu kerjakan berurutan:

TAHAP A — Git: sambungkan folder ini ke repo salinan saya (bantu login GitHub di browser kalau perlu).

TAHAP B — Hosting (Hostinger: hPanel, atau VPS):
  - pastikan PHP 8.1+ dengan curl, pdo_mysql, mbstring, zip; domain/subdomain dengan SSL (https wajib).
  - aktifkan akses SSH; buat kunci SSH di laptop saya dan pasang kunci PUBLIK-nya di hosting.
  - buat database MySQL (password database saya yang ketik di form), lalu upload kode: folder proyek di
    LUAR public_html, isi public/ ke folder web dashboard, atur public/app_path.php.
  - impor schema.sql, lalu (kalau dipakai) data/data-awal.sql. Kalau data contoh tidak dipakai, isi kata
    kunci awal lewat x_queries + php cron/migrate_v2.php.
  - salin config.example.php → config.php, isi semua nilai yang bukan rahasia (dashboard_url, owner_email,
    x_reply_to, kata kunci, dll.), lalu: php cron/set_secret.php generate dan php cron/set_secret.php db.

TAHAP C — Telegram (saya hanya login Telegram Web dengan scan QR dari HP):
  - buka web.telegram.org, chat @BotFather: /newbot, beri nama & username bot.
  - minta saya menyalin token dari BotFather lalu menjalankan: php cron/set_secret.php telegram
  - buat grup koordinator, masukkan bot, jadikan admin (izin "Undang pengguna lewat link" aktif),
    kirim satu pesan di grup, lalu: php cron/set_secret.php telegram-chat
  - lalu: php cron/tg_setup.php --webhook --commands --invite, dan tes /bantuan di grup.

TAHAP D — X API (saya login X dan membayar kredit):
  - buka developer.x.com, daftar developer (tanyakan saya sebelum menyetujui syarat), buat
    project + app, aktifkan pay-per-use, minta saya isi kredit, pasang spending limit (sama dengan
    monthly_budget_usd di config, default $10).
  - buka Keys and tokens → Bearer Token; minta saya menyalinnya lalu: php cron/set_secret.php x

TAHAP E — Email login (Gmail):
  - pastikan verifikasi 2 langkah aktif, buka myaccount.google.com/apppasswords, buat App Password
    "Artist Radar"; minta saya menyalinnya lalu: php cron/set_mail_pass.php (mengirim email tes).
  - isi mail.user dan mail.from di config.php dengan Gmail saya.

TAHAP F — Claude API (hanya kalau saya mau fitur draf):
  - console.anthropic.com: minta saya isi kredit, pasang spend limit, buat API key; lalu saya jalankan
    php cron/set_anthropic_key.php

TAHAP G — Cron (hPanel → Advanced → Cron Jobs, atau crontab di VPS): pasang semua jadwal di README.

TAHAP H — Cek akhir dan serah terima:
  - jalankan php cron/fetch.php sekali, buka dashboard dan login dengan email saya, tes /bantuan di grup,
    pastikan temuan pertama muncul. Jalankan php tests/run.php kalau PHP tersedia.
  - commit perubahan (TANPA config.php, database, arsip) dan push ke repo saya.
  - jelaskan: perkiraan biaya per bulan, cara mengubah batas biaya, cara menambah member/koordinator,
    dan di mana backup tersimpan.
```

## Yang tetap Anda kerjakan sendiri (Claude Code tidak boleh melakukannya)

| Situs | Yang Anda lakukan |
|---|---|
| GitHub | menerima undangan, login |
| Hostinger / VPS | login, membayar paket (kalau belum punya), mengetik password database |
| Telegram Web | login (scan QR dari aplikasi Telegram di HP) |
| X Developer | login, menyetujui syarat developer, membayar kredit, menyalin Bearer Token ke terminal |
| Google | login, menyalin App Password ke terminal |
| Anthropic (opsional) | login, membayar kredit, menyalin API key ke terminal |

## Perkiraan biaya per bulan

| Layanan | Biaya |
|---|---|
| Hosting | sesuai paket (pakai yang sudah ada juga bisa) |
| X API | ±$7–10, berhenti otomatis di batas `monthly_budget_usd` |
| Claude API (opsional) | ±$1–6, berhenti otomatis di batas `claude_monthly_budget_usd` |
| Telegram, Gmail | gratis |

## Kalau ingin memasang manual

Ikuti bagian **Pasang baru di Hostinger** di README.md. Setelah mengimpor `schema.sql`, impor juga
`data/data-awal.sql` kalau ingin mulai dengan data temuan, kata kunci, dan aturan warna yang sudah ada.

## Mengambil pembaruan dari template

Kalau ada perbaikan baru di template, Anda akan diberi tahu. Buka Claude Code di folder repo Anda dan
tempel: *"Ambil perubahan terbaru dari repo template <link template> ke repo saya, tanpa menimpa
config.php dan data saya. Lalu pasang ke server saya dan cek semuanya masih jalan."*
