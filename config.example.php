<?php
// Salin jadi config.php dan isi. JANGAN taruh config.php di dalam public_html.
return [
    'timezone' => 'Asia/Jakarta',
    // Nama aplikasi di judul halaman, header, email login, dan pesan Telegram
    'app_name' => 'Holistic Artist Radar',

    // Database MySQL (hPanel Hostinger → Databases)
    'db' => [
        'host' => 'localhost',
        'name' => 'u000000_radar',
        'user' => 'u000000_radar',
        'pass' => 'GANTI',
    ],
    // Untuk mencoba di localhost tanpa MySQL, ganti 'db' di atas dengan:
    // 'db' => ['driver' => 'sqlite', 'path' => __DIR__ . '/radar.sqlite'],   // lalu muat schema.sqlite.sql

    // X API (developer.x.com → app → Bearer Token). Pay-per-use: isi kredit + pasang spending limit di console X juga.
    'x_bearer' => 'GANTI',
    // Dua kelompok pencarian, masing-masing dicari terpisah. Maks. 512 karakter per query (batas self-serve /
    // pay-per-use di docs.x.com → build-a-query); fetch.php menolak query yang lebih panjang.
    // utama   = menyebut JRUHUB langsung, termasuk semua balasan ke @jruhub
    // terkait = tidak menyebut nama, tapi membahas broker/makelar/Semarang di konteks seni & komisi
    //           (mis. komentar di akun artist lain soal "mantan studio Semarang di VGen")
    //           Kata umum commission/artist/komisi/drawing sengaja TIDAK dipakai: di uji coba 27 Nov 2026
    //           98 dari 98 hasilnya tak relevan (broker saham, sewa rumah, berita KPU, dll.).
    // Kata umum (semarang, broker, makelar, JRU) SENGAJA dipasangkan dengan kata konteks:
    // kalau berdiri sendiri, hasilnya ribuan post tak relevan dan kuota biaya cepat habis.
    // v2: kata kunci disimpan di database (halaman Kata kunci). x_queries di bawah hanya dipakai SEKALI oleh
    // cron/migrate_v2.php untuk mengisi tabel keywords awal. Setelah migrasi, ubah kata lewat dashboard.
    'x_queries' => [
        'utama'   => '(JRUHUB OR #jruhub OR "jru hub" OR "Jaringan Rumah Usaha" OR @jruhub OR to:jruhub) -is:retweet',
        'terkait' => '(broker OR brokers OR makelar OR calo OR JRU OR semarang) (vgen OR ych OR "art commission" OR "art commissions" OR "open comm" OR "open comms" OR "open commission" OR "open commissions" OR "comm slot" OR "comm slots" OR "commission sheet" OR "komisi gambar" OR "open komisi" OR ilustrator OR illustrator OR "art studio" OR fanart OR "artist studio" OR "commission artist") -JRUHUB -crypto -bitcoin -btc -forex -saham -stock -stocks -trading -nft -airdrop -token -"real estate" -lowongan -loker -is:retweet',
    ],
    // "Kata kunci cocok" di card & notif diambil otomatis dari x_queries. Tambahkan di sini hanya kata ekstra
    // yang ingin ikut ditandai walau tidak ada di query (boleh dikosongkan).
    'highlight_terms' => [],
    // Run pertama (atau setelah server mati > 7 hari) hanya mengambil N hari terakhir (1–7), supaya hemat kredit
    'first_run_days' => 2,
    // Pencarian mundur N menit dari post terbaru, supaya post yang terlambat diindeks X tidak terlewat.
    // Post yang sudah ada dilewati; X tidak menagih ulang post/profil yang sama dalam satu hari UTC.
    'x_overlap_minutes' => 30,
    'x_max_pages_per_run' => 3,
    // Angka suka/repost/balasan/kutipan di kartu diperbarui tiap N jam (0 = mati), untuk post N hari terakhir, maks. N post.
    // Biaya: price_post_read per post per pembaruan (mis. 40 post × $0.005 × 2 kali sehari ≈ $12/bulan paling banyak).
    'metrics_refresh_hours' => 12,
    'metrics_refresh_days' => 3,
    'metrics_refresh_max' => 40,          // per kelompok; maks 300 post per kelompok per run
    // Kondisi post yang diarsipkan (masih ada / dihapus / tidak tersedia) dicek tiap N jam (0 = mati), untuk arsip N hari
    // terakhir, maks. N post per pengecekan. X hanya menagih post yang masih ada, sekali per post per hari UTC
    // (mis. 30 post arsip × $0.005 × 30 hari ≈ $4,5/bulan paling banyak).
    'archive_check_hours' => 3,
    'archive_check_days' => 30,
    'archive_check_max' => 100,
    'price_post_read' => 0.005,          // USD per post (docs.x.com/x-api/getting-started/pricing, dicek 27 Nov 2026)
    'price_user_read' => 0.010,          // USD per profil
    // Berhenti otomatis sebelum tercapai: halaman berikutnya hanya diambil kalau biaya terburuknya
    // (100 post + 100 post induk + 200 profil = $3) masih muat. Pasang juga spending limit di console X.
    'monthly_budget_usd' => 10,

    // Telegram (@BotFather → token; tambahkan bot ke grup koordinator sebagai admin)
    'tg_token' => 'GANTI',
    'tg_chat_id' => '-100GANTI',         // id grup koordinator
    // Min. 24 karakter, hanya A-Z a-z 0-9 _ - (syarat Telegram). Buat: php -r "echo bin2hex(random_bytes(24));"
    'tg_webhook_secret' => 'GANTI_STRING_ACAK_PANJANG',


    // ---- Dashboard ----
    'dashboard_url' => 'https://domainmu.com/radar/',
    // Rahasia aplikasi (hash kode login & folder sesi). Buat: php -r "echo bin2hex(random_bytes(32));"
    'app_secret' => 'GANTI_64_KARAKTER_ACAK',
    // Koordinator utama: selalu bisa masuk dan mengelola akun. Koordinator lain: php cron/buat_koordinator.php email "Nama".
    'owner_email' => 'GANTI@email.com',
    // Nomor WhatsApp koordinator untuk tombol "Minta akses" di halaman login (format 62812…). Kosongkan kalau tidak dipakai.
    'admin_whatsapp' => '',
    // Pengirim kode login. Di server: email domain Hostinger (hPanel → Emails), mis. radar@domainmu.com.
    // mode 'log' = KHUSUS LOCALHOST: email tidak dikirim, hanya ditulis ke radar-mail.log.
    'mail' => [
        'mode'      => 'smtp',
        'host'      => 'smtp.gmail.com',      // Gmail gratis (maks. ±500 email/hari)
        'port'      => 465,
        'secure'    => 'ssl',          // 465 = ssl, 587 = tls
        'user'      => 'email@contoh.com',
        'pass'      => 'GANTI_APP_PASSWORD',  // App Password Google 16 huruf (bukan password Gmail)
        'from'      => 'email@contoh.com',   // Gmail wajib sama dengan user
        'from_name' => 'Artist Radar',
    ],
    // Nama yang tidak boleh tampil di label kata kunci (dashboard & Telegram). Teks post aslinya tidak diubah.
    'hidden_terms' => ['jru', 'jaringan rumah usaha'],

    // ---- v2: kata kunci ----
    'x_reply_to' => 'jruhub',            // semua balasan ke akun ini ikut kelompok utama (to:jruhub)
    // Akun sendiri (pantau untuk evaluasi diri). Post DARI akun ini dan balasan KE akun ini tidak dicari (-from: -to:).
    // Temuan utama yang hanya menyebut self_terms masuk HANYA kalau cocok aturan warna merah/kuning (nada negatif), lalu selalu merah.
    // 'self_accounts' => ['akunstudio_a', 'akunstudio_b'],
    // 'self_terms' => ['studioa', 'akunstudio_a', 'studiob', 'studiob_alt', 'akunstudio_b', 'studioa studio'],
    // Kata pengecualian untuk kelompok terkait (tanpa tanda minus). Setiap kata memakan ±(panjang+2) karakter dari 512.
    // Kata utama yang dikecualikan di query terkait. Hapus baris ini = semua kata utama dikecualikan (query lebih panjang).
    'terkait_negate_utama' => ['jruhub'],
    'x_exclude_terms' => ['crypto', 'bitcoin', 'btc', 'forex', 'saham', 'stock', 'stocks', 'trading', 'nft', 'airdrop', 'token', 'real estate', 'lowongan', 'loker'],

    // ---- v2: warna & Telegram ----
    'utama_min_color' => 'kuning',       // post kelompok utama (menyebut nama / balasan ke akun) minimal warna ini
    'color_reach_threshold' => 50,       // kuning naik jadi merah kalau suka + repost + kutipan >= angka ini
    'digest_max' => 15,                  // maks. baris per digest kuning per jam
    'tg_invite_url' => '',               // link undangan grup (https://t.me/+xxxx) untuk tombol "Gabung grup Telegram"
    'tg_bot_username' => '',             // tanpa @; kosong = diambil otomatis lewat getMe
    'tg_owner_chat_id' => '',            // chat id pribadi koordinator utama (untuk kiriman file backup)
    'backup_send_to_owner' => false,     // true = file backup mingguan juga dikirim ke chat pribadi di atas

    // ---- v2: arsip bukti & backup (di LUAR public_html) ----
    'archive_dir' => '',                 // kosong = <folder proyek>/arsip
    'backup_dir' => '',                  // kosong = <folder proyek>/cadangan/db
    'backup_method' => 'auto',           // auto = mysqldump kalau ada, kalau tidak ekspor PHP; 'php' = selalu ekspor PHP

    // ---- v2: draf respons Claude (hanya draf, dibuat lewat tombol, tidak pernah dikirim ke X) ----
    'anthropic_api_key' => 'GANTI',      // console.anthropic.com → API Keys. Pasang juga spend limit di console.
    'claude_model' => 'claude-sonnet-5-5',
    'claude_monthly_budget_usd' => 10,   // tombol draf mati otomatis kalau biaya bulan ini + cadangan > batas
    'claude_draft_reserve_usd' => 0.25,  // perkiraan biaya terburuk satu draf
    'claude_drafts_per_hour' => 10,      // per member
    'claude_effort' => 'medium',         // low / medium / high
    'claude_fallbacks' => 'default',     // '' = matikan fallback model server-side
    // Harga USD per 1 juta token (docs.claude.com → pricing, dicek 2 Des 2026). Ubah kalau harga berubah.
    'claude_prices' => ['input' => 2.00, 'output' => 10.00, 'cache_write' => 2.50, 'cache_read' => 0.10],

    // Peringatan lonjakan: jumlah 1 jam terakhir >= faktor × rata-rata per jam 7 hari, dan minimal N
    'spike_factor' => 3,
    'spike_min' => 5,
];
