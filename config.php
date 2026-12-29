<?php
declare(strict_types=1);

if (is_file(__DIR__ . '/config.local.php')) {
    require __DIR__ . '/config.local.php';
}

function env_val(string $key, string $default = ''): string
{
    if (array_key_exists($key, $_ENV)) {
        return (string)$_ENV[$key];
    }
    if (array_key_exists($key, $_SERVER)) {
        return (string)$_SERVER[$key];
    }
    $val = getenv($key);
    return $val !== false ? (string)$val : $default;
}

if (!defined('APP_DEBUG')) {
    define('APP_DEBUG', filter_var(env_val('APP_DEBUG', 'false'), FILTER_VALIDATE_BOOLEAN));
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

function is_db_true($val): bool
{
    if (is_bool($val)) {
        return $val;
    }
    if ($val === 't' || $val === 'T') {
        return true;
    }
    return filter_var($val, FILTER_VALIDATE_BOOLEAN);
}

date_default_timezone_set('Asia/Jakarta');

// Konfigurasi database: prioritaskan environment variables (Vercel/Supabase), lalu config.local.php, lalu default lokal
$dbUrl = trim(env_val('DATABASE_URL', env_val('POSTGRES_URL', env_val('POSTGRES_URL_NON_POOLING', env_val('POSTGRES_PRISMA_URL', '')))));
$parsedDb = $dbUrl !== '' ? parse_url($dbUrl) : false;
$parsedQuery = [];
if (is_array($parsedDb) && !empty($parsedDb['query'])) {
    parse_str($parsedDb['query'], $parsedQuery);
}

$urlScheme = is_array($parsedDb) ? strtolower((string)($parsedDb['scheme'] ?? '')) : '';
$hasPgVars = in_array($urlScheme, ['postgres', 'postgresql', 'pgsql'], true) || env_val('POSTGRES_HOST', '') !== '';
$defaultDriver = $hasPgVars ? 'pgsql' : 'mysql';

if (!defined('DB_DRIVER')) {
    $drv = strtolower(trim(env_val('DB_DRIVER', $defaultDriver)));
    define('DB_DRIVER', in_array($drv, ['pgsql', 'mysql'], true) ? $drv : 'mysql');
}
if (!defined('DB_HOST')) {
    $fallbackHost = is_array($parsedDb) ? (string)($parsedDb['host'] ?? '') : env_val('POSTGRES_HOST', '');
    define('DB_HOST', env_val('DB_HOST', $fallbackHost !== '' ? $fallbackHost : '127.0.0.1'));
}
if (!defined('DB_PORT')) {
    $defaultPort = DB_DRIVER === 'pgsql' ? '5432' : '3306';
    $urlPort = is_array($parsedDb) && isset($parsedDb['port']) ? (string)$parsedDb['port'] : $defaultPort;
    define('DB_PORT', env_val('DB_PORT', $urlPort));
}
if (!defined('DB_NAME')) {
    $urlDb = is_array($parsedDb) ? ltrim((string)($parsedDb['path'] ?? ''), '/') : env_val('POSTGRES_DATABASE', '');
    define('DB_NAME', env_val('DB_NAME', $urlDb !== '' ? $urlDb : 'inventaris_it_tm'));
}
if (!defined('DB_USER')) {
    $urlUser = is_array($parsedDb) && isset($parsedDb['user']) ? rawurldecode((string)$parsedDb['user']) : env_val('POSTGRES_USER', '');
    define('DB_USER', env_val('DB_USER', $urlUser !== '' ? $urlUser : 'root'));
}
if (!defined('DB_PASS')) {
    $urlPass = is_array($parsedDb) && isset($parsedDb['pass']) ? rawurldecode((string)$parsedDb['pass']) : env_val('POSTGRES_PASSWORD', '');
    define('DB_PASS', env_val('DB_PASS', $urlPass));
}
if (!defined('DB_SSLMODE')) {
    $defaultSsl = (DB_DRIVER === 'pgsql' && !in_array(DB_HOST, ['127.0.0.1', 'localhost'], true)) ? 'require' : '';
    define('DB_SSLMODE', env_val('DB_SSLMODE', (string)($parsedQuery['sslmode'] ?? $defaultSsl)));
}

// Kosongkan '' agar otomatis mengikuti domain & HTTPS saat ini, atau isi lewat APP_BASE_URL
if (!defined('APP_BASE_URL')) {
    define('APP_BASE_URL', env_val('APP_BASE_URL', ''));
}

// Batas idle session (detik): 28800 = 8 jam kerja opname
define('SESSION_IDLE_TIMEOUT', 28800);

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        if (DB_DRIVER === 'pgsql') {
            $dsn = 'pgsql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME;
            if (DB_SSLMODE !== '') {
                $dsn .= ';sslmode=' . DB_SSLMODE;
            }
            $emulate = ((string)DB_PORT === '6543');
        } else {
            $dsn = 'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4';
            $emulate = false;
        }
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => $emulate,
        ]);
    }
    return $pdo;
}

/**
 * Simpan session PHP ke database saat berjalan di serverless (Vercel) agar login & CSRF
 * konsisten lintas invocation.
 */
final class PdoSessionHandler implements SessionHandlerInterface
{
    private function ensureTable(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS php_sessions (
                id VARCHAR(128) PRIMARY KEY,
                data TEXT NOT NULL,
                updated_at BIGINT NOT NULL
            )'
        );
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $pdo = db();
        try {
            $stmt = $pdo->prepare('SELECT data, updated_at FROM php_sessions WHERE id = ? LIMIT 1');
            $stmt->execute([$id]);
            $row = $stmt->fetch();
        } catch (PDOException $ex) {
            $state = (string)($ex->errorInfo[0] ?? $ex->getCode());
            if (!in_array($state, ['42P01', '42S02'], true)) {
                throw $ex;
            }
            $this->ensureTable($pdo);
            return '';
        }
        if (!$row || ((int)$row['updated_at'] + SESSION_IDLE_TIMEOUT) < time()) {
            return '';
        }
        return (string)$row['data'];
    }

    public function write(string $id, string $data): bool
    {
        $pdo = db();
        $sql = DB_DRIVER === 'pgsql'
            ? 'INSERT INTO php_sessions (id, data, updated_at) VALUES (?, ?, ?)
               ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data, updated_at = EXCLUDED.updated_at'
            : 'INSERT INTO php_sessions (id, data, updated_at) VALUES (?, ?, ?)
               ON DUPLICATE KEY UPDATE data = VALUES(data), updated_at = VALUES(updated_at)';
        try {
            $pdo->prepare($sql)->execute([$id, $data, time()]);
        } catch (PDOException $ex) {
            $state = (string)($ex->errorInfo[0] ?? $ex->getCode());
            if (!in_array($state, ['42P01', '42S02'], true)) {
                throw $ex;
            }
            $this->ensureTable($pdo);
            $pdo->prepare($sql)->execute([$id, $data, time()]);
        }
        return true;
    }

    public function destroy(string $id): bool
    {
        try {
            db()->prepare('DELETE FROM php_sessions WHERE id = ?')->execute([$id]);
        } catch (PDOException) {
            return true;
        }
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        try {
            $stmt = db()->prepare('DELETE FROM php_sessions WHERE updated_at < ?');
            $stmt->execute([time() - $max_lifetime]);
            return $stmt->rowCount();
        } catch (PDOException) {
            return 0;
        }
    }
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $useDbSession = env_val('SESSION_DRIVER', '') === 'db' || env_val('VERCEL', '') !== '';
    if ($useDbSession) {
        session_set_save_handler(new PdoSessionHandler(), true);
    }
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

function entitas_order_sql(string $alias = 'a'): string
{
    $col = $alias !== '' ? $alias . '.entitas' : 'entitas';
    return "CASE {$col} WHEN 'INVE' THEN 1 WHEN 'PT' THEN 2 WHEN 'CV' THEN 3 WHEN 'SN' THEN 4 WHEN 'BLM' THEN 5 ELSE 6 END";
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
        'kelola_user.php',
        'berita_acara.php',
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

            if (!$row || !is_db_true($row['is_active'])) {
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

function is_admin(): bool
{
    $u = current_user();
    return $u !== null && strtoupper((string)($u['role'] ?? '')) === 'ADMIN';
}

function role_label(string $role): string
{
    return strtoupper($role) === 'ADMIN' ? 'Admin' : 'Staff';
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

function unit_suffix(int $index): string
{
    $s = '';
    $n = $index;
    do {
        $s = chr(65 + ($n % 26)) . $s;
        $n = intdiv($n, 26) - 1;
    } while ($n >= 0);
    return $s;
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