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
$defaultPetugas = (string)($loggedUser['nama_lengkap'] ?? ($_SESSION['last_petugas'] ?? 'IT Staff'));
$bulanIndo = ['', 'JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];
$defaultPeriode = $bulanIndo[(int)date('n')] . ' ' . date('Y');

// Handle POST: Delete Asset, Add/Delete Sub-unit, Input Opname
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
                $msg = 'Aset ' . $oldAsset['kode_inventaris'] . ' beserta sub-unit dan riwayat opname berhasil dihapus.';
                if ($ba) {
                    $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
                }
                flash_set('success', $msg);
            } else {
                flash_set('error', 'Aset tidak ditemukan.');
            }
        }
        header('Location: index.php');
        exit;
    }

    if ($action === 'add_subunit') {
        require_role('ADMIN');
        $asetId = (int)($_POST['aset_id'] ?? 0);
        $namaItem = trim((string)($_POST['nama_item'] ?? '')) ?: null;
        $merk = trim((string)($_POST['merk'] ?? '')) ?: null;
        $tglRaw = trim((string)($_POST['tanggal_beli'] ?? ''));
        $tanggalBeli = preg_match('/^\d{4}-\d{2}-\d{2}$/', $tglRaw) ? $tglRaw : null;
        $lokasiKode = trim((string)($_POST['lokasi_kode'] ?? '')) ?: null;
        $lokasiPemakai = trim((string)($_POST['lokasi_pemakai'] ?? ''));
        $qty = max(1, (int)($_POST['qty'] ?? 1));

        $chk = $pdo->prepare('SELECT id FROM aset_inventaris WHERE id = ? LIMIT 1');
        $chk->execute([$asetId]);
        if (!$chk->fetch()) {
            flash_set('error', 'Aset tidak ditemukan.');
            header('Location: index.php');
            exit;
        }

        if ($lokasiPemakai !== '') {
            $ins = $pdo->prepare(
                'INSERT INTO aset_detail_unit (aset_id, nama_item, merk, tanggal_beli, lokasi_kode, lokasi_pemakai, qty)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$asetId, $namaItem, $merk, $tanggalBeli, $lokasiKode, $lokasiPemakai, $qty]);
            flash_set('success', 'Sub-unit / titik berhasil ditambahkan.');
        } else {
            flash_set('error', 'Titik / pemakai wajib diisi.');
        }
        header('Location: detail.php?id=' . $asetId);
        exit;
    }

    if ($action === 'del_subunit') {
        require_role('ADMIN');
        $asetId = (int)($_POST['aset_id'] ?? 0);
        $subId = (int)($_POST['subunit_id'] ?? 0);
        if ($asetId > 0 && $subId > 0) {
            $del = $pdo->prepare('DELETE FROM aset_detail_unit WHERE id = ? AND aset_id = ?');
            $del->execute([$subId, $asetId]);
            flash_set(
                $del->rowCount() > 0 ? 'success' : 'error',
                $del->rowCount() > 0 ? 'Sub-unit berhasil dihapus.' : 'Sub-unit tidak ditemukan.'
            );
        }
        header('Location: detail.php?id=' . $asetId);
        exit;
    }

    if ($action === 'opname') {
        $asetId = (int)($_POST['aset_id'] ?? 0);
        $periode = trim((string)($_POST['periode'] ?? '')) ?: $defaultPeriode;
        $petugas = $isAdmin
            ? (trim((string)($_POST['petugas'] ?? '')) ?: $defaultPetugas)
            : (string)($loggedUser['nama_lengkap'] ?? $loggedUser['username'] ?? $defaultPetugas);
        $_SESSION['last_petugas'] = $petugas;

        $statusHasil = (string)($_POST['status_hasil'] ?? 'SESUAI');
        $validHasil = ['SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'];
        if (!in_array($statusHasil, $validHasil, true)) {
            $statusHasil = 'SESUAI';
        }

        $lokasiIdRaw = trim((string)($_POST['lokasi_id'] ?? ''));
        $lokasiId = ctype_digit($lokasiIdRaw) && (int)$lokasiIdRaw > 0 ? (int)$lokasiIdRaw : null;
        $pemakaiAktual = trim((string)($_POST['pemakai_aktual'] ?? '')) ?: null;
        $qtyFisik = max(0, (int)($_POST['qty_fisik'] ?? 1));
        $kondisiAktual = trim((string)($_POST['kondisi_aktual'] ?? '')) ?: 'NORMAL';
        $catatan = trim((string)($_POST['catatan'] ?? '')) ?: null;

        $rawTgl = trim((string)($_POST['tanggal_opname'] ?? ''));
        $tglOpname = date('Y-m-d H:i:s');
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/', $rawTgl)) {
            $tglOpname = str_replace('T', ' ', strlen($rawTgl) === 16 ? $rawTgl . ':00' : $rawTgl);
        } elseif (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawTgl)) {
            $tglOpname = $rawTgl . ' ' . date('H:i:s');
        }

        $asetRow = ba_asset_with_lokasi($pdo, $asetId);
        if (!$asetRow) {
            flash_set('error', 'Aset tidak ditemukan.');
            header('Location: index.php');
            exit;
        }
        $oldLokasiId = $asetRow['lokasi_id'] !== null ? (int)$asetRow['lokasi_id'] : null;

        try {
            $lokasiKode = null;
            if ($lokasiId !== null) {
                $lk = $pdo->prepare('SELECT kode_lokasi FROM lokasi_cabang WHERE id = ?');
                $lk->execute([$lokasiId]);
                $lkVal = $lk->fetchColumn();
                if ($lkVal !== false) {
                    $lokasiKode = (string)$lkVal;
                } else {
                    $lokasiId = null;
                }
            }

            $pdo->beginTransaction();

            $ins = $pdo->prepare(
                'INSERT INTO riwayat_opname
                    (aset_id, periode, tanggal_opname, petugas, lokasi_aktual, pemakai_aktual, qty_fisik, kondisi_aktual, status_hasil, catatan)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $asetId, $periode, $tglOpname, $petugas, $lokasiKode,
                $pemakaiAktual, $qtyFisik, $kondisiAktual, $statusHasil, $catatan,
            ]);

            $upd = $pdo->prepare(
                'UPDATE aset_inventaris
                 SET lokasi_id = ?, pemakai = ?, qty_lapangan = ?, kondisi = ?, status_opname = ?, tanggal_opname_terakhir = ?
                 WHERE id = ?'
            );
            $upd->execute([
                $lokasiId, $pemakaiAktual, $qtyFisik, $kondisiAktual, $statusHasil, $tglOpname, $asetId,
            ]);

            $pdo->commit();
            $msg = 'Hasil stok opname (' . status_label($statusHasil) . ') berhasil disimpan.';
            if ($oldLokasiId !== $lokasiId) {
                $after = ba_asset_with_lokasi($pdo, $asetId) ?: $asetRow;
                $ba = ba_create_from_asset($pdo, 'PINDAH', $after, [
                    'lokasi_lama' => (string)($asetRow['kode_lokasi'] ?? '-'),
                    'lokasi_baru' => (string)($after['kode_lokasi'] ?? '-'),
                    'keterangan'  => $catatan ?: '',
                ]);
                if ($ba) {
                    $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
                }
            }
            flash_set('success', $msg);
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            flash_set('error', 'Gagal menyimpan opname: ' . $ex->getMessage());
        }

        header('Location: detail.php?id=' . $asetId);
        exit;
    }
}

$id = (int)($_GET['id'] ?? 0);
$kode = trim((string)($_GET['kode'] ?? ''));

$baseSql = 'SELECT a.*, k.nama_kategori, l.kode_lokasi, l.nama_lokasi
            FROM aset_inventaris a
            LEFT JOIN kategori_aset k ON k.id = a.kategori_id
            LEFT JOIN lokasi_cabang l ON l.id = a.lokasi_id';

if ($id > 0) {
    $stmt = $pdo->prepare($baseSql . ' WHERE a.id = ?');
    $stmt->execute([$id]);
} elseif ($kode !== '') {
    $stmt = $pdo->prepare($baseSql . ' WHERE a.kode_inventaris = ?');
    $stmt->execute([$kode]);
} else {
    header('Location: index.php');
    exit;
}

$a = $stmt->fetch();
if (!$a) {
    http_response_code(404);
    exit('Aset tidak ditemukan. <a href="index.php">Kembali</a>');
}

$subStmt = $pdo->prepare('SELECT * FROM aset_detail_unit WHERE aset_id = ? ORDER BY id ASC');
$subStmt->execute([$a['id']]);
$subunits = $subStmt->fetchAll();

$logStmt = $pdo->prepare('SELECT * FROM riwayat_opname WHERE aset_id = ? ORDER BY tanggal_opname DESC, id DESC');
$logStmt->execute([$a['id']]);
$logs = $logStmt->fetchAll();

$lokasiList = $pdo->query('SELECT id, kode_lokasi, nama_lokasi FROM lokasi_cabang ORDER BY kode_lokasi ASC')->fetchAll();
$kondisiList = ['NORMAL', 'BATERAI DROP', 'DROP', 'ADAPTOR RUSAK', 'LCD RUSAK', 'HEAD WARNA RUSAK', 'MESIN PENCACAH RUSAK'];
$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];

$qrPayloads = [
    'url'  => build_qr_payload($a, 'url', $company),
    'text' => build_qr_payload($a, 'text', $company),
];
$qrMode = in_array($_GET['qr'] ?? '', ['text', 'url'], true) ? (string)$_GET['qr'] : 'url';
$isLocalUrl = (bool)preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?(/|$)#i', $qrPayloads['url']);

$flash = flash_get();
$recentBa = ba_pop_recent();
$csrf = csrf_token();
$subCount = count($subunits);
$spek = implode(' · ', array_filter([$a['processor'] ?? '', $a['ram'] ?? '', $a['storage'] ?? '']));
$selisih = (int)$a['selisih'];
$kondisiTxt = trim((string)($a['kondisi'] ?? '')) ?: 'NORMAL';
$isNormal = strtoupper($kondisiTxt) === 'NORMAL';
$defaultHasil = in_array((string)$a['status_opname'], ['SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'], true)
    ? (string)$a['status_opname']
    : 'SESUAI';
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Detail <?= e($a['kode_inventaris']) ?> — <?= e($company) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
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
    body {
      -webkit-font-smoothing: antialiased;
      -moz-osx-font-smoothing: grayscale;
      background-color: #f3f5f8;
    }
    .tabular-nums { font-variant-numeric: tabular-nums; }
    @media (prefers-reduced-motion: no-preference) {
      .modal-open .modal-panel { animation: panelIn 180ms cubic-bezier(0.16, 1, 0.3, 1); }
      @keyframes panelIn {
        from { opacity: 0; transform: translateY(8px) scale(0.985); }
        to { opacity: 1; transform: translateY(0) scale(1); }
      }
    }
    :focus-visible { outline: 2px solid #0f52ba; outline-offset: 2px; }
    input:focus-visible, select:focus-visible, textarea:focus-visible { outline: none; }
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-5xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-3">
    <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
      <a href="index.php" title="Kembali ke daftar aset" aria-label="Kembali ke daftar aset"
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
          <h1 class="font-bold text-[14px] text-slate-900 leading-tight truncate tabular-nums"><?= e($a['kode_inventaris']) ?></h1>
          <p class="text-[11.5px] text-slate-500 leading-tight truncate"><?= e($a['nama_aset']) ?><?= $a['merk'] ? ', ' . e($a['merk']) : '' ?></p>
        </div>
      </a>
    </div>

    <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
      <button type="button" onclick="openOpnameModal()"
              class="inline-flex items-center h-9 px-3 rounded-lg bg-emerald-50 hover:bg-emerald-600 text-emerald-700 hover:text-white border border-emerald-200/80 hover:border-emerald-600 text-xs font-semibold transition">
        <span class="hidden sm:inline">Catat opname</span>
        <span class="sm:hidden">Cek</span>
      </button>
      <a href="form_aset.php?id=<?= (int)$a['id'] ?>"
         class="inline-flex items-center h-9 px-3 sm:px-3.5 rounded-lg bg-tm-cobalt hover:bg-tm-cobalt-hover text-white text-xs font-semibold shadow-sm transition">
        <?= $isAdmin ? 'Edit' : 'Edit umum' ?>
      </a>
      <a href="cetak_stiker.php?ids=<?= (int)$a['id'] ?>&amp;mode=<?= e($qrMode) ?>" target="_blank"
         class="inline-flex items-center h-9 px-2.5 sm:px-3 rounded-lg bg-tm-soft hover:bg-[#dfe9f8] text-tm-navy border border-tm-cobalt/25 text-xs font-semibold transition">
        QR
      </a>
      <?php if ($loggedUser): ?>
        <form method="post" action="logout.php" class="inline pl-1.5 border-l border-slate-200">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <button type="submit" title="Keluar" aria-label="Keluar" class="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="max-w-5xl w-full mx-auto px-4 sm:px-6 py-5 sm:py-6 space-y-5 flex-1">
  <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
    <a href="index.php" class="hover:text-tm-navy font-medium transition">Daftar aset</a>
    <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
    <span class="text-slate-800 font-semibold tabular-nums" aria-current="page"><?= e($a['kode_inventaris']) ?></span>
  </nav>
  <?php if ($flash): ?>
    <div id="flashAlert" role="status" class="flex items-center justify-between gap-3 px-4 py-3 rounded-xl border text-[13px] shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <span class="font-medium"><?= e($flash['msg']) ?></span>
      <button type="button" onclick="document.getElementById('flashAlert')?.remove()" aria-label="Tutup notifikasi" class="opacity-60 hover:opacity-100 w-7 h-7 rounded-lg hover:bg-black/5 flex items-center justify-center text-lg leading-none">&times;</button>
    </div>
  <?php endif; ?>
  <?= ba_render_recent_banner($recentBa) ?>

  <!-- Ringkasan Aset & QR -->
  <section class="bg-white border border-slate-200/90 rounded-2xl overflow-hidden shadow-sheet">
    <div class="bg-tm-navy px-5 sm:px-6 py-4 text-white flex flex-wrap items-center justify-between gap-3">
      <div class="space-y-1">
        <div class="flex flex-wrap items-center gap-2">
          <h2 class="text-lg sm:text-xl font-bold tracking-tight tabular-nums"><?= e($a['kode_inventaris']) ?></h2>
          <span class="px-2 py-0.5 rounded text-[11px] font-semibold <?= $a['status_kode'] === 'BELUM_BERNOMOR' ? 'bg-rose-500/20 text-rose-100 ring-1 ring-inset ring-rose-300/30' : 'bg-white/15 text-blue-50' ?>">
            <?= e($a['entitas']) ?>, <?= $a['status_kode'] === 'BELUM_BERNOMOR' ? 'belum bernomor' : 'bernomor' ?>
          </span>
        </div>
        <p class="text-[13px] text-blue-100/90">
          <strong class="text-white font-semibold"><?= e($a['nama_aset']) ?></strong><?= trim(($a['merk'] ?? '') . ($a['tipe'] ? ' ' . $a['tipe'] : '')) !== '' ? ', ' . e(trim(($a['merk'] ?? '') . ($a['tipe'] ? ' ' . $a['tipe'] : ''))) : '' ?>
        </p>
      </div>
      <div class="flex items-center gap-2">
        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-white text-slate-800 shadow-sm">
          <span class="w-1.5 h-1.5 rounded-full <?= status_dot_class((string)$a['status_opname']) ?>"></span>
          <?= e(status_label((string)$a['status_opname'])) ?>
        </span>
        <?php if ($isAdmin): ?>
        <form method="post" action="detail.php" data-kode="<?= e($a['kode_inventaris']) ?>" onsubmit="return confirm('Hapus aset ' + this.dataset.kode + ' beserta seluruh sub-unit dan riwayat opname?')">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <input type="hidden" name="action" value="delete">
          <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
          <button type="submit" class="h-8 px-2.5 rounded-lg text-[11.5px] font-medium text-blue-100 hover:text-white hover:bg-rose-600/80 transition">
            Hapus
          </button>
        </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="p-5 sm:p-6 grid grid-cols-1 md:grid-cols-3 gap-6">
      <dl class="md:col-span-2 grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-3.5 text-[12.5px]">
        <div>
          <dt class="text-[11.5px] text-slate-400">Kode program</dt>
          <dd class="font-semibold text-slate-900 mt-0.5 tabular-nums"><?= e($a['kode_program'] ?: '-') ?></dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Kategori</dt>
          <dd class="font-semibold text-slate-900 mt-0.5"><?= e($a['nama_kategori'] ?: '-') ?></dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Spesifikasi</dt>
          <dd class="font-semibold text-slate-900 mt-0.5"><?= e($spek ?: '-') ?></dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Tanggal beli</dt>
          <dd class="font-semibold text-slate-900 mt-0.5 tabular-nums"><?= e($a['tanggal_beli'] ?: '-') ?></dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Harga beli</dt>
          <dd class="font-semibold text-slate-900 mt-0.5 tabular-nums"><?= e(rupiah($a['harga'])) ?></dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Lokasi</dt>
          <dd class="font-semibold text-slate-900 mt-0.5">
            <?= e($a['kode_lokasi'] ?: '-') ?><?= $a['nama_lokasi'] ? '<span class="font-normal text-slate-500">, ' . e($a['nama_lokasi']) . '</span>' : '' ?>
          </dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Pemakai / penanggung jawab</dt>
          <dd class="font-semibold text-slate-900 mt-0.5"><?= e($a['pemakai'] ?: '-') ?></dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Qty (lapangan / catatan / selisih)</dt>
          <dd class="font-semibold text-slate-900 mt-0.5 tabular-nums">
            <?= (int)$a['qty_lapangan'] ?> / <?= (int)$a['qty_catatan'] ?> /
            <span class="<?= $selisih === 0 ? 'text-emerald-700' : 'text-rose-600' ?>"><?= $selisih > 0 ? '+' . $selisih : $selisih ?></span>
          </dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Kondisi</dt>
          <dd class="mt-0.5 inline-flex items-center gap-1.5 font-semibold <?= $isNormal ? 'text-emerald-700' : 'text-amber-700' ?>">
            <span class="w-1.5 h-1.5 rounded-full <?= $isNormal ? 'bg-emerald-500' : 'bg-amber-500' ?>"></span>
            <?= e($kondisiTxt) ?>
          </dd>
        </div>
        <div>
          <dt class="text-[11.5px] text-slate-400">Cek opname terakhir</dt>
          <dd class="font-semibold text-slate-900 mt-0.5 tabular-nums"><?= e($a['tanggal_opname_terakhir'] ?: 'Belum pernah dicek') ?></dd>
        </div>
        <div class="sm:col-span-2 pt-1">
          <dt class="text-[11.5px] text-slate-400">Catatan IT</dt>
          <dd class="text-slate-700 mt-1 whitespace-pre-line bg-slate-50 rounded-lg px-3 py-2 border border-slate-200/70"><?= e($a['catatan_it'] ?: '-') ?></dd>
        </div>
        <div class="sm:col-span-2">
          <dt class="text-[11.5px] text-slate-400">Keputusan / tindak lanjut</dt>
          <dd class="text-slate-700 mt-1 whitespace-pre-line bg-slate-50 rounded-lg px-3 py-2 border border-slate-200/70"><?= e($a['keputusan'] ?: '-') ?></dd>
        </div>
      </dl>

      <!-- Preview QR -->
      <div class="flex flex-col items-center justify-start border-t md:border-t-0 md:border-l border-slate-200/80 pt-5 md:pt-0 md:pl-6 gap-3">
        <div class="inline-flex bg-slate-100 p-1 rounded-lg gap-1 text-[11.5px]" role="tablist">
          <button type="button" data-mode="url" onclick="switchQr('url')"
                  class="qr-tab px-3 py-1 rounded-md font-semibold transition">
            URL opname
          </button>
          <button type="button" data-mode="text" onclick="switchQr('text')"
                  class="qr-tab px-3 py-1 rounded-md font-semibold transition">
            Teks lengkap
          </button>
        </div>

        <div id="qrDetail" class="p-3 bg-white border border-slate-200 rounded-xl shadow-sm"></div>

        <div id="localWarn" class="<?= ($qrMode === 'url' && $isLocalUrl) ? '' : 'hidden' ?> w-full text-[11px] bg-amber-50 text-amber-900 border border-amber-200 rounded-lg px-3 py-2 leading-relaxed">
          QR masih mengarah ke <code>localhost</code>. Isi <code>APP_BASE_URL</code> di <code>config.php</code> sebelum mencetak stiker permanen.
        </div>

        <div class="w-full space-y-2">
          <a id="qrPrintLink" href="cetak_stiker.php?ids=<?= (int)$a['id'] ?>&amp;mode=<?= e($qrMode) ?>" target="_blank"
             class="block w-full text-center bg-tm-navy hover:bg-tm-navy-deep text-white text-xs font-semibold px-3 py-2 rounded-lg shadow-sm transition">
            Cetak stiker (<?= (float)$stiker['lebar_mm'] ?>×<?= (float)$stiker['tinggi_mm'] ?> mm)
          </a>
          <a href="opname.php?kode=<?= rawurlencode((string)$a['kode_inventaris']) ?>"
             class="block w-full text-center bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 text-xs font-medium px-3 py-2 rounded-lg transition">
            Buka halaman cek (HP)
          </a>
          <a href="berita_acara.php?q=<?= rawurlencode((string)$a['kode_inventaris']) ?>"
             class="block w-full text-center bg-white hover:bg-tm-soft border border-slate-200 text-tm-navy text-xs font-medium px-3 py-2 rounded-lg transition">
            Riwayat Berita Acara
          </a>
        </div>

        <details class="w-full text-[11px] text-slate-500">
          <summary class="cursor-pointer font-medium hover:text-tm-cobalt">Lihat isi QR</summary>
          <pre id="qrTextPreview" class="mt-2 p-2.5 bg-slate-50 border border-slate-200 rounded-lg text-[10px] whitespace-pre-wrap break-all text-slate-700"></pre>
        </details>
      </div>
    </div>
  </section>

  <!-- Sub-unit / Titik Terkelompok -->
  <section class="bg-white border border-slate-200/90 rounded-2xl shadow-sheet overflow-hidden">
    <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between">
      <h2 class="font-bold text-[13.5px] text-slate-900">Sub-unit / titik terkelompok <span class="text-slate-400 font-medium tabular-nums">(<?= $subCount > 0 ? 'A–' . e(unit_suffix($subCount)) . ' · ' . ($subCount + 1) . ' titik' : '0' ?>)</span></h2>
    </div>

    <?php if ($subunits): ?>
      <div class="overflow-x-auto">
        <table class="w-full text-[12.5px]">
          <thead class="bg-slate-50 text-slate-600 border-b border-slate-200/80 text-left">
            <tr>
              <th class="px-5 py-2.5 text-[11.5px] font-semibold whitespace-nowrap">Sub</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Item</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Merk</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Tgl beli</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Lokasi</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Titik / pemakai</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold text-center w-14">Qty</th>
              <?php if ($isAdmin): ?>
              <th class="px-5 py-2.5 text-[11.5px] font-semibold w-20 text-right">Aksi</th>
              <?php endif; ?>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php $baseKode = trim((string)$a['kode_inventaris']); ?>
            <tr class="bg-tm-soft/35 hover:bg-tm-soft/60 transition-colors">
              <td class="px-5 py-3 whitespace-nowrap">
                <span class="font-bold text-tm-navy tabular-nums"><?= e($baseKode . ' A') ?></span>
                <span class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-tm-soft text-tm-navy">Induk</span>
              </td>
              <td class="px-3 py-3"><?= e($a['nama_aset'] ?: '-') ?></td>
              <td class="px-3 py-3 text-slate-500"><?= e($a['merk'] ?: '-') ?></td>
              <td class="px-3 py-3 whitespace-nowrap text-slate-500 tabular-nums"><?= e($a['tanggal_beli'] ?: '-') ?></td>
              <td class="px-3 py-3"><?= e($a['kode_lokasi'] ?: '-') ?></td>
              <td class="px-3 py-3 font-semibold text-slate-800"><?= e($a['pemakai'] ?: '-') ?></td>
              <td class="px-3 py-3 text-center font-semibold tabular-nums">1</td>
              <?php if ($isAdmin): ?>
              <td class="px-5 py-3 text-right text-slate-300">—</td>
              <?php endif; ?>
            </tr>
            <?php foreach ($subunits as $i => $s): ?>
              <tr class="hover:bg-tm-soft/45 transition-colors">
                <td class="px-5 py-3 whitespace-nowrap font-bold text-slate-700 tabular-nums"><?= e($baseKode . ' ' . unit_suffix($i + 1)) ?></td>
                <td class="px-3 py-3"><?= e($s['nama_item'] ?: '-') ?></td>
                <td class="px-3 py-3 text-slate-500"><?= e($s['merk'] ?: '-') ?></td>
                <td class="px-3 py-3 whitespace-nowrap text-slate-500 tabular-nums"><?= e($s['tanggal_beli'] ?: '-') ?></td>
                <td class="px-3 py-3"><?= e($s['lokasi_kode'] ?: '-') ?></td>
                <td class="px-3 py-3 font-semibold text-slate-800"><?= e($s['lokasi_pemakai'] ?: '-') ?></td>
                <td class="px-3 py-3 text-center font-semibold tabular-nums"><?= (int)$s['qty'] ?></td>
                <?php if ($isAdmin): ?>
                <td class="px-5 py-3 text-right">
                  <form method="post" action="detail.php" onsubmit="return confirm('Hapus titik ini?')">
                    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                    <input type="hidden" name="action" value="del_subunit">
                    <input type="hidden" name="aset_id" value="<?= (int)$a['id'] ?>">
                    <input type="hidden" name="subunit_id" value="<?= (int)$s['id'] ?>">
                    <button type="submit" class="text-[11.5px] font-semibold text-rose-600 hover:underline">Hapus</button>
                  </form>
                </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="px-5 py-5 text-xs text-slate-400">Belum ada sub-unit terkelompok.</p>
    <?php endif; ?>

    <?php if ($isAdmin): ?>
    <form method="post" action="detail.php" class="p-4 bg-slate-50 border-t border-slate-200/70 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-12 gap-2 text-xs">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="action" value="add_subunit">
      <input type="hidden" name="aset_id" value="<?= (int)$a['id'] ?>">
      <input name="nama_item" maxlength="120" value="<?= e($a['nama_aset']) ?>" placeholder="Nama item" class="md:col-span-2 h-9 bg-white border border-slate-200 rounded-lg px-2.5 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt">
      <input name="merk" maxlength="80" value="<?= e($a['merk']) ?>" placeholder="Merk" class="md:col-span-2 h-9 bg-white border border-slate-200 rounded-lg px-2.5 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt">
      <input type="date" name="tanggal_beli" value="<?= e($a['tanggal_beli']) ?>" class="md:col-span-2 h-9 bg-white border border-slate-200 rounded-lg px-2.5 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt">
      <input name="lokasi_kode" list="dl_lokasi_kode" maxlength="30" value="<?= e($a['kode_lokasi']) ?>" placeholder="Kode lokasi" class="md:col-span-2 h-9 bg-white border border-slate-200 rounded-lg px-2.5 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt">
      <input name="lokasi_pemakai" maxlength="180" placeholder="Titik / pemakai *" required class="md:col-span-2 h-9 bg-white border border-slate-200 rounded-lg px-2.5 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt">
      <input type="number" min="1" name="qty" value="1" class="md:col-span-1 h-9 bg-white border border-slate-200 rounded-lg px-2.5 tabular-nums focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt">
      <button type="submit" class="md:col-span-1 h-9 bg-tm-navy hover:bg-tm-navy-deep text-white rounded-lg px-2 font-semibold transition">Tambah</button>
    </form>
    <?php endif; ?>
  </section>

  <!-- Riwayat Stok Opname -->
  <section class="bg-white border border-slate-200/90 rounded-2xl shadow-sheet overflow-hidden">
    <div class="px-5 py-3.5 border-b border-slate-100 flex items-center justify-between gap-2">
      <h2 class="font-bold text-[13.5px] text-slate-900">Riwayat stok opname <span class="text-slate-400 font-medium tabular-nums">(<?= count($logs) ?>)</span></h2>
      <button type="button" onclick="openOpnameModal()" class="text-xs font-semibold text-emerald-700 hover:underline">Catat cek baru</button>
    </div>

    <?php if ($logs): ?>
      <div class="overflow-x-auto">
        <table class="w-full text-[12.5px]">
          <thead class="bg-slate-50 text-slate-600 border-b border-slate-200/80 text-left">
            <tr>
              <th class="px-5 py-2.5 text-[11.5px] font-semibold">Periode &amp; waktu</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Petugas</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Hasil</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Lokasi / pemakai</th>
              <th class="px-3 py-2.5 text-[11.5px] font-semibold">Qty / kondisi</th>
              <th class="px-5 py-2.5 text-[11.5px] font-semibold">Catatan</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($logs as $l): ?>
              <tr class="hover:bg-tm-soft/45 align-top transition-colors">
                <td class="px-5 py-3 whitespace-nowrap">
                  <div class="font-semibold text-slate-800"><?= e($l['periode']) ?></div>
                  <div class="text-slate-400 text-[11px] tabular-nums"><?= e($l['tanggal_opname']) ?></div>
                </td>
                <td class="px-3 py-3 text-slate-700"><?= e($l['petugas']) ?></td>
                <td class="px-3 py-3 whitespace-nowrap">
                  <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold <?= status_pill_class((string)$l['status_hasil']) ?>">
                    <span class="w-1.5 h-1.5 rounded-full <?= status_dot_class((string)$l['status_hasil']) ?>"></span>
                    <?= e(status_label((string)$l['status_hasil'])) ?>
                  </span>
                </td>
                <td class="px-3 py-3"><?= e($l['lokasi_aktual'] ?: '-') ?> / <?= e($l['pemakai_aktual'] ?: '-') ?></td>
                <td class="px-3 py-3 tabular-nums"><?= (int)$l['qty_fisik'] ?>, <?= e($l['kondisi_aktual'] ?: 'NORMAL') ?></td>
                <td class="px-5 py-3 whitespace-pre-line text-slate-600"><?= e($l['catatan'] ?: '-') ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php else: ?>
      <p class="px-5 py-6 text-xs text-slate-400">Belum ada log pengecekan opname untuk aset ini.</p>
    <?php endif; ?>
  </section>
</main>

<footer class="max-w-5xl w-full mx-auto px-4 sm:px-6 pb-7 pt-2 text-[11.5px] text-slate-500 flex flex-wrap justify-between gap-2">
  <span>&copy; <?= date('Y') ?> <?= e($company) ?>, <?= e($stiker['subjudul']) ?></span>
  <a href="index.php" class="hover:text-tm-cobalt">Kembali ke daftar</a>
</footer>

<!-- Modal Input Stok Opname -->
<div id="opnameModal" role="dialog" aria-modal="true" aria-labelledby="opModalTitle"
     class="hidden fixed inset-0 bg-slate-900/45 backdrop-blur-[2px] z-50 flex items-center justify-center p-4"
     onclick="if (event.target === this) closeModal('opnameModal')">
  <form method="post" action="detail.php" class="modal-panel bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden border border-slate-200">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="opname">
    <input type="hidden" name="aset_id" value="<?= (int)$a['id'] ?>">

    <div class="px-5 py-4 bg-tm-navy text-white flex justify-between items-center">
      <div>
        <h2 id="opModalTitle" class="font-bold text-[15px] leading-tight">Catat hasil stok opname</h2>
        <p class="text-xs text-blue-200 font-semibold mt-0.5 tabular-nums"><?= e($a['kode_inventaris']) ?></p>
      </div>
      <button type="button" onclick="closeModal('opnameModal')" aria-label="Tutup dialog" class="w-8 h-8 rounded-lg text-blue-100 hover:text-white hover:bg-white/10 flex items-center justify-center text-xl leading-none transition">&times;</button>
    </div>

    <div class="p-5 space-y-4 text-[12.5px]">
      <div>
        <span class="font-semibold text-slate-800 block mb-2">Hasil verifikasi</span>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-2">
          <?php
          $opOptions = [
              'SESUAI'          => ['Sesuai', 'peer-checked:bg-emerald-600 peer-checked:text-white peer-checked:border-emerald-600'],
              'PERLU_PERBAIKAN' => ['Perbaikan', 'peer-checked:bg-amber-500 peer-checked:text-white peer-checked:border-amber-500'],
              'HILANG'          => ['Hilang', 'peer-checked:bg-rose-600 peer-checked:text-white peer-checked:border-rose-600'],
              'DIHAPUSKAN'      => ['Dihapuskan', 'peer-checked:bg-slate-700 peer-checked:text-white peer-checked:border-slate-700'],
          ];
          foreach ($opOptions as $val => [$lbl, $cls]): ?>
            <label class="cursor-pointer">
              <input type="radio" name="status_hasil" value="<?= $val ?>" class="sr-only peer" <?= $defaultHasil === $val ? 'checked' : '' ?>>
              <div class="border border-slate-200 bg-slate-50 rounded-lg py-2 px-2 text-center font-semibold text-xs text-slate-600 hover:bg-slate-100 peer-focus-visible:ring-2 peer-focus-visible:ring-tm-cobalt/40 transition <?= $cls ?>">
                <?= e($lbl) ?>
              </div>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label class="font-medium text-slate-600">Periode</label>
          <input name="periode" value="<?= e($defaultPeriode) ?>" required class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label class="font-medium text-slate-600">Tanggal &amp; jam cek</label>
          <input type="datetime-local" name="tanggal_opname" value="<?= date('Y-m-d\TH:i') ?>" required class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label class="font-medium text-slate-600">Petugas</label>
          <input name="petugas" value="<?= e($defaultPetugas) ?>" required <?= $isAdmin ? '' : 'readonly' ?> class="w-full h-9 mt-1 border border-slate-200 <?= $isAdmin ? 'bg-slate-50 focus:bg-white' : 'bg-slate-100 text-slate-500 cursor-not-allowed' ?> rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label class="font-medium text-slate-600">Lokasi aktual</label>
          <select name="lokasi_id" class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
            <option value="">Tidak ditentukan</option>
            <?php foreach ($lokasiList as $lok): ?>
              <option value="<?= (int)$lok['id'] ?>" <?= (string)$a['lokasi_id'] === (string)$lok['id'] ? 'selected' : '' ?>>
                <?= e($lok['kode_lokasi']) ?> - <?= e($lok['nama_lokasi']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label class="font-medium text-slate-600">Pemakai aktual</label>
          <input name="pemakai_aktual" value="<?= e($a['pemakai']) ?>" class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label class="font-medium text-slate-600">Qty fisik</label>
          <input type="number" min="0" name="qty_fisik" value="<?= (int)$a['qty_lapangan'] ?>" class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 tabular-nums focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div class="sm:col-span-2">
          <label class="font-medium text-slate-600">Kondisi aktual</label>
          <input name="kondisi_aktual" list="dl_kondisi" value="<?= e($kondisiTxt) ?>" class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div class="sm:col-span-2">
          <label class="font-medium text-slate-600">Catatan temuan</label>
          <textarea name="catatan" rows="2" placeholder="Opsional, misalnya: unit normal dan kabel charger lengkap" class="w-full mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition"></textarea>
        </div>
      </div>
    </div>

    <div class="px-5 py-3.5 border-t border-slate-100 flex justify-end gap-2 bg-slate-50">
      <button type="button" onclick="closeModal('opnameModal')" class="h-9 px-4 text-xs font-semibold text-slate-600 bg-white border border-slate-200 hover:bg-slate-200/70 rounded-lg transition">Batal</button>
      <button type="submit" class="h-9 px-5 text-xs bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-lg shadow-sm transition">Simpan opname</button>
    </div>
  </form>
</div>

<datalist id="dl_lokasi_kode">
  <?php foreach ($lokasiList as $lok): ?><option value="<?= e($lok['kode_lokasi']) ?>"><?php endforeach; ?>
</datalist>
<datalist id="dl_kondisi">
  <?php foreach ($kondisiList as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?>
</datalist>

<script>
const assetId = <?= (int)$a['id'] ?>;
const qrPayloads = <?= json_encode($qrPayloads, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const isLocalUrl = <?= $isLocalUrl ? 'true' : 'false' ?>;

function switchQr(mode) {
  const box = document.getElementById('qrDetail');
  box.innerHTML = '';
  const payload = qrPayloads[mode] || qrPayloads.url;
  new QRCode(box, {
    text: payload,
    width: 168,
    height: 168,
    colorDark: '#002c54',
    colorLight: '#ffffff',
    correctLevel: mode === 'url' ? QRCode.CorrectLevel.M : QRCode.CorrectLevel.L
  });
  document.getElementById('qrTextPreview').textContent = payload;
  document.getElementById('qrPrintLink').href = 'cetak_stiker.php?ids=' + assetId + '&mode=' + encodeURIComponent(mode);
  document.getElementById('localWarn').classList.toggle('hidden', !(mode === 'url' && isLocalUrl));
  document.querySelectorAll('.qr-tab').forEach(btn => {
    const active = btn.dataset.mode === mode;
    btn.className = 'qr-tab px-3 py-1 rounded-md font-semibold transition ' +
      (active ? 'bg-white text-tm-navy shadow-sm' : 'text-slate-500 hover:text-slate-800');
  });
}

function openOpnameModal() {
  const modal = document.getElementById('opnameModal');
  modal.classList.remove('hidden');
  modal.classList.add('modal-open');
}
function closeModal(id) {
  const modal = document.getElementById(id);
  modal.classList.add('hidden');
  modal.classList.remove('modal-open');
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeModal('opnameModal'); });

switchQr(<?= json_encode($qrMode) ?>);
</script>
</body>
</html>