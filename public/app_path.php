<?php
// Lokasi folder proyek (yang berisi config.php, src/, cron/).
// Di Hostinger: taruh proyek di /home/USER/artist-radar dan isi folder public/ ke public_html/radar/,
// lalu ganti baris di bawah jadi: define('APP_ROOT', '/home/USER/artist-radar');
define('APP_ROOT', dirname(__DIR__));
