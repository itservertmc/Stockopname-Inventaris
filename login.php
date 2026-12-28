<?php
declare(strict_types=1);
require __DIR__ . '/config.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, no-cache, must-revalidate');

$next = safe_redirect_path($_POST['next'] ?? $_GET['next'] ?? 'index.php');

if (is_logged_in()) {
    header('Location: ' . $next);
    exit;
}

$pdo = db();
$errorMsg = '';
$usernameInput = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $usernameInput = trim((string)($_POST['username'] ?? ''));
    $password = (string)($_POST['password'] ?? ''); // Jangan di-trim agar spasi password tetap valid
    $userKey = substr(strtolower($usernameInput), 0, 50);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    $windowStart = date('Y-m-d H:i:s', time() - 900); // Jendela 15 menit
    $oldCutoff = date('Y-m-d H:i:s', time() - 86400); // Bersihkan log > 24 jam

    try {
        $pdo->prepare('DELETE FROM login_attempts WHERE attempted_at < ?')->execute([$oldCutoff]);

        // Cek batas percobaan gagal: maks 5 per (username + IP) atau 15 per IP dalam 15 menit
        $cntUserIp = $pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE username = ? AND ip_address = ? AND attempted_at >= ?'
        );
        $cntUserIp->execute([$userKey, $ip, $windowStart]);

        $cntIp = $pdo->prepare(
            'SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at >= ?'
        );
        $cntIp->execute([$ip, $windowStart]);

        if ((int)$cntUserIp->fetchColumn() >= 5 || (int)$cntIp->fetchColumn() >= 15) {
            $errorMsg = 'Terlalu banyak percobaan login gagal. Silakan tunggu 15 menit.';
        } elseif ($usernameInput === '' || $password === '') {
            $errorMsg = 'Username dan password wajib diisi.';
        } else {
            $user = false;
            if (strlen($usernameInput) <= 50) {
                // Prepared statement penuh — password TIDAK pernah dimasukkan ke query SQL
                $stmt = $pdo->prepare(
                    'SELECT id, username, nama_lengkap, password_hash, role, is_active
                     FROM users
                     WHERE username = ?
                     LIMIT 1'
                );
                $stmt->execute([$usernameInput]);
                $user = $stmt->fetch();
            }

            // Dummy bcrypt hash untuk menyamakan waktu respons saat username tidak ada (cegah enumerasi user)
            $dummyHash = '$2y$10$TKh8H1.PfQx37YgCzwiKb.KjNyWgaHb9cbcoQgdIVFlYg7B77UdFm';
            $hashToVerify = $user ? (string)$user['password_hash'] : $dummyHash;
            $passwordOk = (strlen($password) <= 255) && password_verify($password, $hashToVerify);

            if ($user && is_db_true($user['is_active']) && $passwordOk) {
                // Upgrade hash otomatis jika standar PHP berubah di masa depan
                if (password_needs_rehash((string)$user['password_hash'], PASSWORD_DEFAULT)) {
                    $newHash = password_hash($password, PASSWORD_DEFAULT);
                    $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([$newHash, (int)$user['id']]);
                }

                // Hapus hitungan gagal & catat waktu login terakhir
                $pdo->prepare('DELETE FROM login_attempts WHERE username = ? AND ip_address = ?')
                    ->execute([$userKey, $ip]);
                $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')
                    ->execute([(int)$user['id']]);

                // Regenerate session ID & CSRF token (anti session fixation)
                session_regenerate_id(true);
                unset($_SESSION['csrf_token']);
                csrf_token();

                $_SESSION['user'] = [
                    'id'           => (int)$user['id'],
                    'username'     => (string)$user['username'],
                    'nama_lengkap' => (string)$user['nama_lengkap'],
                    'role'         => (string)$user['role'],
                ];
                $_SESSION['last_activity'] = time();

                header('Location: ' . $next);
                exit;
            }

            // Catat percobaan gagal dengan prepared statement
            $pdo->prepare(
                'INSERT INTO login_attempts (username, ip_address, attempted_at) VALUES (?, ?, NOW())'
            )->execute([$userKey, $ip]);

            // Pesan umum agar penyerang tidak tahu apakah username terdaftar atau tidak
            $errorMsg = 'Username atau password salah.';
        }
    } catch (Throwable $ex) {
        error_log('Login error: ' . $ex->getMessage());
        $errorMsg = 'Terjadi gangguan pada server. Silakan coba lagi.';
    }
}

$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$flash = flash_get();
$csrf = csrf_token();
$loggedOut = isset($_GET['logged_out']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Masuk — Inventaris IT <?= e($company) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: { sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'] },
          colors: {
            tm: {
              navy: '#003b6f',
              'navy-deep': '#002c54',
              cobalt: '#0f52ba',
              'cobalt-hover': '#0c4399',
              soft: '#edf3fb',
              mist: '#f3f5f8',
            },
          },
          boxShadow: {
            sheet: '0 1px 2px rgba(0, 59, 111, 0.04), 0 18px 40px -16px rgba(0, 44, 84, 0.16)',
          }
        }
      }
    };
  </script>
  <style>
    body {
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
      background-color: #f3f5f8;
    }
    .brand-panel {
      background-color: #003b6f;
      background-image:
        radial-gradient(circle at 92% 14%, rgba(255, 255, 255, 0.08) 0, rgba(255, 255, 255, 0.08) 120px, transparent 121px),
        radial-gradient(circle at 12% 96%, rgba(15, 82, 186, 0.5) 0, rgba(15, 82, 186, 0.5) 210px, transparent 211px);
    }
  </style>
</head>
<body class="min-h-screen text-slate-700 flex items-center justify-center p-4 sm:p-8">

<main class="w-full max-w-4xl overflow-hidden rounded-2xl bg-white shadow-sheet border border-slate-200/90 md:grid md:grid-cols-[0.95fr_1.05fr]">
  <section class="brand-panel flex flex-col justify-between px-7 py-8 text-white sm:px-10 sm:py-10 md:min-h-[540px]">
    <div>
      <div class="inline-flex items-center rounded-xl bg-white px-3.5 py-2 shadow-sm">
        <img src="assets/tm_logo.png" alt="<?= e($company) ?>" data-company="<?= e($company) ?>" class="h-7 w-auto object-contain"
             onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'text-xs font-extrabold text-tm-navy tracking-wide whitespace-nowrap',textContent:this.dataset.company}))">
      </div>
    </div>

    <div class="mt-10 md:my-auto">
      <h1 class="max-w-sm text-2xl sm:text-3xl font-bold leading-tight tracking-tight text-white">
        Inventaris &amp; stok opname IT
      </h1>
      <p class="mt-3 max-w-sm text-sm leading-relaxed text-blue-100/90">
        Kelola daftar aset perangkat, catat hasil verifikasi lapangan, dan cetak stiker QR dalam satu sistem internal.
      </p>
    </div>

    <div class="mt-10 md:mt-0 pt-5 border-t border-white/15 flex items-center justify-between text-xs text-blue-100/75">
      <span><?= e($company) ?></span>
      <span><?= e($stiker['subjudul']) ?></span>
    </div>
  </section>

  <section class="px-6 py-8 sm:px-10 sm:py-10 md:flex md:flex-col md:justify-center md:px-12">
    <div class="mb-7">
      <h2 class="text-xl sm:text-2xl font-bold tracking-tight text-slate-900">Masuk ke akun Anda</h2>
      <p class="mt-1.5 text-sm text-slate-500">Gunakan username dan password petugas untuk melanjutkan.</p>
    </div>

    <form method="post" action="login.php" autocomplete="on" class="space-y-4 text-sm">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="next" value="<?= e($next) ?>">

      <?php if ($errorMsg !== ''): ?>
        <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-3.5 py-2.5 text-[13px] font-medium text-rose-800">
          <?= e($errorMsg) ?>
        </div>
      <?php elseif ($loggedOut): ?>
        <div role="status" class="rounded-xl border border-emerald-200 bg-emerald-50 px-3.5 py-2.5 text-[13px] font-medium text-emerald-800">
          Anda telah keluar dari sistem.
        </div>
      <?php elseif ($flash): ?>
        <div role="status" class="rounded-xl border px-3.5 py-2.5 text-[13px] font-medium <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-amber-50 border-amber-200 text-amber-800' ?>">
          <?= e($flash['msg']) ?>
        </div>
      <?php endif; ?>

      <div>
        <label for="username" class="block text-[13px] font-semibold text-slate-700">Username</label>
        <input type="text" name="username" id="username" required maxlength="50"
               value="<?= e($usernameInput) ?>" autocomplete="username" autofocus
               placeholder="Masukkan username"
               class="mt-1.5 w-full h-11 rounded-lg border border-slate-300 bg-slate-50 px-3.5 text-sm transition placeholder:text-slate-400 focus:border-tm-cobalt focus:bg-white focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15">
      </div>

      <div>
        <label for="password" class="block text-[13px] font-semibold text-slate-700">Password</label>
        <div class="relative mt-1.5">
          <input type="password" name="password" id="password" required maxlength="255"
                 autocomplete="current-password" placeholder="Masukkan password"
                 class="w-full h-11 rounded-lg border border-slate-300 bg-slate-50 px-3.5 pr-16 text-sm transition placeholder:text-slate-400 focus:border-tm-cobalt focus:bg-white focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15">
          <button type="button" id="togglePwd"
                  class="absolute right-3 top-1/2 -translate-y-1/2 rounded-md px-1.5 py-0.5 text-xs font-semibold text-tm-cobalt hover:text-tm-navy focus:outline-none focus:ring-2 focus:ring-tm-cobalt/25">
            Lihat
          </button>
        </div>
      </div>

      <button type="submit" class="mt-2 w-full h-11 rounded-lg bg-tm-navy hover:bg-tm-navy-deep text-sm font-semibold text-white shadow-sm transition focus:outline-none focus:ring-2 focus:ring-tm-cobalt/30 focus:ring-offset-2">
        Masuk
      </button>

      <p class="pt-4 border-t border-slate-100 text-center text-xs text-slate-400">
        Akses internal <?= e($company) ?>
      </p>
    </form>
  </section>
</main>

<script>
const elPwd = document.getElementById('password');
const elToggle = document.getElementById('togglePwd');
elToggle.addEventListener('click', () => {
  const show = elPwd.type === 'password';
  elPwd.type = show ? 'text' : 'password';
  elToggle.textContent = show ? 'Tutup' : 'Lihat';
});
</script>
</body>
</html>