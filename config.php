<?php
declare(strict_types=1);

if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

if (!defined('APP_DEBUG')) {
    define('APP_DEBUG', false);
}

ini_set('log_errors', '1');
ini_set('display_errors', APP_DEBUG ? '1' : '0');

function is_https_request(): bool
{
    return (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
        ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) ||
        strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
    );
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => is_https_request(),
        'httponly' => true,
        'samesite' => 'Lax', // Aman dari CSRF lintas situs, tetap terbawa saat scan QR eksternal
    ]);
    session_start();
}

date_default_timezone_set('Asia/Jakarta');

// Konfigurasi database: untuk hosting/produksi, salin config.local.example.php -> config.local.php
if (!defined('DB_HOST')) {
    define('DB_HOST', '127.0.0.1');
}
if (!defined('DB_NAME')) {
    define('DB_NAME', 'inventaris_it_tm');
}
if (!defined('DB_USER')) {
    define('DB_USER', 'root');
}
if (!defined('DB_PASS')) {
    define('DB_PASS', '');
}

// Kosongkan '' agar otomatis mengikuti domain & HTTPS saat ini, atau isi di config.local.php
if (!defined('APP_BASE_URL')) {
    define('APP_BASE_URL', '');
}

// Batas idle session (detik): 28800 = 8 jam kerja opname
define('SESSION_IDLE_TIMEOUT', 28800);

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false, // Native prepared statement (anti SQL Injection)
        ]);
    }
    return $pdo;
}

function e($val): string
{
    return htmlspecialchars((string)($val ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify(): void
{
    $sent = $_POST['csrf_token'] ?? '';
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(403);
        exit('CSRF token tidak valid.');
    }
}

function flash_set(string $type, string $msg): void
{
    $_SESSION['flash'] = ['type' => $type, 'msg' => $msg];
}

function flash_get(): ?array
{
    if (!empty($_SESSION['flash'])) {
        $f = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $f;
    }
    return null;
}

function safe_redirect_path(?string $target, string $default = 'index.php'): string
{
    $target = trim((string)($target ?? ''));
    if ($target === '' || str_starts_with($target, '//') || preg_match('/[\r\n\\\\]/', $target)) {
        return $default;
    }
    $parts = parse_url($target);
    if (
        $parts === false ||
        isset($parts['scheme']) ||
        isset($parts['host']) ||
        isset($parts['user']) ||
        isset($parts['pass'])
    ) {
        return $default;
    }

    $path = ltrim((string)($parts['path'] ?? ''), '/');
    $allowedPages = [
        'index.php',
        'opname.php',
        'detail.php',
        'form_aset.php',
        'cetak_stiker.php',
        'export_csv.php',
        'import_csv.php',
    ];
    if (!in_array($path, $allowedPages, true)) {
        return $default;
    }

    $query = (isset($parts['query']) && $parts['query'] !== '') ? '?' . $parts['query'] : '';
    return $path . $query;
}

function current_user(): ?array
{
    return (!empty($_SESSION['user']) && is_array($_SESSION['user'])) ? $_SESSION['user'] : null;
}

function is_logged_in(): bool
{
    $user = current_user();
    if ($user === null || empty($user['id'])) {
        return false;
    }
    $lastActivity = (int)($_SESSION['last_activity'] ?? 0);
    if ($lastActivity > 0 && (time() - $lastActivity) > SESSION_IDLE_TIMEOUT) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        return false;
    }
    return true;
}

function require_login(): void
{
    if (is_logged_in()) {
        // Verifikasi ulang status aktif & role user di database sekali per request
        static $verified = false;
        if (!$verified) {
            $verified = true;
            $u = current_user();
            $stmt = db()->prepare(
                'SELECT id, username, nama_lengkap, role, is_active FROM users WHERE id = ? LIMIT 1'
            );
            $stmt->execute([(int)$u['id']]);
            $row = $stmt->fetch();

            if (!$row || (int)$row['is_active'] !== 1) {
                $_SESSION = [];
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_regenerate_id(true);
                }
                flash_set('error', 'Akun tidak aktif atau telah dihapus. Silakan login kembali.');
                header('Location: login.php');
                exit;
            }

            $_SESSION['user'] = [
                'id'           => (int)$row['id'],
                'username'     => (string)$row['username'],
                'nama_lengkap' => (string)$row['nama_lengkap'],
                'role'         => (string)$row['role'],
            ];
        }

        $_SESSION['last_activity'] = time();
        return;
    }

    $next = 'index.php';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $script = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
        $qs = (string)($_SERVER['QUERY_STRING'] ?? '');
        $next = safe_redirect_path($script . ($qs !== '' ? '?' . $qs : ''));
        if ($next !== 'index.php') {
            flash_set('error', 'Silakan login terlebih dahulu untuk membuka halaman tersebut.');
        }
    } else {
        flash_set('error', 'Sesi login telah berakhir. Silakan login ulang.');
    }

    header('Location: login.php?next=' . rawurlencode($next));
    exit;
}

function require_role(string ...$roles): void
{
    require_login();
    $u = current_user();
    if ($u === null || !in_array((string)$u['role'], $roles, true)) {
        http_response_code(403);
        exit('Akses ditolak. Anda tidak memiliki izin untuk aksi ini. <a href="index.php">Kembali</a>');
    }
}

function rupiah($num): string
{
    if ($num === null || $num === '') {
        return '-';
    }
    return 'Rp ' . number_format((float)$num, 0, ',', '.');
}

function base_url(): string
{
    if (defined('APP_BASE_URL') && APP_BASE_URL !== '') {
        return rtrim(APP_BASE_URL, '/');
    }
    $scheme = is_https_request() ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    return $scheme . '://' . $host . $dir;
}

function build_qr_payload(array $a, string $mode = 'text', string $company = 'TM CONSULTANT'): string
{
    if ($mode === 'url') {
        return base_url() . '/opname.php?kode=' . rawurlencode((string)$a['kode_inventaris']);
    }

    $specParts = array_filter([
        trim((string)($a['processor'] ?? '')),
        trim((string)($a['ram'] ?? '')),
        trim((string)($a['storage'] ?? '')),
    ]);
    $merkTipe = trim(trim((string)($a['merk'] ?? '')) . ' ' . trim((string)($a['tipe'] ?? '')));

    $lines = [
        $company,
        'KODE: ' . ($a['kode_inventaris'] ?? '-'),
        'ASET: ' . ($a['nama_aset'] ?? '-'),
    ];
    if ($merkTipe !== '') {
        $lines[] = 'MERK: ' . $merkTipe;
    }
    if (!empty($specParts)) {
        $lines[] = 'SPEK: ' . implode(' | ', $specParts);
    }
    if (!empty($a['tanggal_beli'])) {
        $lines[] = 'BELI: ' . $a['tanggal_beli'];
    }
    $lok = $a['kode_lokasi'] ?? '-';
    $usr = trim((string)($a['pemakai'] ?? '')) ?: '-';
    $lines[] = 'LOK: ' . $lok . ' / ' . $usr;
    $lines[] = 'QTY: ' . (int)($a['qty_lapangan'] ?? 1) . ' (C:' . (int)($a['qty_catatan'] ?? 0) . ')';
    $lines[] = 'KOND: ' . (trim((string)($a['kondisi'] ?? '')) ?: 'NORMAL');
    $lines[] = 'OPN: ' . ($a['status_opname'] ?? 'BELUM_DICEK');

    return implode("\n", $lines);
}

function get_stiker_setting(): array
{
    $row = db()->query('SELECT * FROM pengaturan_stiker WHERE id = 1')->fetch();
    return $row ?: [
        'nama_perusahaan' => 'TM CONSULTANT',
        'subjudul'        => 'TAX & MANAGEMENT',
        'lebar_mm'        => 50,
        'tinggi_mm'       => 25,
        'kolom_a4'        => 5,
        'baris_a4'        => 7,
        'orientasi_a4'    => 'landscape',
        'gap_x_mm'        => 3,
        'gap_y_mm'        => 2,
    ];
}

function status_label(string $status): string
{
    return match ($status) {
        'SESUAI'          => 'Sesuai',
        'PERLU_PERBAIKAN' => 'Perlu perbaikan',
        'HILANG'          => 'Hilang',
        'DIHAPUSKAN'      => 'Dihapuskan',
        default           => 'Belum dicek',
    };
}

function status_pill_class(string $status): string
{
    return match ($status) {
        'SESUAI'          => 'bg-emerald-50 text-emerald-700 ring-1 ring-inset ring-emerald-600/20',
        'PERLU_PERBAIKAN' => 'bg-amber-50 text-amber-800 ring-1 ring-inset ring-amber-600/25',
        'HILANG'          => 'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/20',
        'DIHAPUSKAN'      => 'bg-slate-100 text-slate-600 ring-1 ring-inset ring-slate-500/20',
        default           => 'bg-slate-100 text-slate-600 ring-1 ring-inset ring-slate-400/25',
    };
}

function status_dot_class(string $status): string
{
    return match ($status) {
        'SESUAI'          => 'bg-emerald-500',
        'PERLU_PERBAIKAN' => 'bg-amber-500',
        'HILANG'          => 'bg-rose-500',
        default           => 'bg-slate-400',
    };
}

function status_badge_class(string $status): string
{
    return match ($status) {
        'SESUAI'          => 'bg-emerald-100 text-emerald-800 border-emerald-200',
        'PERLU_PERBAIKAN' => 'bg-amber-100 text-amber-800 border-amber-200',
        'HILANG'          => 'bg-rose-100 text-rose-800 border-rose-200',
        'DIHAPUSKAN'      => 'bg-slate-200 text-slate-700 border-slate-300',
        default           => 'bg-slate-100 text-slate-600 border-slate-200',
    };
}