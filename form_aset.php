<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_once __DIR__ . '/ba_helper.php';
require_login();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$pdo = db();
$loggedUser = current_user();
$isAdmin = is_admin();
$validEntitas = ['INVE', 'PT', 'CV', 'SN', 'BLM'];
$validStatusKode = ['BERNOMOR', 'BELUM_BERNOMOR'];

$id = (int)($_GET['id'] ?? 0);
$kodeParam = trim((string)($_GET['kode'] ?? ''));
$isEdit = false;
$subCount = 0;
$lastPetugas = '';
$errorMsg = '';

$defaultEntitas = in_array($_GET['entitas'] ?? '', $validEntitas, true) ? (string)$_GET['entitas'] : 'INVE';
$asset = [
    'id'                      => '',
    'kode_inventaris'         => '',
    'kode_program'            => '',
    'status_kode'             => $defaultEntitas === 'BLM' ? 'BELUM_BERNOMOR' : 'BERNOMOR',
    'entitas'                 => $defaultEntitas,
    'nama_aset'               => '',
    'kategori_id'             => '',
    'merk'                    => '',
    'tipe'                    => '',
    'processor'               => '',
    'ram'                     => '',
    'storage'                 => '',
    'tanggal_beli'            => '',
    'harga'                   => '',
    'lokasi_id'               => '',
    'pemakai'                 => '',
    'qty_lapangan'            => 1,
    'qty_catatan'             => 1,
    'kondisi'                 => 'NORMAL',
    'catatan_it'              => '',
    'keputusan'               => '',
    'status_opname'           => 'BELUM_DICEK',
    'tanggal_opname_terakhir' => '',
];

// Handle POST: Create, Update, Delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'delete') {
        require_role('ADMIN');
        $delId = (int)($_POST['id'] ?? 0);
        if ($delId > 0) {
            $oldAsset = ba_asset_with_lokasi($pdo, $delId);
            $stmt = $pdo->prepare('DELETE FROM aset_inventaris WHERE id = ?');
            $stmt->execute([$delId]);
            if ($stmt->rowCount() > 0 && $oldAsset) {
                $ba = ba_create_from_asset($pdo, 'KELUAR', $oldAsset);
                flash_set('success', 'Aset ' . $oldAsset['kode_inventaris'] . ' dihapus. Berita Acara ' . ($ba['nomor_ba'] ?? '') . ' telah dibuat.');
            } else {
                flash_set('error', 'Aset tidak ditemukan.');
            }
        }
        header('Location: index.php');
        exit;
    }

    if ($action === 'create' || $action === 'update') {
        $postId = (int)($_POST['id'] ?? 0);
        $isEdit = ($action === 'update' && $postId > 0);

        if ($action === 'create' || !$isEdit) {
            require_role('ADMIN');
        }

        // Staff hanya boleh mengubah field general (lokasi, pemakai, qty lapangan, kondisi)
        if (!$isAdmin) {
            $existing = ba_asset_with_lokasi($pdo, $postId);
            if (!$existing) {
                flash_set('error', 'Data aset tidak ditemukan.');
                header('Location: index.php');
                exit;
            }
            $oldLokasiId = $existing['lokasi_id'] !== null ? (int)$existing['lokasi_id'] : null;

            $lokasiRaw = trim((string)($_POST['lokasi_id'] ?? ''));
            $lokasiId = (ctype_digit($lokasiRaw) && (int)$lokasiRaw > 0) ? (int)$lokasiRaw : null;
            if ($lokasiId !== null) {
                $lk = $pdo->prepare('SELECT id FROM lokasi_cabang WHERE id = ? LIMIT 1');
                $lk->execute([$lokasiId]);
                if ($lk->fetchColumn() === false) {
                    $lokasiId = null;
                }
            }

            $pemakai = trim((string)($_POST['pemakai'] ?? '')) ?: null;
            $qtyLap = max(0, (int)($_POST['qty_lapangan'] ?? 1));
            $kondisi = trim((string)($_POST['kondisi'] ?? '')) ?: 'NORMAL';

            $upd = $pdo->prepare(
                'UPDATE aset_inventaris
                 SET lokasi_id = ?, pemakai = ?, qty_lapangan = ?, kondisi = ?
                 WHERE id = ?'
            );
            $upd->execute([$lokasiId, $pemakai, $qtyLap, $kondisi, $postId]);

            $msg = 'Data umum aset ' . $existing['kode_inventaris'] . ' berhasil diperbarui.';
            if ($oldLokasiId !== $lokasiId) {
                $updatedAsset = ba_asset_with_lokasi($pdo, $postId) ?: $existing;
                $ba = ba_create_from_asset($pdo, 'PINDAH', $updatedAsset, [
                    'lokasi_lama' => (string)($existing['kode_lokasi'] ?? '-'),
                    'lokasi_baru' => (string)($updatedAsset['kode_lokasi'] ?? '-'),
                ]);
                if ($ba) {
                    $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
                }
            }
            flash_set('success', $msg);
            header('Location: detail.php?id=' . $postId);
            exit;
        }

        $entitas = (string)($_POST['entitas'] ?? 'INVE');
        if (!in_array($entitas, $validEntitas, true)) {
            $entitas = 'INVE';
        }

        $statusKode = (string)($_POST['status_kode'] ?? ($entitas === 'BLM' ? 'BELUM_BERNOMOR' : 'BERNOMOR'));
        if (!in_array($statusKode, $validStatusKode, true)) {
            $statusKode = 'BERNOMOR';
        }

        $kodeInventaris = trim((string)($_POST['kode_inventaris'] ?? ''));
        $kodeProgram = trim((string)($_POST['kode_program'] ?? '')) ?: null;
        $namaAset = trim((string)($_POST['nama_aset'] ?? ''));

        $kategoriRaw = trim((string)($_POST['kategori_id'] ?? ''));
        $kategoriId = (ctype_digit($kategoriRaw) && (int)$kategoriRaw > 0) ? (int)$kategoriRaw : null;

        $lokasiRaw = trim((string)($_POST['lokasi_id'] ?? ''));
        $lokasiId = (ctype_digit($lokasiRaw) && (int)$lokasiRaw > 0) ? (int)$lokasiRaw : null;

        $merk = trim((string)($_POST['merk'] ?? '')) ?: null;
        $tipe = trim((string)($_POST['tipe'] ?? '')) ?: null;
        $processor = trim((string)($_POST['processor'] ?? '')) ?: null;
        $ram = trim((string)($_POST['ram'] ?? '')) ?: null;
        $storage = trim((string)($_POST['storage'] ?? '')) ?: null;

        $tglRaw = trim((string)($_POST['tanggal_beli'] ?? ''));
        $tanggalBeli = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglRaw) ? $tglRaw : null;

        $hargaRaw = trim((string)($_POST['harga'] ?? ''));
        $harga = ($hargaRaw !== '' && is_numeric($hargaRaw) && (float)$hargaRaw >= 0) ? (float)$hargaRaw : null;

        $pemakai = trim((string)($_POST['pemakai'] ?? '')) ?: null;
        $qtyLap = max(0, (int)($_POST['qty_lapangan'] ?? 1));
        $qtyCat = max(0, (int)($_POST['qty_catatan'] ?? 1));
        $kondisi = trim((string)($_POST['kondisi'] ?? '')) ?: 'NORMAL';
        $catatanIt = trim((string)($_POST['catatan_it'] ?? '')) ?: null;
        $keputusan = trim((string)($_POST['keputusan'] ?? '')) ?: null;

        $asset = array_merge($asset, [
            'id'              => $isEdit ? $postId : '',
            'kode_inventaris' => $kodeInventaris,
            'kode_program'    => $kodeProgram ?? '',
            'status_kode'     => $statusKode,
            'entitas'         => $entitas,
            'nama_aset'       => $namaAset,
            'kategori_id'     => $kategoriId ?? '',
            'merk'            => $merk ?? '',
            'tipe'            => $tipe ?? '',
            'processor'       => $processor ?? '',
            'ram'             => $ram ?? '',
            'storage'         => $storage ?? '',
            'tanggal_beli'    => $tanggalBeli ?? '',
            'harga'           => $hargaRaw,
            'lokasi_id'       => $lokasiId ?? '',
            'pemakai'         => $pemakai ?? '',
            'qty_lapangan'    => $qtyLap,
            'qty_catatan'     => $qtyCat,
            'kondisi'         => $kondisi,
            'catatan_it'      => $catatanIt ?? '',
            'keputusan'       => $keputusan ?? '',
        ]);

        if ($isEdit) {
            $meta = $pdo->prepare(
                'SELECT status_opname, tanggal_opname_terakhir,
                        (SELECT COUNT(*) FROM aset_detail_unit d WHERE d.aset_id = aset_inventaris.id) AS jml_subunit,
                        (SELECT r.petugas FROM riwayat_opname r WHERE r.aset_id = aset_inventaris.id ORDER BY r.tanggal_opname DESC, r.id DESC LIMIT 1) AS petugas_terakhir
                 FROM aset_inventaris
                 WHERE id = ?'
            );
            $meta->execute([$postId]);
            if ($mRow = $meta->fetch()) {
                $asset['status_opname'] = $mRow['status_opname'];
                $asset['tanggal_opname_terakhir'] = $mRow['tanggal_opname_terakhir'];
                $subCount = (int)$mRow['jml_subunit'];
                $lastPetugas = (string)($mRow['petugas_terakhir'] ?? '');
            }
        }

        if ($kodeInventaris === '' || $namaAset === '') {
            $errorMsg = 'Kode Inventaris dan Nama Aset wajib diisi.';
        } else {
            try {
                if ($isEdit) {
                    $before = ba_asset_with_lokasi($pdo, $postId);
                    $oldLokasiId = ($before && $before['lokasi_id'] !== null) ? (int)$before['lokasi_id'] : null;

                    $upd = $pdo->prepare(
                        'UPDATE aset_inventaris SET
                            kode_inventaris = ?, kode_program = ?, status_kode = ?, entitas = ?,
                            nama_aset = ?, kategori_id = ?, merk = ?, tipe = ?,
                            processor = ?, ram = ?, storage = ?, tanggal_beli = ?, harga = ?,
                            lokasi_id = ?, pemakai = ?, qty_lapangan = ?, qty_catatan = ?,
                            kondisi = ?, catatan_it = ?, keputusan = ?
                         WHERE id = ?'
                    );
                    $upd->execute([
                        $kodeInventaris, $kodeProgram, $statusKode, $entitas,
                        $namaAset, $kategoriId, $merk, $tipe,
                        $processor, $ram, $storage, $tanggalBeli, $harga,
                        $lokasiId, $pemakai, $qtyLap, $qtyCat,
                        $kondisi, $catatanIt, $keputusan, $postId,
                    ]);

                    $msg = 'Perubahan aset ' . $kodeInventaris . ' berhasil disimpan.';
                    if ($before && $oldLokasiId !== $lokasiId) {
                        $after = ba_asset_with_lokasi($pdo, $postId) ?: $before;
                        $ba = ba_create_from_asset($pdo, 'PINDAH', $after, [
                            'lokasi_lama' => (string)($before['kode_lokasi'] ?? '-'),
                            'lokasi_baru' => (string)($after['kode_lokasi'] ?? '-'),
                        ]);
                        if ($ba) {
                            $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
                        }
                    }
                    flash_set('success', $msg);
                    header('Location: detail.php?id=' . $postId);
                    exit;
                } else {
                    $isPg = ba_is_pgsql($pdo);
                    $ins = $pdo->prepare(
                        'INSERT INTO aset_inventaris
                            (kode_inventaris, kode_program, status_kode, entitas, nama_aset, kategori_id, merk, tipe,
                             processor, ram, storage, tanggal_beli, harga, lokasi_id, pemakai,
                             qty_lapangan, qty_catatan, kondisi, catatan_it, keputusan)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                        . ($isPg ? ' RETURNING id' : '')
                    );
                    $ins->execute([
                        $kodeInventaris, $kodeProgram, $statusKode, $entitas, $namaAset, $kategoriId, $merk, $tipe,
                        $processor, $ram, $storage, $tanggalBeli, $harga, $lokasiId, $pemakai,
                        $qtyLap, $qtyCat, $kondisi, $catatanIt, $keputusan,
                    ]);
                    $newId = $isPg ? (int)$ins->fetchColumn() : (int)$pdo->lastInsertId();
                    $createdAsset = $newId > 0 ? ba_asset_with_lokasi($pdo, $newId) : null;
                    $ba = $createdAsset ? ba_create_from_asset($pdo, 'MASUK', $createdAsset) : null;
                    $msg = 'Aset baru ' . $kodeInventaris . ' berhasil ditambahkan.';
                    if ($ba) {
                        $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
                    }
                    flash_set('success', $msg);
                    header('Location: detail.php?id=' . $newId);
                    exit;
                }
            } catch (PDOException $ex) {
                if ((int)($ex->errorInfo[1] ?? 0) === 1062 || (string)($ex->errorInfo[0] ?? '') === '23505') {
                    $errorMsg = 'Kode Inventaris "' . $kodeInventaris . '" sudah terdaftar. Gunakan kode lain.';
                } else {
                    $errorMsg = 'Gagal menyimpan data: ' . $ex->getMessage();
                }
            }
        }
    }
} elseif ($id > 0 || $kodeParam !== '') {
    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM aset_inventaris WHERE id = ?');
        $stmt->execute([$id]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM aset_inventaris WHERE kode_inventaris = ?');
        $stmt->execute([$kodeParam]);
    }
    $found = $stmt->fetch();
    if (!$found) {
        flash_set('error', 'Data aset tidak ditemukan.');
        header('Location: index.php');
        exit;
    }
    $asset = $found;
    $isEdit = true;

    $meta = $pdo->prepare(
        'SELECT
            (SELECT COUNT(*) FROM aset_detail_unit d WHERE d.aset_id = ?) AS jml_subunit,
            (SELECT r.petugas FROM riwayat_opname r WHERE r.aset_id = ? ORDER BY r.tanggal_opname DESC, r.id DESC LIMIT 1) AS petugas_terakhir'
    );
    $meta->execute([$asset['id'], $asset['id']]);
    if ($mRow = $meta->fetch()) {
        $subCount = (int)$mRow['jml_subunit'];
        $lastPetugas = (string)($mRow['petugas_terakhir'] ?? '');
    }
} else {
    require_role('ADMIN');
}

// Saran nomor urut berikutnya per entitas (mode Tambah)
$prefixMap = [
    'INVE' => 'INVE-',
    'PT'   => 'INVE PT-',
    'CV'   => 'INVE CV-',
    'SN'   => 'INVE SN-',
    'BLM'  => 'BLM-',
];
$maxNum = array_fill_keys(array_keys($prefixMap), 0);
$allCodes = $pdo->query('SELECT entitas, kode_inventaris FROM aset_inventaris')->fetchAll();
foreach ($allCodes as $row) {
    $ent = (string)$row['entitas'];
    if (!isset($maxNum[$ent])) {
        continue;
    }
    if (preg_match('/(\d+)\s*$/', (string)$row['kode_inventaris'], $m)) {
        $n = (int)$m[1];
        if ($n > $maxNum[$ent]) {
            $maxNum[$ent] = $n;
        }
    }
}
$nextCodes = [];
foreach ($maxNum as $ent => $n) {
    $nextCodes[$ent] = $prefixMap[$ent] . str_pad((string)($n + 1), 3, '0', STR_PAD_LEFT);
}

$lokasiList = $pdo->query('SELECT id, kode_lokasi, nama_lokasi FROM lokasi_cabang ORDER BY kode_lokasi ASC')->fetchAll();
$kategoriList = $pdo->query('SELECT id, nama_kategori FROM kategori_aset ORDER BY nama_kategori ASC')->fetchAll();
$namaAsetList = $pdo->query("SELECT DISTINCT nama_aset FROM aset_inventaris WHERE nama_aset IS NOT NULL AND nama_aset <> '' ORDER BY nama_aset")->fetchAll(PDO::FETCH_COLUMN);
$merkList = $pdo->query("SELECT DISTINCT merk FROM aset_inventaris WHERE merk IS NOT NULL AND merk <> '' ORDER BY merk")->fetchAll(PDO::FETCH_COLUMN);
$kondisiList = ['NORMAL', 'BATERAI DROP', 'DROP', 'ADAPTOR RUSAK', 'LCD RUSAK', 'HEAD WARNA RUSAK', 'MESIN PENCACAH RUSAK'];

$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$flash = flash_get();
$csrf = csrf_token();
$backUrl = $isEdit ? ('detail.php?id=' . (int)$asset['id']) : 'index.php';
$initSelisih = (int)$asset['qty_lapangan'] - (int)$asset['qty_catatan'];

$hargaInput = '';
if ($asset['harga'] !== null && $asset['harga'] !== '') {
    $hargaInput = is_numeric((string)$asset['harga'])
        ? (((float)$asset['harga'] == (int)$asset['harga']) ? (string)(int)$asset['harga'] : (string)(float)$asset['harga'])
        : (string)$asset['harga'];
}
$inputCls = 'w-full mt-1 px-3 py-2 text-[12.5px] bg-slate-50 focus:bg-white border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition';
$detailDisabled = $isAdmin ? '' : 'disabled';
$detailInputCls = $isAdmin
    ? $inputCls
    : 'w-full mt-1 px-3 py-2 text-[12.5px] bg-slate-100 text-slate-500 border border-slate-200 rounded-lg cursor-not-allowed';
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $isEdit ? ($isAdmin ? 'Edit ' : 'Edit umum ') . e($asset['kode_inventaris']) : 'Tambah aset' ?> — <?= e($company) ?></title>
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
          }
        }
      }
    };
  </script>
  <style>
    body { -webkit-font-smoothing: antialiased; -moz-osx-font-smoothing: grayscale; background-color: #f3f5f8; }
    .tabular-nums { font-variant-numeric: tabular-nums; }
    :focus-visible { outline: 2px solid #0f52ba; outline-offset: 2px; }
    input:focus-visible, select:focus-visible, textarea:focus-visible { outline: none; }
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-4xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-3">
    <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
      <a href="<?= e($backUrl) ?>" title="<?= $isEdit ? 'Kembali ke detail aset' : 'Kembali ke daftar aset' ?>"
         aria-label="<?= $isEdit ? 'Kembali ke detail aset' : 'Kembali ke daftar aset' ?>"
         class="group inline-flex items-center justify-center sm:justify-start gap-1.5 h-9 w-9 sm:w-auto sm:px-3 rounded-lg bg-slate-50 hover:bg-tm-soft text-slate-600 hover:text-tm-navy border border-slate-200 hover:border-tm-cobalt/30 text-xs font-semibold transition shrink-0">
        <svg class="w-4 h-4 transition-transform duration-200 group-hover:-translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
        <span class="hidden sm:inline">Kembali</span>
      </a>
      <div class="h-6 w-px bg-slate-200 shrink-0"></div>
      <a href="index.php" class="flex items-center gap-2.5 min-w-0" title="Ke daftar aset">
        <img src="assets/tm_logo.png" alt="<?= e($company) ?>" data-company="<?= e($company) ?>" class="h-7 sm:h-8 w-auto object-contain shrink-0"
             onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'text-sm font-extrabold text-tm-navy tracking-tight whitespace-nowrap',textContent:this.dataset.company}))">
        <div class="hidden md:block h-6 w-px bg-slate-200 shrink-0"></div>
        <div class="hidden md:block min-w-0">
          <h1 class="font-bold text-[14px] text-slate-900 leading-tight truncate">
            <?= $isEdit ? ($isAdmin ? 'Edit aset ' : 'Edit umum ') . e($asset['kode_inventaris']) : 'Tambah aset baru' ?>
          </h1>
          <p class="text-[11.5px] text-slate-500 leading-tight truncate"><?= e($stiker['subjudul']) ?></p>
        </div>
      </a>
    </div>

    <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
      <?php if ($isEdit): ?>
        <a href="cetak_stiker.php?ids=<?= (int)$asset['id'] ?>" target="_blank"
           class="inline-flex items-center h-9 px-3 rounded-lg bg-tm-soft hover:bg-[#dfe9f8] text-tm-navy border border-tm-cobalt/25 text-xs font-semibold transition">
          Cetak QR
        </a>
      <?php endif; ?>
      <?php if ($loggedUser): ?>
        <div class="flex items-center gap-2 pl-1.5 border-l border-slate-200">
          <div class="hidden md:block text-right leading-tight">
            <div class="text-xs font-semibold text-slate-800"><?= e($loggedUser['nama_lengkap'] ?? $loggedUser['username']) ?></div>
            <div class="text-[11px] text-slate-400"><?= e(role_label((string)($loggedUser['role'] ?? 'PETUGAS'))) ?></div>
          </div>
          <form method="post" action="logout.php" class="inline">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <button type="submit" title="Keluar" aria-label="Keluar" class="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
            </button>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="max-w-4xl w-full mx-auto px-4 sm:px-6 py-5 sm:py-6 space-y-4 flex-1">
  <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
    <a href="index.php" class="hover:text-tm-navy font-medium transition">Daftar aset</a>
    <?php if ($isEdit): ?>
      <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
      <a href="detail.php?id=<?= (int)$asset['id'] ?>" class="hover:text-tm-navy font-medium tabular-nums transition"><?= e($asset['kode_inventaris']) ?></a>
      <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
      <span class="text-slate-800 font-semibold" aria-current="page"><?= $isAdmin ? 'Edit aset' : 'Edit data umum' ?></span>
    <?php else: ?>
      <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
      <span class="text-slate-800 font-semibold" aria-current="page">Tambah aset</span>
    <?php endif; ?>
  </nav>
  <?php if ($errorMsg !== ''): ?>
    <div role="alert" class="flex items-center gap-2.5 px-4 py-3 rounded-xl border text-[13px] shadow-sm bg-rose-50 border-rose-200 text-rose-800">
      <svg class="w-4 h-4 shrink-0 text-rose-600" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
      <span class="font-medium"><?= e($errorMsg) ?></span>
    </div>
  <?php elseif ($flash): ?>
    <div id="flashAlert" role="status" class="flex items-center justify-between gap-3 px-4 py-3 rounded-xl border text-[13px] shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <span class="font-medium"><?= e($flash['msg']) ?></span>
      <button type="button" onclick="document.getElementById('flashAlert')?.remove()" aria-label="Tutup notifikasi" class="opacity-60 hover:opacity-100 w-7 h-7 rounded-lg hover:bg-black/5 flex items-center justify-center text-lg leading-none">&times;</button>
    </div>
  <?php endif; ?>

  <?php if ($isEdit): ?>
    <section class="bg-tm-navy text-white rounded-2xl px-5 py-3.5 shadow-sm flex flex-wrap items-center justify-between gap-3 text-xs">
      <div class="flex flex-wrap items-center gap-3">
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-white text-slate-800">
          <span class="w-1.5 h-1.5 rounded-full <?= status_dot_class((string)$asset['status_opname']) ?>"></span>
          <?= e(status_label((string)$asset['status_opname'])) ?>
        </span>
        <span class="text-blue-100">
          Cek terakhir: <strong class="text-white tabular-nums"><?= e($asset['tanggal_opname_terakhir'] ?: 'Belum pernah') ?></strong>
          <?php if ($lastPetugas !== ''): ?>, <?= e($lastPetugas) ?><?php endif; ?>
        </span>
        <span class="text-blue-100">
          Sub-unit: <strong class="text-white tabular-nums"><?= $subCount ?> titik</strong>
        </span>
      </div>
      <a href="detail.php?id=<?= (int)$asset['id'] ?>" class="text-white font-semibold underline underline-offset-2 hover:text-blue-100">
        Kelola sub-unit &amp; riwayat
      </a>
    </section>
  <?php endif; ?>

  <?php if ($isEdit && !$isAdmin): ?>
    <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 rounded-xl border border-tm-cobalt/20 bg-tm-soft text-tm-navy text-xs">
      <span><strong>Mode Staff:</strong> Anda hanya dapat mengubah data umum (lokasi, pemakai, qty lapangan, dan kondisi). Field rinci terkunci.</span>
      <a href="opname.php?kode=<?= rawurlencode((string)$asset['kode_inventaris']) ?>" class="font-semibold underline underline-offset-2 whitespace-nowrap">Update status cek</a>
    </div>
  <?php endif; ?>

  <form method="post" action="form_aset.php<?= $isEdit ? '?id=' . (int)$asset['id'] : '' ?>" id="assetForm" class="space-y-4">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="<?= $isEdit ? 'update' : 'create' ?>">
    <input type="hidden" name="id" value="<?= e($asset['id']) ?>">

    <!-- Bagian 1: Identitas & Penomoran -->
    <section class="bg-white border border-slate-200/90 rounded-2xl p-5 shadow-sheet space-y-4 text-xs">
      <div class="flex items-center justify-between gap-2 border-b border-slate-100 pb-3">
        <div class="flex items-center gap-2.5">
          <span class="w-6 h-6 rounded-md bg-tm-soft text-tm-navy font-bold flex items-center justify-center text-[11px]">1</span>
          <h2 class="text-[13.5px] font-bold text-slate-900">Identitas &amp; penomoran</h2>
        </div>
        <?php if (!$isAdmin): ?><span class="text-[11px] font-medium text-slate-400">Hanya Admin</span><?php endif; ?>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-12 gap-3.5">
        <div class="md:col-span-3">
          <label for="entitas" class="font-medium text-slate-600">Entitas</label>
          <select name="entitas" id="entitas" <?= $detailDisabled ?> class="<?= $detailInputCls ?>">
            <?php foreach (['INVE' => 'INVE (Umum)', 'PT' => 'PT (INVE PT)', 'CV' => 'CV (INVE CV)', 'SN' => 'SN (INVE SN)', 'BLM' => 'BLM (Belum Nomor)'] as $k => $label): ?>
              <option value="<?= $k ?>" <?= $asset['entitas'] === $k ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="md:col-span-3">
          <label for="status_kode" class="font-medium text-slate-600">Status Kode</label>
          <select name="status_kode" id="status_kode" <?= $detailDisabled ?> class="<?= $detailInputCls ?>">
            <option value="BERNOMOR" <?= $asset['status_kode'] === 'BERNOMOR' ? 'selected' : '' ?>>Bernomor</option>
            <option value="BELUM_BERNOMOR" <?= $asset['status_kode'] === 'BELUM_BERNOMOR' ? 'selected' : '' ?>>Belum Bernomor</option>
          </select>
        </div>
        <div class="md:col-span-3">
          <div class="flex items-center justify-between">
            <label for="kode_inventaris" class="font-medium text-slate-600">Kode Inventaris <span class="text-rose-500">*</span></label>
            <?php if (!$isEdit): ?>
              <button type="button" id="btnSuggestKode" class="text-[11px] font-semibold text-tm-cobalt hover:underline">Isi saran</button>
            <?php endif; ?>
          </div>
          <input type="text" name="kode_inventaris" id="kode_inventaris" required maxlength="40" <?= $detailDisabled ?>
                 value="<?= e($asset['kode_inventaris']) ?>"
                 placeholder="<?= e($nextCodes[$asset['entitas']] ?? 'INVE-001') ?>"
                 class="<?= $detailInputCls ?> font-semibold <?= $isAdmin ? 'text-slate-900' : '' ?>">
          <?php if (!$isEdit): ?>
            <p class="text-[10.5px] text-slate-400 mt-1">Urut berikutnya: <span id="suggestLabel" class="font-semibold text-slate-600"><?= e($nextCodes[$asset['entitas']] ?? '-') ?></span></p>
          <?php endif; ?>
        </div>
        <div class="md:col-span-3">
          <div class="flex items-center justify-between">
            <label for="kode_program" class="font-medium text-slate-600">Kode program</label>
            <?php if ($isAdmin): ?>
              <button type="button" id="btnSyncProg" class="text-[11px] font-semibold text-tm-cobalt hover:underline">Samakan</button>
            <?php endif; ?>
          </div>
          <input type="text" name="kode_program" id="kode_program" maxlength="40" <?= $detailDisabled ?>
                 value="<?= e($asset['kode_program']) ?>"
                 placeholder="Opsional (cth: INVE-073)"
                 class="<?= $detailInputCls ?>">
        </div>
      </div>
    </section>

    <!-- Bagian 2: Detail Perangkat & Spesifikasi -->
    <section class="bg-white border border-slate-200/90 rounded-2xl p-5 shadow-sheet space-y-4 text-xs">
      <div class="flex items-center justify-between gap-2 border-b border-slate-100 pb-3">
        <div class="flex items-center gap-2.5">
          <span class="w-6 h-6 rounded-md bg-tm-soft text-tm-navy font-bold flex items-center justify-center text-[11px]">2</span>
          <h2 class="text-[13.5px] font-bold text-slate-900">Detail perangkat &amp; spesifikasi</h2>
        </div>
        <?php if (!$isAdmin): ?><span class="text-[11px] font-medium text-slate-400">Hanya Admin</span><?php endif; ?>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-12 gap-3.5">
        <div class="md:col-span-4">
          <label for="nama_aset" class="font-medium text-slate-600">Nama Aset <span class="text-rose-500">*</span></label>
          <input type="text" name="nama_aset" id="nama_aset" list="dl_nama_aset" required maxlength="120" <?= $detailDisabled ?>
                 value="<?= e($asset['nama_aset']) ?>"
                 placeholder="LAPTOP, PRINTER, ACCESS POINT, dll."
                 class="<?= $detailInputCls ?>">
        </div>
        <div class="md:col-span-3">
          <label for="kategori_id" class="font-medium text-slate-600">Kategori</label>
          <select name="kategori_id" id="kategori_id" <?= $detailDisabled ?> class="<?= $detailInputCls ?>">
            <option value="">-- Pilih Kategori --</option>
            <?php foreach ($kategoriList as $kat): ?>
              <option value="<?= (int)$kat['id'] ?>" <?= (string)$asset['kategori_id'] === (string)$kat['id'] ? 'selected' : '' ?>><?= e($kat['nama_kategori']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="md:col-span-3">
          <label for="merk" class="font-medium text-slate-600">Merk</label>
          <input type="text" name="merk" id="merk" list="dl_merk" maxlength="80" <?= $detailDisabled ?>
                 value="<?= e($asset['merk']) ?>"
                 placeholder="LENOVO, HP, DELL, EPSON"
                 class="<?= $detailInputCls ?>">
        </div>
        <div class="md:col-span-2">
          <label for="tanggal_beli" class="font-medium text-slate-600">Tanggal Beli</label>
          <input type="date" name="tanggal_beli" id="tanggal_beli" <?= $detailDisabled ?>
                 value="<?= e($asset['tanggal_beli']) ?>"
                 class="<?= $detailInputCls ?>">
        </div>
        <div class="md:col-span-4">
          <label for="tipe" class="font-medium text-slate-600">Tipe / Model / Seri</label>
          <input type="text" name="tipe" id="tipe" maxlength="120" <?= $detailDisabled ?>
                 value="<?= e($asset['tipe']) ?>"
                 placeholder="Contoh: V14, L120, RG-AP710"
                 class="<?= $detailInputCls ?>">
        </div>
        <div class="md:col-span-3">
          <label for="processor" class="font-medium text-slate-600">Processor</label>
          <input type="text" name="processor" id="processor" maxlength="100" <?= $detailDisabled ?>
                 value="<?= e($asset['processor']) ?>"
                 placeholder="Intel Core i5 Gen 11"
                 class="<?= $detailInputCls ?>">
        </div>
        <div class="md:col-span-2">
          <label for="ram" class="font-medium text-slate-600">RAM</label>
          <input type="text" name="ram" id="ram" maxlength="40" <?= $detailDisabled ?>
                 value="<?= e($asset['ram']) ?>"
                 placeholder="8 GB"
                 class="<?= $detailInputCls ?>">
        </div>
        <div class="md:col-span-3">
          <label for="storage" class="font-medium text-slate-600">Storage (HDD/SSD)</label>
          <input type="text" name="storage" id="storage" maxlength="80" <?= $detailDisabled ?>
                 value="<?= e($asset['storage']) ?>"
                 placeholder="SSD 512 GB"
                 class="<?= $detailInputCls ?>">
        </div>
      </div>
    </section>

    <!-- Bagian 3: Penempatan, Kuantitas & Nilai -->
    <section class="bg-white border border-slate-200/90 rounded-2xl p-5 shadow-sheet space-y-4 text-xs">
      <div class="flex items-center gap-2.5 border-b border-slate-100 pb-3">
        <span class="w-6 h-6 rounded-md bg-tm-soft text-tm-navy font-bold flex items-center justify-center text-[11px]">3</span>
        <h2 class="text-[13.5px] font-bold text-slate-900">Penempatan, kuantitas &amp; nilai</h2>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-12 gap-3.5">
        <div class="md:col-span-5">
          <label for="lokasi_id" class="font-medium text-slate-600">Lokasi / Cabang</label>
          <select name="lokasi_id" id="lokasi_id" class="<?= $inputCls ?>">
            <option value="">-- Pilih Lokasi --</option>
            <?php foreach ($lokasiList as $lok): ?>
              <option value="<?= (int)$lok['id'] ?>" <?= (string)$asset['lokasi_id'] === (string)$lok['id'] ? 'selected' : '' ?>>
                <?= e($lok['kode_lokasi']) ?> — <?= e($lok['nama_lokasi']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="md:col-span-7">
          <label for="pemakai" class="font-medium text-slate-600">Pemakai / Penanggung Jawab</label>
          <input type="text" name="pemakai" id="pemakai" maxlength="150"
                 value="<?= e($asset['pemakai']) ?>"
                 placeholder="Contoh: CADANGAN, LEMARI IT, atau nama user"
                 class="<?= $inputCls ?>">
        </div>
        <div class="md:col-span-3">
          <label for="qty_lapangan" class="font-medium text-slate-600">Qty Lapangan</label>
          <input type="number" min="0" name="qty_lapangan" id="qty_lapangan"
                 value="<?= (int)$asset['qty_lapangan'] ?>"
                 class="<?= $inputCls ?> tabular-nums">
        </div>
        <div class="md:col-span-3">
          <label for="qty_catatan" class="font-medium text-slate-600">Qty Catatan <?= $isAdmin ? '' : '<span class="text-[10px] text-slate-400">(Admin)</span>' ?></label>
          <input type="number" min="0" name="qty_catatan" id="qty_catatan" <?= $detailDisabled ?>
                 value="<?= (int)$asset['qty_catatan'] ?>"
                 class="<?= $detailInputCls ?> tabular-nums">
        </div>
        <div class="md:col-span-2">
          <span class="font-medium text-slate-600 block">Selisih (L−C)</span>
          <div id="selisihBox" class="mt-1 px-3 py-2 rounded-xl border text-center font-bold tabular-nums <?= $initSelisih === 0 ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-rose-50 border-rose-200 text-rose-700' ?>">
            <?= $initSelisih ?>
          </div>
        </div>
        <div class="md:col-span-4">
          <label for="harga" class="font-medium text-slate-600">Harga Beli (Rp) <?= $isAdmin ? '' : '<span class="text-[10px] text-slate-400">(Admin)</span>' ?></label>
          <input type="number" min="0" step="any" name="harga" id="harga" <?= $detailDisabled ?>
                 value="<?= e($hargaInput) ?>"
                 placeholder="Kosongkan jika tidak diketahui"
                 class="<?= $detailInputCls ?> tabular-nums">
          <p id="hargaPreview" class="text-[10.5px] text-slate-400 mt-1 tabular-nums"><?= e(rupiah($hargaInput)) ?></p>
        </div>
      </div>
    </section>

    <!-- Bagian 4: Kondisi, Catatan IT & Keputusan -->
    <section class="bg-white border border-slate-200/90 rounded-2xl p-5 shadow-sheet space-y-4 text-xs">
      <div class="flex items-center gap-2.5 border-b border-slate-100 pb-3">
        <span class="w-6 h-6 rounded-md bg-tm-soft text-tm-navy font-bold flex items-center justify-center text-[11px]">4</span>
        <h2 class="text-[13.5px] font-bold text-slate-900">Kondisi, catatan IT &amp; keputusan</h2>
      </div>
      <div class="grid grid-cols-1 gap-3.5">
        <div>
          <label for="kondisi" class="font-medium text-slate-600">Kondisi</label>
          <input type="text" name="kondisi" id="kondisi" list="dl_kondisi" maxlength="150"
                 value="<?= e($asset['kondisi'] ?: 'NORMAL') ?>"
                 class="<?= $inputCls ?>">
        </div>
        <div>
          <label for="catatan_it" class="font-medium text-slate-600">Catatan IT <?= $isAdmin ? '' : '<span class="text-[10px] text-slate-400">(Admin)</span>' ?></label>
          <textarea name="catatan_it" id="catatan_it" rows="2" <?= $detailDisabled ?>
                    placeholder="Contoh: Baterai menunggu pergantian, BA pemindahan sudah ada"
                    class="<?= $detailInputCls ?>"><?= e($asset['catatan_it']) ?></textarea>
        </div>
        <div>
          <label for="keputusan" class="font-medium text-slate-600">Keputusan / tindak lanjut <?= $isAdmin ? '' : '<span class="text-[10px] text-slate-400">(Admin)</span>' ?></label>
          <textarea name="keputusan" id="keputusan" rows="2" <?= $detailDisabled ?>
                    placeholder="Contoh: DIGANTI BATERAI, AKAN DIPROSES SERVICE"
                    class="<?= $detailInputCls ?>"><?= e($asset['keputusan']) ?></textarea>
        </div>
      </div>
    </section>

    <!-- Bar Aksi Bawah -->
    <div class="bg-white border border-slate-200/90 rounded-2xl px-5 py-3.5 shadow-sheet flex flex-wrap items-center justify-between gap-2">
      <div>
        <?php if ($isEdit && $isAdmin): ?>
          <button type="submit" form="deleteAssetForm"
                  class="inline-flex items-center gap-1.5 h-9 px-3.5 text-xs font-semibold bg-rose-50 hover:bg-rose-600 text-rose-700 hover:text-white border border-rose-200/70 rounded-lg transition">
            Hapus aset
          </button>
        <?php endif; ?>
      </div>
      <div class="flex items-center gap-2">
        <a href="<?= e($backUrl) ?>" class="inline-flex items-center h-9 px-4 text-xs font-semibold bg-white border border-slate-200 hover:bg-slate-100 text-slate-600 rounded-lg transition">Batal</a>
        <button type="submit" class="h-9 px-5 text-xs font-semibold bg-tm-navy hover:bg-tm-navy-deep text-white rounded-lg shadow-sm transition">
          <?= $isEdit ? 'Simpan perubahan' : 'Simpan aset' ?>
        </button>
      </div>
    </div>
  </form>

  <?php if ($isEdit && $isAdmin): ?>
    <form method="post" action="form_aset.php" id="deleteAssetForm" class="hidden"
          data-kode="<?= e($asset['kode_inventaris']) ?>"
          onsubmit="return confirm('Hapus aset ' + this.dataset.kode + ' beserta seluruh sub-unit dan riwayat opname?')">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="delete">
      <input type="hidden" name="id" value="<?= (int)$asset['id'] ?>">
    </form>
  <?php endif; ?>
</main>

<footer class="max-w-4xl w-full mx-auto px-4 sm:px-6 pb-7 pt-2 text-[11.5px] text-slate-500 flex flex-wrap justify-between gap-2">
  <span>&copy; <?= date('Y') ?> <?= e($company) ?>, <?= e($stiker['subjudul']) ?></span>
  <a href="index.php" class="hover:text-tm-cobalt">Kembali ke daftar</a>
</footer>

<datalist id="dl_nama_aset">
  <?php foreach ($namaAsetList as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?>
</datalist>
<datalist id="dl_merk">
  <?php foreach ($merkList as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?>
</datalist>
<datalist id="dl_kondisi">
  <?php foreach ($kondisiList as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?>
</datalist>

<script>
const nextCodes = <?= json_encode($nextCodes, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const isEdit = <?= $isEdit ? 'true' : 'false' ?>;

const elEntitas = document.getElementById('entitas');
const elStatusKode = document.getElementById('status_kode');
const elKodeInv = document.getElementById('kode_inventaris');
const elKodeProg = document.getElementById('kode_program');
const elSuggestLabel = document.getElementById('suggestLabel');
const elQtyLap = document.getElementById('qty_lapangan');
const elQtyCat = document.getElementById('qty_catatan');
const elSelisih = document.getElementById('selisihBox');
const elHarga = document.getElementById('harga');
const elHargaPrev = document.getElementById('hargaPreview');

function syncEntitas() {
  const ent = elEntitas.value;
  elStatusKode.value = (ent === 'BLM') ? 'BELUM_BERNOMOR' : 'BERNOMOR';
  if (!isEdit && nextCodes[ent]) {
    elKodeInv.placeholder = nextCodes[ent];
    if (elSuggestLabel) elSuggestLabel.textContent = nextCodes[ent];
  }
}

function updateSelisih() {
  const lap = parseInt(elQtyLap.value || '0', 10);
  const cat = parseInt(elQtyCat.value || '0', 10);
  const sel = lap - cat;
  elSelisih.textContent = sel;
  elSelisih.className = 'mt-1 px-3 py-2 rounded-xl border text-center font-bold tabular-nums ' +
    (sel === 0 ? 'bg-emerald-50 border-emerald-200 text-emerald-700' : 'bg-rose-50 border-rose-200 text-rose-700');
}

function updateHargaPreview() {
  if (!elHarga.value) {
    elHargaPrev.textContent = '-';
    return;
  }
  const n = Number(elHarga.value);
  elHargaPrev.textContent = Number.isFinite(n) ? 'Rp ' + n.toLocaleString('id-ID') : '-';
}

elEntitas.addEventListener('change', syncEntitas);
elQtyLap.addEventListener('input', updateSelisih);
elQtyCat.addEventListener('input', updateSelisih);
elHarga.addEventListener('input', updateHargaPreview);

document.getElementById('btnSyncProg')?.addEventListener('click', () => {
  elKodeProg.value = elKodeInv.value.trim();
});

document.getElementById('btnSuggestKode')?.addEventListener('click', () => {
  const s = nextCodes[elEntitas.value];
  if (s) {
    elKodeInv.value = s;
    if (!elKodeProg.value.trim()) elKodeProg.value = s;
  }
});
</script>
</body>
</html>