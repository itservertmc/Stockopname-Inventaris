<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_role('ADMIN');

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, no-cache, must-revalidate');

$pdo = db();
$loggedUser = current_user();
$myId = (int)($loggedUser['id'] ?? 0);
$validRoles = ['ADMIN', 'PETUGAS'];

$isRowActive = static fn($val): bool => function_exists('is_db_true') ? is_db_true($val) : ((int)$val === 1);
$dbActiveParam = static fn(bool $active): bool|int => (defined('DB_DRIVER') && DB_DRIVER === 'pgsql') ? $active : ($active ? 1 : 0);

// Handle POST: Create, Update, Delete user
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $username = trim((string)($_POST['username'] ?? ''));
        $nama = trim((string)($_POST['nama_lengkap'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $role = strtoupper(trim((string)($_POST['role'] ?? 'PETUGAS')));
        $isActive = isset($_POST['is_active']);

        if (!preg_match('/^[a-zA-Z0-9._-]{3,50}$/', $username)) {
            flash_set('error', 'Username 3–50 karakter (huruf, angka, titik, underscore, atau strip).');
        } elseif ($nama === '' || strlen($nama) > 100) {
            flash_set('error', 'Nama lengkap wajib diisi (maks 100 karakter).');
        } elseif (strlen($password) < 8 || strlen($password) > 72) {
            flash_set('error', 'Password wajib 8–72 karakter.');
        } elseif (!in_array($role, $validRoles, true)) {
            flash_set('error', 'Role tidak valid.');
        } else {
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare(
                    'INSERT INTO users (username, nama_lengkap, password_hash, role, is_active) VALUES (?, ?, ?, ?, ?)'
                );
                $stmt->execute([$username, $nama, $hash, $role, $dbActiveParam($isActive)]);
                flash_set('success', 'Akun "' . $username . '" (' . role_label($role) . ') berhasil ditambahkan.');
            } catch (PDOException $ex) {
                if ((int)($ex->errorInfo[1] ?? 0) === 1062 || (string)($ex->errorInfo[0] ?? '') === '23505') {
                    flash_set('error', 'Username "' . $username . '" sudah digunakan.');
                } else {
                    error_log('Create user error: ' . $ex->getMessage());
                    flash_set('error', 'Gagal menambah akun.');
                }
            }
        }
        header('Location: kelola_user.php');
        exit;
    }

    if ($action === 'update') {
        $targetId = (int)($_POST['id'] ?? 0);
        $nama = trim((string)($_POST['nama_lengkap'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $role = strtoupper(trim((string)($_POST['role'] ?? 'PETUGAS')));
        $isActive = isset($_POST['is_active']);

        $chk = $pdo->prepare('SELECT id, username, role, is_active FROM users WHERE id = ? LIMIT 1');
        $chk->execute([$targetId]);
        $target = $chk->fetch();

        if (!$target) {
            flash_set('error', 'Akun tidak ditemukan.');
        } elseif ($nama === '' || strlen($nama) > 100) {
            flash_set('error', 'Nama lengkap wajib diisi (maks 100 karakter).');
        } elseif (!in_array($role, $validRoles, true)) {
            flash_set('error', 'Role tidak valid.');
        } elseif ($password !== '' && (strlen($password) < 8 || strlen($password) > 72)) {
            flash_set('error', 'Password baru minimal 8 karakter dan maksimal 72 karakter.');
        } elseif ($targetId === $myId && ($role !== 'ADMIN' || !$isActive)) {
            flash_set('error', 'Anda tidak dapat menurunkan role atau menonaktifkan akun yang sedang dipakai.');
        } else {
            // Lindungi admin aktif terakhir agar sistem tidak terkunci
            $wasActiveAdmin = strtoupper((string)$target['role']) === 'ADMIN' && $isRowActive($target['is_active']);
            $losesAdmin = $wasActiveAdmin && ($role !== 'ADMIN' || !$isActive);
            if ($losesAdmin) {
                $adminCount = 0;
                foreach ($pdo->query("SELECT is_active FROM users WHERE role = 'ADMIN'")->fetchAll() as $ar) {
                    if ($isRowActive($ar['is_active'])) {
                        $adminCount++;
                    }
                }
                if ($adminCount <= 1) {
                    flash_set('error', 'Tidak dapat mengubah role atau menonaktifkan admin aktif terakhir.');
                    header('Location: kelola_user.php');
                    exit;
                }
            }

            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $upd = $pdo->prepare(
                    'UPDATE users SET nama_lengkap = ?, role = ?, is_active = ?, password_hash = ? WHERE id = ?'
                );
                $upd->execute([$nama, $role, $dbActiveParam($isActive), $hash, $targetId]);
            } else {
                $upd = $pdo->prepare(
                    'UPDATE users SET nama_lengkap = ?, role = ?, is_active = ? WHERE id = ?'
                );
                $upd->execute([$nama, $role, $dbActiveParam($isActive), $targetId]);
            }

            if ($targetId === $myId) {
                $_SESSION['user']['nama_lengkap'] = $nama;
            }
            flash_set('success', 'Akun "' . $target['username'] . '" berhasil diperbarui.');
        }
        header('Location: kelola_user.php');
        exit;
    }

    if ($action === 'delete') {
        $targetId = (int)($_POST['id'] ?? 0);
        if ($targetId === $myId) {
            flash_set('error', 'Anda tidak dapat menghapus akun yang sedang login.');
            header('Location: kelola_user.php');
            exit;
        }

        $chk = $pdo->prepare('SELECT id, username, role, is_active FROM users WHERE id = ? LIMIT 1');
        $chk->execute([$targetId]);
        $target = $chk->fetch();

        if (!$target) {
            flash_set('error', 'Akun tidak ditemukan.');
        } else {
            if (strtoupper((string)$target['role']) === 'ADMIN' && $isRowActive($target['is_active'])) {
                $adminCount = 0;
                foreach ($pdo->query("SELECT is_active FROM users WHERE role = 'ADMIN'")->fetchAll() as $ar) {
                    if ($isRowActive($ar['is_active'])) {
                        $adminCount++;
                    }
                }
                if ($adminCount <= 1) {
                    flash_set('error', 'Tidak dapat menghapus admin aktif terakhir.');
                    header('Location: kelola_user.php');
                    exit;
                }
            }

            $del = $pdo->prepare('DELETE FROM users WHERE id = ?');
            $del->execute([$targetId]);
            flash_set('success', 'Akun "' . $target['username'] . '" berhasil dihapus.');
        }
        header('Location: kelola_user.php');
        exit;
    }
}

$users = $pdo->query(
    'SELECT id, username, nama_lengkap, role, is_active, last_login_at, created_at
     FROM users
     ORDER BY CASE WHEN role = \'ADMIN\' THEN 0 ELSE 1 END, username ASC'
)->fetchAll();

$totalUsers = count($users);
$countAdmin = 0;
$countStaff = 0;
$countActive = 0;
foreach ($users as $u) {
    if (strtoupper((string)$u['role']) === 'ADMIN') {
        $countAdmin++;
    } else {
        $countStaff++;
    }
    if ($isRowActive($u['is_active'])) {
        $countActive++;
    }
}

$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$flash = flash_get();
$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Kelola User &amp; Role — <?= e($company) ?></title>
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
            sheet: '0 1px 2px rgba(0, 59, 111, 0.04), 0 4px 16px -4px rgba(15, 23, 42, 0.06)',
            ledger: '0 10px 28px -12px rgba(0, 59, 111, 0.28)',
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
    .tabular-nums { font-variant-numeric: tabular-nums; }
    .ledger-surface {
      background-color: #003b6f;
      background-image:
        radial-gradient(circle at 96% 18%, rgba(255, 255, 255, 0.08) 0, rgba(255, 255, 255, 0.08) 110px, transparent 111px),
        radial-gradient(circle at 100% 100%, rgba(15, 82, 186, 0.45) 0, rgba(15, 82, 186, 0.45) 220px, transparent 221px);
    }
    @media (prefers-reduced-motion: no-preference) {
      .modal-open .modal-panel { animation: panelIn 180ms cubic-bezier(0.16, 1, 0.3, 1); }
      @keyframes panelIn {
        from { opacity: 0; transform: translateY(8px) scale(0.985); }
        to { opacity: 1; transform: translateY(0) scale(1); }
      }
    }
    :focus-visible { outline: 2px solid #0f52ba; outline-offset: 2px; }
    input:focus-visible, select:focus-visible { outline: none; }
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-5xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-3">
    <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
      <a href="index.php" title="Kembali ke inventaris" aria-label="Kembali ke inventaris"
         class="group inline-flex items-center justify-center sm:justify-start gap-1.5 h-9 w-9 sm:w-auto sm:px-3 rounded-lg bg-slate-50 hover:bg-tm-soft text-slate-600 hover:text-tm-navy border border-slate-200 hover:border-tm-cobalt/30 text-xs font-semibold transition shrink-0">
        <svg class="w-4 h-4 transition-transform duration-200 group-hover:-translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
        <span class="hidden sm:inline">Kembali</span>
      </a>
      <div class="h-6 w-px bg-slate-200 shrink-0"></div>
      <a href="index.php" class="flex items-center gap-2.5 min-w-0" title="Ke daftar inventaris">
        <img src="assets/tm_logo.png" alt="<?= e($company) ?>" data-company="<?= e($company) ?>" class="h-7 sm:h-8 w-auto object-contain shrink-0"
             onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'text-sm font-extrabold text-tm-navy tracking-tight whitespace-nowrap',textContent:this.dataset.company}))">
        <div class="hidden md:block h-6 w-px bg-slate-200 shrink-0"></div>
        <div class="hidden md:block min-w-0">
          <div class="text-[14px] font-bold text-slate-900 leading-tight truncate">Kelola user &amp; role</div>
          <div class="text-[11.5px] text-slate-500 leading-tight truncate">Dashboard backend admin</div>
        </div>
      </a>
    </div>

    <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
      <button type="button" onclick="openModal('createModal')"
              class="inline-flex items-center gap-1.5 h-9 px-3 sm:px-3.5 rounded-lg bg-tm-cobalt hover:bg-tm-cobalt-hover text-white text-xs font-semibold shadow-sm transition">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14M5 12h14"/></svg>
        <span class="hidden sm:inline">Tambah user</span>
        <span class="sm:hidden">Tambah</span>
      </button>
      <div class="flex items-center gap-2 pl-2 ml-0.5 border-l border-slate-200">
        <div class="hidden md:block text-right leading-tight">
          <div class="text-xs font-semibold text-slate-800"><?= e($loggedUser['nama_lengkap'] ?? $loggedUser['username']) ?></div>
          <div class="text-[11px] text-slate-400"><?= e(role_label((string)($loggedUser['role'] ?? 'ADMIN'))) ?></div>
        </div>
        <form method="post" action="logout.php" class="inline">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <button type="submit" title="Keluar" aria-label="Keluar" class="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
          </button>
        </form>
      </div>
    </div>
  </div>
</header>

<main class="max-w-5xl w-full mx-auto px-4 sm:px-6 py-5 sm:py-6 space-y-5 flex-1">
  <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
    <a href="index.php" class="hover:text-tm-navy font-medium transition">Daftar aset</a>
    <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
    <span class="text-slate-800 font-semibold" aria-current="page">Kelola user &amp; role</span>
  </nav>
  <?php if ($flash): ?>
    <div id="flashAlert" role="status"
         class="flex items-center justify-between gap-3 px-4 py-3 rounded-xl border text-[13px] shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <span class="font-medium"><?= e($flash['msg']) ?></span>
      <button type="button" onclick="document.getElementById('flashAlert')?.remove()" aria-label="Tutup notifikasi"
              class="opacity-60 hover:opacity-100 w-7 h-7 rounded-lg hover:bg-black/5 flex items-center justify-center text-lg leading-none">&times;</button>
    </div>
  <?php endif; ?>

  <!-- Ringkasan akun -->
  <section class="rounded-2xl overflow-hidden shadow-ledger border border-tm-navy/10 bg-white">
    <div class="ledger-surface px-5 sm:px-6 py-5 text-white">
      <h1 class="text-lg sm:text-xl font-bold tracking-tight">Manajemen akun &amp; hak akses</h1>
      <p class="text-[13px] text-blue-100/90 mt-1 max-w-2xl">
        <strong>Admin</strong> memiliki akses penuh (tambah/edit rinci/hapus aset, import CSV, kelola user).
        <strong>Staff</strong> hanya dapat update status cek opname dan mengubah data umum (lokasi, pemakai, qty lapangan, kondisi).
      </p>
    </div>
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-px bg-slate-200/80 border-t border-slate-200/80">
      <div class="bg-white px-5 py-4">
        <div class="text-[12px] font-semibold text-slate-600">Total akun</div>
        <div class="text-2xl font-bold text-tm-navy mt-1 tabular-nums"><?= $totalUsers ?></div>
      </div>
      <div class="bg-white px-5 py-4">
        <div class="text-[12px] font-semibold text-slate-600">Admin</div>
        <div class="text-2xl font-bold text-tm-cobalt mt-1 tabular-nums"><?= $countAdmin ?></div>
      </div>
      <div class="bg-white px-5 py-4">
        <div class="text-[12px] font-semibold text-slate-600">Staff (PETUGAS)</div>
        <div class="text-2xl font-bold text-slate-800 mt-1 tabular-nums"><?= $countStaff ?></div>
      </div>
      <div class="bg-white px-5 py-4">
        <div class="text-[12px] font-semibold text-slate-600">Aktif</div>
        <div class="text-2xl font-bold text-emerald-700 mt-1 tabular-nums"><?= $countActive ?></div>
      </div>
    </div>
  </section>

  <!-- Tabel User -->
  <section class="bg-white border border-slate-200/90 rounded-2xl shadow-sheet overflow-hidden">
    <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-2">
      <h2 class="font-bold text-[13.5px] text-slate-900">Daftar akun pengguna <span class="text-slate-400 font-medium tabular-nums">(<?= $totalUsers ?>)</span></h2>
      <button type="button" onclick="openModal('createModal')" class="text-xs font-semibold text-tm-cobalt hover:underline">+ Akun baru</button>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full text-[12.5px] min-w-[680px]">
        <thead class="bg-slate-50 text-slate-600 border-b border-slate-200/80 text-left">
          <tr>
            <th class="px-5 py-3 text-[11.5px] font-semibold">Username</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Nama lengkap</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Role</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Status</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Login terakhir</th>
            <th class="px-5 py-3 text-[11.5px] font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($users as $u):
            $uId = (int)$u['id'];
            $uActive = $isRowActive($u['is_active']);
            $uIsAdmin = strtoupper((string)$u['role']) === 'ADMIN';
            $uIsSelf = $uId === $myId;
            $uJson = json_encode([
                'id'           => $uId,
                'username'     => (string)$u['username'],
                'nama_lengkap' => (string)$u['nama_lengkap'],
                'role'         => strtoupper((string)$u['role']),
                'is_active'    => $uActive,
                'is_self'      => $uIsSelf,
            ], JSON_UNESCAPED_UNICODE);
          ?>
          <tr class="hover:bg-tm-soft/45 transition-colors">
            <td class="px-5 py-3.5 font-semibold text-slate-900">
              <?= e($u['username']) ?>
              <?php if ($uIsSelf): ?>
                <span class="ml-1.5 px-1.5 py-0.5 rounded bg-tm-soft text-tm-navy text-[10px] font-semibold">Anda</span>
              <?php endif; ?>
            </td>
            <td class="px-3 py-3.5 text-slate-700"><?= e($u['nama_lengkap']) ?></td>
            <td class="px-3 py-3.5">
              <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-semibold <?= $uIsAdmin ? 'bg-tm-soft text-tm-navy ring-1 ring-inset ring-tm-cobalt/20' : 'bg-slate-100 text-slate-700 ring-1 ring-inset ring-slate-300/70' ?>">
                <?= e(role_label((string)$u['role'])) ?>
              </span>
            </td>
            <td class="px-3 py-3.5">
              <span class="inline-flex items-center gap-1.5 text-[11.5px] font-semibold <?= $uActive ? 'text-emerald-700' : 'text-rose-600' ?>">
                <span class="w-1.5 h-1.5 rounded-full <?= $uActive ? 'bg-emerald-500' : 'bg-rose-500' ?>"></span>
                <?= $uActive ? 'Aktif' : 'Nonaktif' ?>
              </span>
            </td>
            <td class="px-3 py-3.5 text-slate-500 tabular-nums text-[12px]"><?= e($u['last_login_at'] ?: 'Belum pernah') ?></td>
            <td class="px-5 py-3.5 text-right whitespace-nowrap">
              <div class="inline-flex items-center gap-1">
                <button type="button" data-user="<?= e($uJson) ?>" onclick="openEditModal(this)"
                        class="h-7 px-2.5 rounded-md bg-white hover:bg-tm-soft text-slate-700 hover:text-tm-navy border border-slate-200 hover:border-tm-cobalt/30 text-[11.5px] font-medium transition">
                  Edit
                </button>
                <?php if (!$uIsSelf): ?>
                <form method="post" action="kelola_user.php" class="inline" data-username="<?= e($u['username']) ?>" onsubmit="return confirm('Hapus akun ' + this.dataset.username + '?')">
                  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $uId ?>">
                  <button type="submit" title="Hapus akun" aria-label="Hapus <?= e($u['username']) ?>"
                          class="inline-flex items-center justify-center w-7 h-7 rounded-md text-slate-400 hover:bg-rose-50 hover:text-rose-600 transition">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6M9 7V4a1 1 0 011-1h4a1 1 0 011 1v3M4 7h16"/></svg>
                  </button>
                </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>
</main>

<footer class="max-w-5xl w-full mx-auto px-4 sm:px-6 pb-7 pt-2 text-[11.5px] text-slate-500 flex flex-wrap justify-between gap-2">
  <span>&copy; <?= date('Y') ?> <?= e($company) ?>, <?= e($stiker['subjudul']) ?></span>
  <a href="index.php" class="hover:text-tm-cobalt">Kembali ke inventaris</a>
</footer>

<!-- Modal Tambah User -->
<div id="createModal" role="dialog" aria-modal="true" aria-labelledby="crTitle"
     class="hidden fixed inset-0 bg-slate-900/45 backdrop-blur-[2px] z-50 flex items-center justify-center p-4"
     onclick="if (event.target === this) closeModal('createModal')">
  <form method="post" action="kelola_user.php" class="modal-panel bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden border border-slate-200">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="create">

    <div class="px-5 py-4 bg-tm-navy text-white flex justify-between items-center">
      <div>
        <h2 id="crTitle" class="font-bold text-[15px] leading-tight">Tambah akun baru</h2>
        <p class="text-xs text-blue-200 mt-0.5">Tentukan role Admin atau Staff</p>
      </div>
      <button type="button" onclick="closeModal('createModal')" aria-label="Tutup dialog"
              class="w-8 h-8 rounded-lg text-blue-100 hover:text-white hover:bg-white/10 flex items-center justify-center text-xl leading-none transition">&times;</button>
    </div>

    <div class="p-5 space-y-3.5 text-[12.5px]">
      <div>
        <label for="cr_username" class="font-medium text-slate-600">Username <span class="text-rose-500">*</span></label>
        <input id="cr_username" name="username" required minlength="3" maxlength="50" pattern="[a-zA-Z0-9._-]+"
               placeholder="Contoh: staff2"
               class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
      </div>
      <div>
        <label for="cr_nama" class="font-medium text-slate-600">Nama lengkap <span class="text-rose-500">*</span></label>
        <input id="cr_nama" name="nama_lengkap" required maxlength="100"
               placeholder="Contoh: Budi Santoso"
               class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
      </div>
      <div>
        <label for="cr_password" class="font-medium text-slate-600">Password (min. 8 karakter) <span class="text-rose-500">*</span></label>
        <input id="cr_password" type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"
               class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
      </div>
      <div>
        <label for="cr_role" class="font-medium text-slate-600">Role</label>
        <select id="cr_role" name="role" class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
          <option value="PETUGAS" selected>Staff — update cek &amp; data umum</option>
          <option value="ADMIN">Admin — akses penuh</option>
        </select>
      </div>
      <label class="flex items-center gap-2 text-slate-700 pt-1">
        <input type="checkbox" name="is_active" value="1" checked class="rounded border-slate-300 accent-[#0f52ba]">
        <span>Akun aktif</span>
      </label>
    </div>

    <div class="px-5 py-3.5 border-t border-slate-100 flex justify-end gap-2 bg-slate-50">
      <button type="button" onclick="closeModal('createModal')" class="h-9 px-4 text-xs font-semibold text-slate-600 bg-white border border-slate-200 hover:bg-slate-200/70 rounded-lg transition">Batal</button>
      <button type="submit" class="h-9 px-5 text-xs bg-tm-cobalt hover:bg-tm-cobalt-hover text-white font-semibold rounded-lg shadow-sm transition">Simpan akun</button>
    </div>
  </form>
</div>

<!-- Modal Edit User -->
<div id="editModal" role="dialog" aria-modal="true" aria-labelledby="edTitle"
     class="hidden fixed inset-0 bg-slate-900/45 backdrop-blur-[2px] z-50 flex items-center justify-center p-4"
     onclick="if (event.target === this) closeModal('editModal')">
  <form method="post" action="kelola_user.php" class="modal-panel bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden border border-slate-200">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="update">
    <input type="hidden" name="id" id="ed_id">

    <div class="px-5 py-4 bg-tm-navy text-white flex justify-between items-center">
      <div>
        <h2 id="edTitle" class="font-bold text-[15px] leading-tight">Edit akun &amp; role</h2>
        <p class="text-xs text-blue-200 font-semibold mt-0.5" id="ed_username"></p>
      </div>
      <button type="button" onclick="closeModal('editModal')" aria-label="Tutup dialog"
              class="w-8 h-8 rounded-lg text-blue-100 hover:text-white hover:bg-white/10 flex items-center justify-center text-xl leading-none transition">&times;</button>
    </div>

    <div class="p-5 space-y-3.5 text-[12.5px]">
      <div>
        <label for="ed_nama" class="font-medium text-slate-600">Nama lengkap <span class="text-rose-500">*</span></label>
        <input id="ed_nama" name="nama_lengkap" required maxlength="100"
               class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
      </div>
      <div>
        <label for="ed_role" class="font-medium text-slate-600">Role</label>
        <select id="ed_role" name="role" class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
          <option value="PETUGAS">Staff — update cek &amp; data umum</option>
          <option value="ADMIN">Admin — akses penuh</option>
        </select>
      </div>
      <div>
        <label for="ed_password" class="font-medium text-slate-600">Password baru (opsional)</label>
        <input id="ed_password" type="password" name="password" minlength="8" maxlength="72" autocomplete="new-password"
               placeholder="Kosongkan jika tidak diganti"
               class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
      </div>
      <label class="flex items-center gap-2 text-slate-700 pt-1">
        <input type="checkbox" id="ed_active" name="is_active" value="1" class="rounded border-slate-300 accent-[#0f52ba]">
        <span>Akun aktif</span>
      </label>
      <p id="ed_self_note" class="hidden text-[11px] text-amber-800 bg-amber-50 border border-amber-200 rounded-lg px-3 py-2">
        Akun ini sedang Anda gunakan — role Admin dan status aktif terkunci di server.
      </p>
    </div>

    <div class="px-5 py-3.5 border-t border-slate-100 flex justify-end gap-2 bg-slate-50">
      <button type="button" onclick="closeModal('editModal')" class="h-9 px-4 text-xs font-semibold text-slate-600 bg-white border border-slate-200 hover:bg-slate-200/70 rounded-lg transition">Batal</button>
      <button type="submit" class="h-9 px-5 text-xs bg-tm-navy hover:bg-tm-navy-deep text-white font-semibold rounded-lg shadow-sm transition">Simpan perubahan</button>
    </div>
  </form>
</div>

<script>
function openModal(id) {
  const m = document.getElementById(id);
  m.classList.remove('hidden');
  m.classList.add('modal-open');
}
function closeModal(id) {
  const m = document.getElementById(id);
  m.classList.add('hidden');
  m.classList.remove('modal-open');
}
function openEditModal(btn) {
  const u = JSON.parse(btn.dataset.user);
  document.getElementById('ed_id').value = u.id;
  document.getElementById('ed_username').textContent = u.username;
  document.getElementById('ed_nama').value = u.nama_lengkap;
  document.getElementById('ed_role').value = u.role;
  document.getElementById('ed_active').checked = !!u.is_active;
  document.getElementById('ed_password').value = '';
  document.getElementById('ed_self_note').classList.toggle('hidden', !u.is_self);
  openModal('editModal');
}
document.addEventListener('keydown', e => {
  if (e.key === 'Escape') {
    closeModal('createModal');
    closeModal('editModal');
  }
});
</script>
</body>
</html>
