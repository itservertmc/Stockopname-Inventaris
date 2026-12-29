<?php
declare(strict_types=1);

$allowed = [
    'index.php',
    'login.php',
    'logout.php',
    'opname.php',
    'detail.php',
    'form_aset.php',
    'hapus_aset.php',
    'cetak_stiker.php',
    'export_csv.php',
    'import_csv.php',
    'kelola_user.php',
    'berita_acara.php',
];

$reqPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
$page = ltrim($reqPath, '/');
if ($page === '') {
    $page = 'index.php';
}

if (str_contains($page, '/') || str_contains($page, '\\') || str_contains($page, '..') || !in_array($page, $allowed, true)) {
    http_response_code(404);
    exit('Not Found');
}

$target = dirname(__DIR__) . DIRECTORY_SEPARATOR . $page;
if (!is_file($target)) {
    http_response_code(404);
    exit('Not Found');
}

$_SERVER['SCRIPT_NAME'] = '/' . $page;
$_SERVER['PHP_SELF'] = '/' . $page;

chdir(dirname($target));
require $target;
