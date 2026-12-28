<?php
// Salin file ini menjadi config.local.php di server hosting, lalu sesuaikan kredensialnya.
define('APP_DEBUG', false);

define('DB_HOST', 'localhost');
define('DB_NAME', 'nama_database_hosting');
define('DB_USER', 'user_database_hosting');
define('DB_PASS', 'password_database_hosting');

// Opsional: isi domain HTTPS jika ingin QR selalu memakai domain kanonik
// define('APP_BASE_URL', 'https://inventaris.domainanda.com');
