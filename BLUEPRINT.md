# Blueprint Holistic Artist Radar

Versi 1, 10 Desember 2026. Disusun dari isi repo ini (template Artist Radar v2).

Dokumen ini peta kerja untuk mengubah template Artist Radar menjadi radar milik Holistic. Isinya: apa yang dibangun, halaman apa saja, data apa yang disimpan, bagian mana yang perlu diganti untuk Holistic, dan urutan pasangnya. Bagian bertanda **[ISI]** masih menunggu jawaban dari tim Holistic.

Update 10 Desember 2026: tahap 1 (branding) sudah dikerjakan. Nama aplikasi diambil dari config `app_name`, logo dan ikon dari logo Holistic Ecosystem ada di `public/assets/brand/` dan `public/assets/icons/`, warna aksen jadi monokrom dengan merah brand `#FF3A3B`.

## 1. Gambaran singkat

Holistic Artist Radar adalah dashboard internal untuk tim Holistic. Radar ini memantau post publik di X yang menyebut Holistic atau membahas topik yang berkaitan, memberi warna merah, kuning, atau biasa pada tiap post, lalu mengirim kabar ke grup Telegram tim. Dari dashboard, tim bisa meninjau, mencatat tindakan, menyimpan bukti, dan meminta draf balasan dari Claude.

Yang perlu diingat sejak awal:

- Ini website tertutup. Hanya orang yang terdaftar yang bisa masuk (login dengan kode yang dikirim ke email).
- Radar hanya membaca post publik yang cocok dengan kata kunci. Tidak ada fitur melacak identitas pemilik akun, memprofil akun, atau memposting ke X.
- Draf dari Claude hanya draf. Orang di tim yang memutuskan, menyalin, dan memposting.
- Biaya X API dan Claude API punya batas bulanan. Sistem berhenti sendiri sebelum batas tercapai.

## 2. Siapa yang memakai

| Peran | Siapa di Holistic | Bisa apa |
|---|---|---|
| Koordinator utama | **[ISI]** email pemilik (`owner_email`) | Semua, termasuk kelola akun |
| Koordinator | **[ISI]** | Setujui kata kunci, atur aturan warna, kelola member, lihat log, ekspor draf, arsip manual |
| Member | **[ISI]** | Lihat temuan, ubah status, warna, catatan, tindakan, usulkan kata kunci, buat draf Claude, unduh arsip |

## 3. Peta halaman

Semua halaman ada di folder `public/`. Tampilan HP punya navigasi bawah (Beranda, Merah, Tinjau, Kata kunci). Tombol Menu membuka halaman Semua Fitur berisi kotak ikon.

| Halaman | File | Isi | Akses |
|---|---|---|---|
| Masuk | `login.php` | Isi email, terima kode 6 angka atau link masuk. Tombol "Minta akses" lewat WhatsApp kalau `admin_whatsapp` diisi | Umum |
| Dashboard | `index.php` | Kartu angka (Temuan 24 jam, Merah belum ditangani, Perlu ditinjau, Ditangani 24 jam), tab status, pencarian teks dan tanggal, filter jenis post, kartu temuan bergaya masonry, tombol "ada temuan baru" | Login |
| Ruang per kelompok | `room.php?k=24jam`, `merah`, `perlu`, `ditangani` | Hanya temuan dari satu kelompok | Login |
| Detail temuan | `detail.php?id=` | Post lengkap, post induk, angka interaksi, riwayat warna, catatan, Tindakan dan Hasil, arsip bukti, draf Claude | Login |
| Arsip bukti | `arsip.php`, `archive.php` | Daftar arsip, status post (masih ada, dihapus, tidak tersedia), unduh .zip berisi JSON asli, gambar, dan `SHA256SUMS.txt` | Login |
| Kata kunci | `keywords.php` | Usulan kata, persetujuan, statistik 7 dan 30 hari, tanda kandidat dihapus, panjang query | Usul: semua. Setujui: koordinator |
| Aturan warna | `rules.php` | Frasa yang membuat post jadi merah atau kuning | Koordinator |
| Kelola member | `users.php` | Tambah, ubah peran, hapus akun | Koordinator |
| Log aktivitas | `log.php` | Siapa mengubah apa dan kapan | Koordinator |
| Ekspor draf | `export.php` | Unduh draf Claude dalam JSONL atau CSV | Koordinator |
| Tautkan Telegram | `akun.php` | Menghubungkan akun Telegram ke akun web | Login |
| Endpoint | `action.php`, `draft.php`, `api.php`, `webhook.php` | Aksi tombol, draf, cek temuan baru, webhook Telegram | Sistem |

## 4. Alur kerja

```
Member usul kata kunci ─► menunggu ─► koordinator setujui ─► aktif di siklus cron berikutnya

Tiap 5 menit  cron/fetch.php
  1. cek sisa anggaran X bulan ini
  2. susun query dari kata aktif (kelompok utama dan terkait, maks. 512 karakter)
  3. ambil post, quote, balasan dari X
  4. beri warna dari Aturan warna (kuning naik ke merah kalau suka + repost + kutipan ≥ 50)
  5. merah: arsip bukti, kirim langsung ke Telegram
     kuning: masuk ringkasan per jam
     biasa: hanya di dashboard

Tiap jam      cron/digest.php    ringkasan kuning
08.00 WIB     cron/summary.php   rangkuman 24 jam
Senin         cron/weekly.php    rangkuman tindakan dan hasil
Minggu        cron/backup.php    backup database, simpan 8 terakhir
```

Tombol di Telegram (status, warna, ✍️ Draf) dan perintah `/cari`, `/merah`, `/kuning`, `/bantuan` masuk lewat `public/webhook.php`. Tombol di dashboard juga ikut mengubah tombol di pesan Telegram.

## 5. Data yang disimpan

Skema lengkap ada di `schema.sql` (MySQL) dan `schema.sqlite.sql` (lokal).

| Tabel | Isi |
|---|---|
| `findings` | Setiap post temuan: teks, penulis, angka interaksi, warna dan alasannya, status, PIC, catatan, tindakan, hasil, kondisi post di X |
| `keywords` | Kata kunci per kelompok (`utama`, `terkait_pemicu`, `terkait_konteks`) dan status persetujuannya |
| `color_rules` | Frasa pemicu merah atau kuning |
| `users`, `login_codes` | Akun dan kode login (kode disimpan dalam bentuk hash) |
| `activity_log` | Jejak semua perubahan |
| `archives` | Lokasi arsip bukti dan hash tiap file |
| `drafts` | Draf Claude: input, output asli, versi final, token, biaya, nilai 👍 atau 👎 |
| `tg_threads` | Pesan Telegram per percakapan X, supaya balasan masuk ke thread yang sama |
| `x_billed`, `usage_monthly`, `fetch_log`, `app_state` | Catatan biaya dan jalannya cron |

Data awal di `data/data-awal.sql` (148 temuan, 34 kata kunci, 56 aturan warna) milik pemakai template sebelumnya dan semuanya tentang JRUHUB. Untuk Holistic, saran saya **jangan diimpor**. Mulai dari database kosong, lalu isi kata kunci dan aturan warna Holistic sendiri. Aturan warna yang umum (misalnya kata "scam", "penipu") bisa disalin satu per satu kalau cocok.

## 6. Yang perlu diganti untuk Holistic

### 6a. Identitas dan tampilan

| Yang diganti | File | Sekarang | Untuk Holistic |
|---|---|---|---|
| Nama aplikasi di header dan menu | `src/ui.php` baris 211 dan 221 | Artist Radar | Holistic Artist Radar |
| Judul tab browser | `public/index.php`, `detail.php`, `rules.php`, `users.php`, `log.php`, `akun.php`, `login.php` | `... · Artist Radar` | Holistic Artist Radar |
| Nama di layar utama HP | `public/manifest.json`, `src/bootstrap.php` baris 164 | Artist Radar | Nama panjang "Holistic Artist Radar", nama pendek "Holistic Radar" |
| Email kode login | `src/auth.php` baris 123 dan 124, `src/mailer.php` baris 72, `mail.from_name` di config | Artist Radar | Holistic Artist Radar |
| Teks bantuan bot | `src/tg_callback.php` baris 105 | Perintah Artist Radar | Perintah Holistic Radar |
| Caption backup | `cron/backup.php` baris 46 dan 107 | Artist Radar | Holistic Artist Radar |
| Logo dan ikon | `artist-radar-logo.png`, `public/assets/icons/*`, pembuat ikon `tools/make_icons.php` | Logo Artist Radar | **[ISI]** logo Holistic (PNG persegi, minimal 512 px) |
| Warna | `public/assets/style.css` baris 1 (`--accent` ungu `#A78BFA`) | Tema gelap, aksen ungu | **[ISI]** warna utama Holistic. Tema gelap dan warna merah, kuning, hijau untuk status tetap dipakai supaya tetap mudah dibaca |

Sebaiknya nama aplikasi diambil dari satu kunci config (misalnya `app_name`), supaya tidak perlu mengganti di 15 tempat lagi nanti.

### 6b. Kata kunci dan sasaran pantau

Semua contoh di `config.example.php` (`x_queries`, `hidden_terms`, `x_reply_to`, `terkait_negate_utama`) tentang JRUHUB dan harus diganti.

| Kunci config | Arti | Untuk Holistic |
|---|---|---|
| `x_reply_to` | Akun X resmi. Semua balasan ke akun ini ikut dipantau | **[ISI]** handle X Holistic |
| `x_queries.utama` | Post yang menyebut nama langsung | **[ISI]** contoh bentuk: `(holistic OR "holistic ecosystem" OR @handle OR to:handle) -is:retweet`. Kata "holistic" sendirian terlalu umum (dipakai di dunia kesehatan, yoga, pendidikan), jadi perlu dipasangkan dengan kata lain atau handle |
| `x_queries.terkait` | Post yang tidak menyebut nama tapi membahas topik terkait | **[ISI]** kata pemicu dan kata konteks yang sering dipakai orang saat membicarakan Holistic |
| `x_exclude_terms` | Kata yang dibuang dari hasil | Daftar sekarang (crypto, saham, loker, dst.) bisa dipakai, tambah sesuai uji coba |
| `hidden_terms` | Kata yang tidak boleh tampil di label | **[ISI]** |
| `self_accounts`, `self_terms` | Akun Holistic sendiri untuk evaluasi diri | **[ISI]** kalau ada beberapa akun studio atau unit |

Uji query di X dulu sebelum dipasang. Pengalaman template: kata umum yang berdiri sendiri menghasilkan ribuan post tak relevan dan anggaran cepat habis.

### 6c. Bahan untuk draf Claude

| File | Yang diisi |
|---|---|
| `knowledge/` | Fakta resmi Holistic. Isi dulu formulir di `ISI-KNOWLEDGE.md`, lalu dirapikan jadi `profil.md`, `kanal-resmi.md`, `cara-kerja.md`, `faq-tuduhan.md`, `kronologi.md` |
| `prompts/klarifikasi.md` | Gaya bahasa balasan. Versi sekarang ditulis untuk tim lain, perlu disesuaikan dengan suara Holistic |

Klaim di draf yang tidak bersumber dari folder `knowledge/` otomatis dipindah ke bagian "perlu data". Jadi makin lengkap folder ini, makin berguna drafnya.

## 7. Tempat pasang

| Pilihan | Alamat | Kelebihan | Yang perlu dicek |
|---|---|---|---|
| A. Hostinger | **[ISI]** mis. `radar.domain-holistic` | Sesuai panduan template, semua langkah sudah tertulis di README | Perlu paket Hostinger yang mendukung cron dan SSH |
| B. VPS Holistic | mis. `radar.holisticecosystem.id` | Satu server dengan website Holistic lain | VPS sekarang menjalankan Node (PM2) dan nginx. Perlu tambah PHP 8.1+ (php-fpm) dan MySQL atau SQLite. Server ini dikelola Brian, jadi harus atas persetujuan Brian |

Kebutuhan server untuk dua pilihan sama: PHP 8.1+ dengan `curl`, `pdo_mysql` (atau `pdo_sqlite`), `mbstring`, `zip`, HTTPS wajib, folder proyek di luar folder web, hanya isi `public/` yang bisa dibuka dari browser.

## 8. Akun dan layanan yang dibutuhkan

| Layanan | Untuk apa | Yang dikerjakan tim sendiri |
|---|---|---|
| GitHub | Repo `oddieyuvan/holistic-artist-radar` | Sudah ada |
| Hosting | Menjalankan dashboard dan cron | Login, bayar paket, ketik password database |
| X Developer | Bearer Token untuk pencarian | Login, setujui syarat, isi kredit, pasang spending limit |
| Telegram | Bot dan grup koordinator Holistic | Login Telegram Web, buat bot di @BotFather |
| Gmail | Pengirim kode login | Aktifkan verifikasi 2 langkah, buat App Password |
| Anthropic (opsional) | Draf Claude | Isi kredit, pasang spend limit, buat API key |

Semua rahasia diisi lewat terminal di server (`php cron/set_secret.php ...`, `set_anthropic_key.php`, `set_mail_pass.php`), tidak pernah ditaruh di chat atau di repo.

## 9. Perkiraan biaya per bulan

| Layanan | Biaya |
|---|---|
| X API | ±$7 sampai $10, berhenti di `monthly_budget_usd` (default $10) |
| Claude API (opsional) | ±$1 sampai $6, berhenti di `claude_monthly_budget_usd` (default $10). Satu draf ±$0,035 sampai $0,05 |
| Telegram, Gmail | Gratis |
| Hosting | Sesuai paket, atau Rp0 tambahan kalau memakai VPS Holistic |

## 10. Urutan kerja

| Tahap | Isi | Hasil |
|---|---|---|
| 0. Bahan | Tim mengisi semua bagian **[ISI]** di dokumen ini dan formulir `ISI-KNOWLEDGE.md` | Daftar kata kunci, handle, logo, warna, daftar member |
| 1. Branding | Ganti nama, logo, ikon, warna (bagian 6a). Tambah kunci `app_name` di config | Tampilan Holistic |
| 2. Isi Holistic | Ganti contoh JRUHUB di `config.example.php`, isi `knowledge/` dan `prompts/klarifikasi.md` | Radar siap memantau topik Holistic |
| 3. Tes lokal | Preview: `php tools/preview.php`, buka `http://127.0.0.1:8090`, login `admin@preview.local` (kode ada di `preview/mail.log`). Tes otomatis: `php tests/run.php` | Tampilan sudah benar, 194 cek lolos |
| 4. Hosting | Pilih A atau B, buat database, upload, isi config | Dashboard bisa dibuka lewat HTTPS |
| 5. Telegram | Bot, grup, webhook, perintah | `/bantuan` dijawab di grup |
| 6. X API | Bearer Token, spending limit, uji query | Temuan pertama masuk |
| 7. Email dan Claude | App Password Gmail, API key Claude | Login dengan kode email jalan, tombol ✍️ Draf jalan |
| 8. Cron | Lima jadwal di README | Radar jalan sendiri |
| 9. Serah terima | Tambah member, latihan singkat untuk tim, catat cara ubah batas biaya | Tim Holistic memakai radar setiap hari |

Tahap 3 sampai 9 bisa dikerjakan Claude Code dengan prompt di `PASANG-SENDIRI.md` langkah 3. Tambahkan kalimat ini di awal prompt: "Ini versi Holistic. Ikuti BLUEPRINT.md, termasuk penggantian nama dan kata kunci, dan jangan impor data/data-awal.sql."

## 11. Pertanyaan yang perlu dijawab tim Holistic

1. Handle X resmi Holistic, dan akun lain milik Holistic yang perlu dikecualikan atau dipantau.
2. Kata dan frasa yang biasa dipakai orang saat membicarakan Holistic (termasuk salah eja dan singkatan).
3. Hal yang mau dipantau selain nama: misalnya keluhan klien, tuduhan, atau topik industri tertentu.
4. Pasang di Hostinger atau di VPS Holistic. Kalau VPS, perlu izin Brian.
5. Alamat dashboard (subdomain).
6. Daftar koordinator dan member (nama dan email) serta grup Telegram yang dipakai.
7. Logo dan warna utama Holistic.
8. Pakai fitur draf Claude atau belum.
9. Batas biaya bulanan X dan Claude yang disetujui.

## 12. Batasan yang tetap berlaku

- Mengikuti `KETENTUAN.md`: repo ini salinan sendiri, template asli tidak diubah, tidak dijual atau dibagikan ke luar koordinator tanpa izin pemilik template.
- `config.php`, database, arsip, dan backup tidak pernah di-commit (sudah diatur `.gitignore`).
- Tidak ada fitur mencari identitas pemilik akun atau memposting ke X. Kalau suatu saat ada permintaan fitur seperti itu, keputusan ada di pemilik template dan harus sesuai aturan X.
