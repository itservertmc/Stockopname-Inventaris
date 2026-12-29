<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_once __DIR__ . '/ba_helper.php';

// Otomatis aktif jika config.php sudah memakai helper login
if (function_exists('require_login')) {
    require_login();
}

$pdo = db();
$loggedUser = function_exists('current_user') ? current_user() : null;
$isAdmin = is_admin();
$defaultPetugas = (string)($loggedUser['nama_lengkap'] ?? ($_SESSION['last_petugas'] ?? 'IT Staff'));

$bulanIndo = ['', 'JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];
$defaultPeriode = $bulanIndo[(int)date('n')] . ' ' . date('Y');

// Helper membangun query string filter yang aman untuk redirect & tautan
function build_filter_qs(array $src): string
{
    $allowed = [];
    foreach (['q', 'entitas', 'lokasi_id', 'kategori_id', 'status', 'status_kode', 'tindak_lanjut'] as $k) {
        $v = trim((string)($src[$k] ?? ''));
        if ($v !== '') {
            $allowed[$k] = $v;
        }
    }
    return http_build_query($allowed);
}

// Handle POST: Quick Opname & Hapus Aset (self-contained)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = (string)($_POST['action'] ?? '');
    $qsRaw = (string)($_POST['filter_qs'] ?? '');
    parse_str($qsRaw, $qsArr);
    $redirectQs = build_filter_qs($qsArr);
    $redirectUrl = 'index.php' . ($redirectQs !== '' ? '?' . $redirectQs : '');

    if ($action === 'delete') {
        require_role('ADMIN');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $oldAsset = ba_asset_with_lokasi($pdo, $id);
            $stmt = $pdo->prepare('DELETE FROM aset_inventaris WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->rowCount() > 0 && $oldAsset) {
                $ba = ba_create_from_asset($pdo, 'KELUAR', $oldAsset);
                $msg = 'Aset ' . $oldAsset['kode_inventaris'] . ' beserta sub-unit dan riwayat opname berhasil dihapus.';
                if ($ba) {
                    $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
                }
                flash_set('success', $msg);
            } else {
                flash_set('error', 'Aset tidak ditemukan atau sudah dihapus.');
            }
        }
        header('Location: ' . $redirectUrl);
        exit;
    }

    if ($action === 'opname') {
        $id = (int)($_POST['id'] ?? 0);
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

        try {
            $asetRow = ba_asset_with_lokasi($pdo, $id);
            if (!$asetRow) {
                flash_set('error', 'Aset tidak ditemukan.');
                header('Location: ' . $redirectUrl);
                exit;
            }
            $oldLokasiId = $asetRow['lokasi_id'] !== null ? (int)$asetRow['lokasi_id'] : null;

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
                $id, $periode, $tglOpname, $petugas, $lokasiKode,
                $pemakaiAktual, $qtyFisik, $kondisiAktual, $statusHasil, $catatan,
            ]);

            $upd = $pdo->prepare(
                'UPDATE aset_inventaris
                 SET lokasi_id = ?, pemakai = ?, qty_lapangan = ?, kondisi = ?, status_opname = ?, tanggal_opname_terakhir = ?
                 WHERE id = ?'
            );
            $upd->execute([
                $lokasiId, $pemakaiAktual, $qtyFisik, $kondisiAktual, $statusHasil, $tglOpname, $id,
            ]);

            $pdo->commit();
            $msg = 'Hasil opname ' . $asetRow['kode_inventaris'] . ' (' . status_label($statusHasil) . ') berhasil disimpan.';
            if ($oldLokasiId !== $lokasiId) {
                $after = ba_asset_with_lokasi($pdo, $id) ?: $asetRow;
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

        header('Location: ' . $redirectUrl);
        exit;
    }
}

// Filter GET
$q = trim((string)($_GET['q'] ?? ''));
$entitas = trim((string)($_GET['entitas'] ?? ''));
$lokasiIdFilter = trim((string)($_GET['lokasi_id'] ?? ''));
$kategoriIdFilter = trim((string)($_GET['kategori_id'] ?? ''));
$statusOp = trim((string)($_GET['status'] ?? ''));
$statusKodeFilter = trim((string)($_GET['status_kode'] ?? ''));
$tindakLanjut = trim((string)($_GET['tindak_lanjut'] ?? '')) === '1' ? '1' : '';

$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(a.kode_inventaris LIKE ? OR a.kode_program LIKE ? OR a.nama_aset LIKE ? OR a.merk LIKE ? OR a.tipe LIKE ? OR a.pemakai LIKE ? OR l.kode_lokasi LIKE ? OR l.nama_lokasi LIKE ? OR k.nama_kategori LIKE ? OR a.catatan_it LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
}
if ($entitas !== '' && in_array($entitas, ['INVE', 'PT', 'CV', 'SN', 'BLM'], true)) {
    $where[] = 'a.entitas = ?';
    $params[] = $entitas;
} else {
    $entitas = '';
}
if ($lokasiIdFilter !== '' && ctype_digit($lokasiIdFilter)) {
    $where[] = 'a.lokasi_id = ?';
    $params[] = (int)$lokasiIdFilter;
} else {
    $lokasiIdFilter = '';
}
if ($kategoriIdFilter !== '' && ctype_digit($kategoriIdFilter)) {
    $where[] = 'a.kategori_id = ?';
    $params[] = (int)$kategoriIdFilter;
} else {
    $kategoriIdFilter = '';
}
if ($statusOp !== '' && in_array($statusOp, ['BELUM_DICEK', 'SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'], true)) {
    $where[] = 'a.status_opname = ?';
    $params[] = $statusOp;
    $tindakLanjut = '';
} else {
    $statusOp = '';
}
if ($statusKodeFilter !== '' && in_array($statusKodeFilter, ['BERNOMOR', 'BELUM_BERNOMOR'], true)) {
    $where[] = 'a.status_kode = ?';
    $params[] = $statusKodeFilter;
} else {
    $statusKodeFilter = '';
}
if ($tindakLanjut === '1') {
    $where[] = "a.status_opname IN ('PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN')";
}

$sql = 'SELECT a.*,
               k.nama_kategori,
               l.kode_lokasi,
               l.nama_lokasi,
               (SELECT COUNT(*) FROM aset_detail_unit d WHERE d.aset_id = a.id) AS jml_subunit
        FROM aset_inventaris a
        LEFT JOIN kategori_aset k ON k.id = a.kategori_id
        LEFT JOIN lokasi_cabang l ON l.id = a.lokasi_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY ' . entitas_order_sql('a') . ', a.kode_inventaris ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = $stmt->fetchAll();

$kpi = $pdo->query("SELECT
    COUNT(*) AS total,
    COALESCE(SUM(CASE WHEN status_kode = 'BERNOMOR' THEN 1 ELSE 0 END), 0) AS bernomor,
    COALESCE(SUM(CASE WHEN status_kode = 'BELUM_BERNOMOR' THEN 1 ELSE 0 END), 0) AS belum_nomor,
    COALESCE(SUM(CASE WHEN status_opname = 'SESUAI' THEN 1 ELSE 0 END), 0) AS sesuai,
    COALESCE(SUM(CASE WHEN status_opname = 'BELUM_DICEK' THEN 1 ELSE 0 END), 0) AS belum_cek,
    COALESCE(SUM(CASE WHEN status_opname IN ('PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN') THEN 1 ELSE 0 END), 0) AS tindak_lanjut
    FROM aset_inventaris")->fetch() ?: [];

$totalAset = (int)($kpi['total'] ?? 0);
$belumCek = (int)($kpi['belum_cek'] ?? 0);
$sudahDicek = max(0, $totalAset - $belumCek);
$persenDicek = $totalAset > 0 ? (int)round(($sudahDicek / $totalAset) * 100) : 0;

$lokasiList = $pdo->query('SELECT id, kode_lokasi, nama_lokasi FROM lokasi_cabang ORDER BY kode_lokasi ASC')->fetchAll();
$kategoriList = $pdo->query('SELECT id, nama_kategori FROM kategori_aset ORDER BY nama_kategori ASC')->fetchAll();
$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$stikerPerLembar = (int)$stiker['kolom_a4'] * (int)$stiker['baris_a4'];
$kondisiList = ['NORMAL', 'BATERAI DROP', 'DROP', 'ADAPTOR RUSAK', 'LCD RUSAK', 'HEAD WARNA RUSAK', 'MESIN PENCACAH RUSAK'];

$lokasiMap = [];
foreach ($lokasiList as $lok) {
    $lokasiMap[(string)$lok['id']] = (string)$lok['kode_lokasi'];
}
$kategoriMap = [];
foreach ($kategoriList as $kat) {
    $kategoriMap[(string)$kat['id']] = (string)$kat['nama_kategori'];
}

$activeFilters = [
    'q'             => $q,
    'entitas'       => $entitas,
    'lokasi_id'     => $lokasiIdFilter,
    'kategori_id'   => $kategoriIdFilter,
    'status'        => $statusOp,
    'status_kode'   => $statusKodeFilter,
    'tindak_lanjut' => $tindakLanjut,
];
$filterQs = build_filter_qs($activeFilters);
$filterSuffix = $filterQs !== '' ? '?' . $filterQs : '';
$hasFilter = $filterQs !== '';
$addUrl = 'form_aset.php' . ($entitas !== '' ? '?entitas=' . urlencode($entitas) : '');

// Helper buat URL tanpa satu filter (untuk chip hapus filter)
$removeFilterUrl = static function (string $key) use ($activeFilters): string {
    $copy = $activeFilters;
    $copy[$key] = '';
    $qs = build_filter_qs($copy);
    return 'index.php' . ($qs !== '' ? '?' . $qs : '');
};

$flash = flash_get();
$recentBa = ba_pop_recent();
$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Inventaris &amp; Stok Opname IT — <?= e($company) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['"Plus Jakarta Sans"', 'ui-sans-serif', 'system-ui', 'sans-serif'],
          },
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
            bar: '0 16px 36px -8px rgba(0, 44, 84, 0.38)',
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
      overflow-anchor: none;
    }
    .tabular-nums { font-variant-numeric: tabular-nums; }
    .ledger-surface {
      background-color: #003b6f;
      background-image:
        radial-gradient(circle at 96% 18%, rgba(255, 255, 255, 0.08) 0, rgba(255, 255, 255, 0.08) 110px, transparent 111px),
        radial-gradient(circle at 100% 100%, rgba(15, 82, 186, 0.45) 0, rgba(15, 82, 186, 0.45) 220px, transparent 221px);
    }
    /* Floating sticky ledger dengan transisi halus */
    .summary-ledger {
      will-change: transform, box-shadow;
      transition:
        box-shadow 420ms cubic-bezier(0.22, 1, 0.36, 1),
        transform 420ms cubic-bezier(0.22, 1, 0.36, 1),
        border-color 360ms ease;
    }
    .summary-ledger .ledger-surface {
      transition: padding 380ms cubic-bezier(0.22, 1, 0.36, 1);
    }
    .summary-ledger .ledger-collapse {
      display: grid;
      grid-template-rows: 1fr;
      opacity: 1;
      transition:
        grid-template-rows 380ms cubic-bezier(0.22, 1, 0.36, 1),
        opacity 260ms ease,
        margin 380ms cubic-bezier(0.22, 1, 0.36, 1);
    }
    .summary-ledger .ledger-collapse > div,
    .summary-ledger .ledger-collapse > span {
      overflow: hidden;
      min-height: 0;
    }
    .summary-ledger .ledger-title {
      transition: font-size 360ms cubic-bezier(0.22, 1, 0.36, 1);
    }
    .summary-ledger .ledger-tile {
      transition:
        padding 360ms cubic-bezier(0.22, 1, 0.36, 1),
        background-color 220ms ease;
    }
    .summary-ledger .ledger-num {
      transition: font-size 360ms cubic-bezier(0.22, 1, 0.36, 1);
    }
    .summary-ledger .ledger-num-wrap {
      transition: margin 360ms cubic-bezier(0.22, 1, 0.36, 1);
    }
    @media (min-width: 768px) {
      .summary-ledger.is-floating {
        transform: translateY(2px);
        box-shadow:
          0 18px 36px -14px rgba(0, 44, 84, 0.24),
          0 6px 14px -8px rgba(15, 23, 42, 0.14);
        border-color: rgba(0, 59, 111, 0.16);
      }
      .summary-ledger.is-floating .ledger-surface {
        padding-top: 0.7rem;
        padding-bottom: 0.7rem;
      }
      .summary-ledger.is-floating .ledger-title {
        font-size: 1rem;
        line-height: 1.3;
      }
      .summary-ledger.is-floating .ledger-collapse {
        grid-template-rows: 0fr;
        opacity: 0;
        margin-top: 0 !important;
      }
      .summary-ledger.is-floating .ledger-progress-head {
        margin-bottom: 0.3rem;
      }
      .summary-ledger.is-floating .ledger-tile {
        padding-top: 0.55rem;
        padding-bottom: 0.6rem;
        backdrop-filter: blur(8px);
      }
      .summary-ledger.is-floating .ledger-tile.bg-white {
        background-color: rgba(255, 255, 255, 0.94);
      }
      .summary-ledger.is-floating .ledger-num-wrap {
        margin-top: 0.25rem;
      }
      .summary-ledger.is-floating .ledger-num {
        font-size: 1.25rem;
      }
    }
    @media (prefers-reduced-motion: reduce) {
      .summary-ledger,
      .summary-ledger .ledger-surface,
      .summary-ledger .ledger-collapse,
      .summary-ledger .ledger-title,
      .summary-ledger .ledger-tile,
      .summary-ledger .ledger-num,
      .summary-ledger .ledger-num-wrap {
        transition: none !important;
      }
    }
    .row-item.is-selected {
      background-color: #edf3fb;
    }
    .table-scroll::-webkit-scrollbar {
      height: 8px;
      width: 8px;
    }
    .table-scroll::-webkit-scrollbar-track {
      background: #f1f5f9;
    }
    .table-scroll::-webkit-scrollbar-thumb {
      background: #cbd5e1;
      border-radius: 9999px;
    }
    .table-scroll::-webkit-scrollbar-thumb:hover {
      background: #94a3b8;
    }
    @media (prefers-reduced-motion: no-preference) {
      .modal-open .modal-panel {
        animation: panelIn 180ms cubic-bezier(0.16, 1, 0.3, 1);
      }
      @keyframes panelIn {
        from { opacity: 0; transform: translateY(8px) scale(0.985); }
        to { opacity: 1; transform: translateY(0) scale(1); }
      }
    }
    :focus-visible {
      outline: 2px solid #0f52ba;
      outline-offset: 2px;
    }
    input:focus-visible,
    select:focus-visible,
    textarea:focus-visible {
      outline: none;
    }
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<!-- Header utama -->
<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-[1380px] mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-3">
    <a href="index.php" class="flex items-center gap-3.5 min-w-0 group" title="Kembali ke daftar aset">
      <img src="assets/tm_logo.png" alt="<?= e($company) ?>" data-company="<?= e($company) ?>" class="h-8 sm:h-9 w-auto object-contain shrink-0"
           onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'text-sm font-extrabold text-tm-navy tracking-tight whitespace-nowrap',textContent:this.dataset.company}))">
      <div class="hidden sm:block h-7 w-px bg-slate-200 shrink-0"></div>
      <div class="hidden sm:block min-w-0">
        <div class="text-[14px] font-bold text-slate-900 leading-tight truncate">Inventaris &amp; stok opname IT</div>
        <div class="text-[11.5px] text-slate-500 leading-tight truncate"><?= e($stiker['subjudul']) ?></div>
      </div>
    </a>

    <div class="flex items-center gap-1.5 sm:gap-2 shrink-0">
      <?php if ($isAdmin): ?>
      <a href="kelola_user.php" title="Kelola akun &amp; role"
         class="inline-flex items-center gap-1.5 h-9 px-2.5 sm:px-3 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 hover:border-slate-300 text-slate-600 text-xs font-medium transition">
        <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
        <span class="hidden lg:inline">User</span>
      </a>
      <button type="button" onclick="openImportModal()" title="Import data CSV"
              class="inline-flex items-center gap-1.5 h-9 px-2.5 sm:px-3 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 hover:border-slate-300 text-slate-600 text-xs font-medium transition">
        <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M12 12V4m0 0l-3 3m3-3l3 3"/></svg>
        <span class="hidden lg:inline">Import</span>
      </button>
      <?php endif; ?>

      <a href="berita_acara.php" title="Arsip Berita Acara"
         class="inline-flex items-center gap-1.5 h-9 px-2.5 sm:px-3 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 hover:border-slate-300 text-slate-600 text-xs font-medium transition">
        <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
        <span class="hidden lg:inline">Berita Acara</span>
      </a>

      <a href="export_csv.php<?= e($filterSuffix) ?>" title="Export CSV sesuai filter"
         class="inline-flex items-center gap-1.5 h-9 px-2.5 sm:px-3 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 hover:border-slate-300 text-slate-600 text-xs font-medium transition">
        <svg class="w-4 h-4 text-slate-500 shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M12 4v12m0 0l-3-3m3 3l3-3"/></svg>
        <span class="hidden lg:inline">Export</span>
      </a>

      <a href="cetak_stiker.php<?= e($filterSuffix) ?>" target="_blank" title="Cetak stiker A4 sesuai filter"
         class="inline-flex items-center gap-1.5 h-9 px-2.5 sm:px-3 rounded-lg border border-tm-cobalt/25 bg-tm-soft hover:bg-[#dfe9f8] text-tm-navy text-xs font-semibold transition">
        <svg class="w-4 h-4 text-tm-cobalt shrink-0" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V4h12v5M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v6H6v-6z"/></svg>
        <span class="hidden sm:inline">Cetak stiker</span>
      </a>

      <?php if ($isAdmin): ?>
      <a href="<?= e($addUrl) ?>"
         class="inline-flex items-center gap-1.5 h-9 px-3 sm:px-3.5 rounded-lg bg-tm-cobalt hover:bg-tm-cobalt-hover text-white text-xs font-semibold shadow-sm transition">
        <svg class="w-4 h-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 5v14M5 12h14"/></svg>
        <span class="hidden sm:inline">Tambah aset</span>
        <span class="sm:hidden">Tambah</span>
      </a>
      <?php endif; ?>

      <?php if ($loggedUser): ?>
        <div class="flex items-center gap-2 pl-2 ml-0.5 sm:ml-1 border-l border-slate-200">
          <div class="hidden xl:block text-right leading-tight">
            <div class="text-xs font-semibold text-slate-800"><?= e($loggedUser['nama_lengkap'] ?? $loggedUser['username']) ?></div>
            <div class="text-[11px] text-slate-400"><?= e(role_label((string)($loggedUser['role'] ?? 'PETUGAS'))) ?></div>
          </div>
          <form method="post" action="logout.php" class="inline">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <button type="submit" title="Keluar dari akun" aria-label="Keluar dari akun"
                    class="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
              <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
            </button>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="max-w-[1380px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-5 sm:py-6 space-y-5 flex-1">

  <!-- Notifikasi Flash -->
  <?php if ($flash): ?>
    <div id="flashAlert" role="status"
         class="flex items-center justify-between gap-3 px-4 py-3 rounded-xl border text-sm shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <div class="flex items-center gap-2.5 min-w-0">
        <?php if ($flash['type'] === 'success'): ?>
          <svg class="w-4 h-4 shrink-0 text-emerald-600" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
        <?php else: ?>
          <svg class="w-4 h-4 shrink-0 text-rose-600" fill="none" stroke="currentColor" stroke-width="2.2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>
        <?php endif; ?>
        <span class="font-medium text-[13px]"><?= e($flash['msg']) ?></span>
      </div>
      <button type="button" onclick="document.getElementById('flashAlert')?.remove()" aria-label="Tutup notifikasi"
              class="text-current opacity-60 hover:opacity-100 w-7 h-7 rounded-lg hover:bg-black/5 flex items-center justify-center text-lg leading-none transition shrink-0">&times;</button>
    </div>
  <?php endif; ?>
  <?= ba_render_recent_banner($recentBa) ?>

  <!-- Ledger Ringkasan & Progres Opname (sticky melayang di desktop) -->
  <section id="summaryLedger" aria-label="Ringkasan inventaris dan progres opname" class="summary-ledger md:sticky md:top-[76px] z-20 rounded-2xl overflow-hidden shadow-ledger border border-tm-navy/10 bg-white">
    <div class="ledger-surface px-5 sm:px-6 py-5 text-white">
      <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div class="min-w-0">
          <h1 class="ledger-title text-lg sm:text-xl font-bold tracking-tight text-white">Ringkasan inventaris IT</h1>
          <div class="ledger-collapse mt-1">
            <div>
              <p class="text-[13px] text-blue-100/90 max-w-xl">
                <span class="font-semibold text-white tabular-nums"><?= $sudahDicek ?></span> dari
                <span class="font-semibold text-white tabular-nums"><?= $totalAset ?></span> aset sudah diverifikasi pada stok opname.
                Pilih angka di bawah untuk memfilter daftar.
              </p>
            </div>
          </div>
        </div>

        <div class="w-full md:w-72 lg:w-80 shrink-0">
          <div class="ledger-progress-head flex items-baseline justify-between text-xs mb-2">
            <span class="text-blue-100/90 font-medium">Progres opname</span>
            <span class="text-base font-bold text-white tabular-nums"><?= $persenDicek ?>%</span>
          </div>
          <div class="h-2 w-full rounded-full bg-white/15 overflow-hidden" role="progressbar" aria-valuenow="<?= $persenDicek ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Persentase aset sudah dicek">
            <div class="h-full rounded-full bg-emerald-400 transition-all duration-500" style="width: <?= $persenDicek ?>%;"></div>
          </div>
          <div class="ledger-collapse mt-1.5">
            <div class="flex items-center justify-between text-[11px] text-blue-100/75 tabular-nums">
              <span><?= $sudahDicek ?> sudah dicek</span>
              <span><?= $belumCek ?> belum dicek</span>
            </div>
          </div>
        </div>
      </div>
    </div>

    <?php
    $ledgerItems = [
      [
        'label'     => 'Total aset',
        'sub'       => 'Semua data',
        'value'     => $totalAset,
        'url'       => 'index.php',
        'active'    => !$hasFilter,
        'numCls'    => 'text-tm-navy',
        'accentBar' => 'bg-tm-navy',
        'activeBg'  => 'bg-tm-soft/80',
      ],
      [
        'label'     => 'Bernomor',
        'sub'       => 'Kode terpasang',
        'value'     => (int)($kpi['bernomor'] ?? 0),
        'url'       => $statusKodeFilter === 'BERNOMOR' ? 'index.php' : 'index.php?status_kode=BERNOMOR',
        'active'    => $statusKodeFilter === 'BERNOMOR',
        'numCls'    => 'text-slate-900',
        'accentBar' => 'bg-tm-cobalt',
        'activeBg'  => 'bg-tm-soft/80',
      ],
      [
        'label'     => 'Belum bernomor',
        'sub'       => 'Perlu penomoran',
        'value'     => (int)($kpi['belum_nomor'] ?? 0),
        'url'       => $statusKodeFilter === 'BELUM_BERNOMOR' ? 'index.php' : 'index.php?status_kode=BELUM_BERNOMOR',
        'active'    => $statusKodeFilter === 'BELUM_BERNOMOR',
        'numCls'    => 'text-rose-700',
        'accentBar' => 'bg-rose-600',
        'activeBg'  => 'bg-rose-50/70',
      ],
      [
        'label'     => 'Opname sesuai',
        'sub'       => 'Terverifikasi baik',
        'value'     => (int)($kpi['sesuai'] ?? 0),
        'url'       => $statusOp === 'SESUAI' ? 'index.php' : 'index.php?status=SESUAI',
        'active'    => $statusOp === 'SESUAI',
        'numCls'    => 'text-emerald-700',
        'accentBar' => 'bg-emerald-600',
        'activeBg'  => 'bg-emerald-50/70',
      ],
      [
        'label'     => 'Belum dicek',
        'sub'       => 'Menunggu opname',
        'value'     => $belumCek,
        'url'       => $statusOp === 'BELUM_DICEK' ? 'index.php' : 'index.php?status=BELUM_DICEK',
        'active'    => $statusOp === 'BELUM_DICEK',
        'numCls'    => 'text-slate-700',
        'accentBar' => 'bg-slate-500',
        'activeBg'  => 'bg-slate-100/80',
      ],
      [
        'label'     => 'Tindak lanjut',
        'sub'       => 'Perbaikan / hilang',
        'value'     => (int)($kpi['tindak_lanjut'] ?? 0),
        'url'       => $tindakLanjut === '1' ? 'index.php' : 'index.php?tindak_lanjut=1',
        'active'    => $tindakLanjut === '1',
        'numCls'    => 'text-amber-700',
        'accentBar' => 'bg-amber-500',
        'activeBg'  => 'bg-amber-50/80',
      ],
    ];
    ?>
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-px bg-slate-200/80 border-t border-slate-200/80">
      <?php foreach ($ledgerItems as $item): ?>
        <a href="<?= e($item['url']) ?>"
           aria-current="<?= $item['active'] ? 'true' : 'false' ?>"
           class="ledger-tile relative group px-4 sm:px-5 py-4 flex flex-col justify-between <?= $item['active'] ? $item['activeBg'] : 'bg-white hover:bg-slate-50' ?>">
          <span class="absolute inset-x-0 bottom-0 h-[3px] transition-opacity <?= $item['accentBar'] ?> <?= $item['active'] ? 'opacity-100' : 'opacity-0 group-hover:opacity-35' ?>"></span>
          <div class="flex items-center justify-between gap-2">
            <span class="text-[12px] font-semibold <?= $item['active'] ? 'text-slate-900' : 'text-slate-600' ?>"><?= e($item['label']) ?></span>
            <?php if ($item['active']): ?>
              <span class="w-1.5 h-1.5 rounded-full shrink-0 <?= $item['accentBar'] ?>"></span>
            <?php endif; ?>
          </div>
          <div class="ledger-num-wrap mt-2 flex items-baseline gap-2">
            <span class="ledger-num text-2xl sm:text-[26px] font-bold leading-none tracking-tight tabular-nums <?= $item['numCls'] ?>"><?= $item['value'] ?></span>
          </div>
          <div class="ledger-collapse mt-1.5">
            <span class="text-[11px] text-slate-400 truncate block"><?= e($item['sub']) ?></span>
          </div>
        </a>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- Area Kerja Utama: Filter + Tabel Aset dalam satu lembar bersih -->
  <section class="bg-white border border-slate-200/90 rounded-2xl shadow-sheet overflow-hidden">

    <!-- Toolbar Pencarian & Filter -->
    <div class="p-4 sm:px-5 sm:py-4 border-b border-slate-200/80 bg-slate-50/50 space-y-3">
      <form method="get" action="index.php" class="flex flex-col lg:flex-row lg:items-end gap-2.5">
        <?php if ($statusKodeFilter !== ''): ?>
          <input type="hidden" name="status_kode" value="<?= e($statusKodeFilter) ?>">
        <?php endif; ?>
        <?php if ($tindakLanjut === '1'): ?>
          <input type="hidden" name="tindak_lanjut" value="1">
        <?php endif; ?>

        <div class="flex-1 min-w-0">
          <label for="f_q" class="block text-[11.5px] font-medium text-slate-600 mb-1">Cari aset</label>
          <div class="relative">
            <svg class="w-4 h-4 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
            <input type="text" id="f_q" name="q" value="<?= e($q) ?>" placeholder="Kode, nama aset, merk, pemakai, catatan"
                   class="w-full h-9 pl-9 pr-9 text-[13px] bg-white border border-slate-200 rounded-lg placeholder:text-slate-400 focus:border-tm-cobalt focus:ring-2 focus:ring-tm-cobalt/15 transition">
            <kbd class="hidden sm:inline-flex items-center justify-center px-1.5 h-5 text-[10px] font-semibold text-slate-400 bg-slate-100 border border-slate-200 rounded absolute right-2.5 top-1/2 -translate-y-1/2 pointer-events-none" title="Tekan / untuk mencari">/</kbd>
          </div>
        </div>

        <div class="grid grid-cols-2 sm:grid-cols-4 lg:flex lg:items-end gap-2.5 shrink-0">
          <div class="lg:w-28">
            <label for="f_ent" class="block text-[11.5px] font-medium text-slate-600 mb-1">Entitas</label>
            <select id="f_ent" name="entitas"
                    class="w-full h-9 px-2.5 text-[12.5px] bg-white border border-slate-200 rounded-lg focus:border-tm-cobalt focus:ring-2 focus:ring-tm-cobalt/15 transition">
              <option value="">Semua</option>
              <?php foreach (['INVE', 'PT', 'CV', 'SN', 'BLM'] as $opt): ?>
                <option value="<?= $opt ?>" <?= $entitas === $opt ? 'selected' : '' ?>><?= $opt ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="lg:w-36">
            <label for="f_lok" class="block text-[11.5px] font-medium text-slate-600 mb-1">Lokasi</label>
            <select id="f_lok" name="lokasi_id"
                    class="w-full h-9 px-2.5 text-[12.5px] bg-white border border-slate-200 rounded-lg focus:border-tm-cobalt focus:ring-2 focus:ring-tm-cobalt/15 transition">
              <option value="">Semua lokasi</option>
              <?php foreach ($lokasiList as $lok): ?>
                <option value="<?= (int)$lok['id'] ?>" <?= $lokasiIdFilter === (string)$lok['id'] ? 'selected' : '' ?>><?= e($lok['kode_lokasi']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="lg:w-40">
            <label for="f_kat" class="block text-[11.5px] font-medium text-slate-600 mb-1">Kategori</label>
            <select id="f_kat" name="kategori_id"
                    class="w-full h-9 px-2.5 text-[12.5px] bg-white border border-slate-200 rounded-lg focus:border-tm-cobalt focus:ring-2 focus:ring-tm-cobalt/15 transition">
              <option value="">Semua kategori</option>
              <?php foreach ($kategoriList as $kat): ?>
                <option value="<?= (int)$kat['id'] ?>" <?= $kategoriIdFilter === (string)$kat['id'] ? 'selected' : '' ?>><?= e($kat['nama_kategori']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="lg:w-40">
            <label for="f_st" class="block text-[11.5px] font-medium text-slate-600 mb-1">Status opname</label>
            <select id="f_st" name="status"
                    class="w-full h-9 px-2.5 text-[12.5px] bg-white border border-slate-200 rounded-lg focus:border-tm-cobalt focus:ring-2 focus:ring-tm-cobalt/15 transition">
              <option value="">Semua status</option>
              <?php foreach (['BELUM_DICEK', 'SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'] as $st): ?>
                <option value="<?= $st ?>" <?= $statusOp === $st ? 'selected' : '' ?>><?= e(status_label($st)) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <button type="submit"
                class="h-9 px-5 rounded-lg bg-tm-navy hover:bg-tm-navy-deep text-white text-xs font-semibold shadow-sm transition shrink-0 whitespace-nowrap">
          Terapkan
        </button>
      </form>

      <?php if ($hasFilter): ?>
        <div class="flex flex-wrap items-center gap-1.5 pt-2.5 border-t border-slate-200/70 text-[11.5px]">
          <span class="text-slate-500 mr-1 font-medium">Filter aktif:</span>
          <?php if ($q !== ''): ?>
            <a href="<?= e($removeFilterUrl('q')) ?>" class="inline-flex items-center gap-1.5 bg-white border border-tm-cobalt/25 text-tm-navy px-2.5 py-0.5 rounded-full font-medium hover:bg-tm-soft transition">
              <span>Cari: &ldquo;<?= e($q) ?>&rdquo;</span><span class="text-slate-400">&times;</span>
            </a>
          <?php endif; ?>
          <?php if ($entitas !== ''): ?>
            <a href="<?= e($removeFilterUrl('entitas')) ?>" class="inline-flex items-center gap-1.5 bg-white border border-tm-cobalt/25 text-tm-navy px-2.5 py-0.5 rounded-full font-medium hover:bg-tm-soft transition">
              <span>Entitas: <?= e($entitas) ?></span><span class="text-slate-400">&times;</span>
            </a>
          <?php endif; ?>
          <?php if ($lokasiIdFilter !== '' && isset($lokasiMap[$lokasiIdFilter])): ?>
            <a href="<?= e($removeFilterUrl('lokasi_id')) ?>" class="inline-flex items-center gap-1.5 bg-white border border-tm-cobalt/25 text-tm-navy px-2.5 py-0.5 rounded-full font-medium hover:bg-tm-soft transition">
              <span>Lokasi: <?= e($lokasiMap[$lokasiIdFilter]) ?></span><span class="text-slate-400">&times;</span>
            </a>
          <?php endif; ?>
          <?php if ($kategoriIdFilter !== '' && isset($kategoriMap[$kategoriIdFilter])): ?>
            <a href="<?= e($removeFilterUrl('kategori_id')) ?>" class="inline-flex items-center gap-1.5 bg-white border border-tm-cobalt/25 text-tm-navy px-2.5 py-0.5 rounded-full font-medium hover:bg-tm-soft transition">
              <span>Kategori: <?= e($kategoriMap[$kategoriIdFilter]) ?></span><span class="text-slate-400">&times;</span>
            </a>
          <?php endif; ?>
          <?php if ($statusOp !== ''): ?>
            <a href="<?= e($removeFilterUrl('status')) ?>" class="inline-flex items-center gap-1.5 bg-white border border-tm-cobalt/25 text-tm-navy px-2.5 py-0.5 rounded-full font-medium hover:bg-tm-soft transition">
              <span>Status: <?= e(status_label($statusOp)) ?></span><span class="text-slate-400">&times;</span>
            </a>
          <?php endif; ?>
          <?php if ($statusKodeFilter !== ''): ?>
            <a href="<?= e($removeFilterUrl('status_kode')) ?>" class="inline-flex items-center gap-1.5 bg-white border border-tm-cobalt/25 text-tm-navy px-2.5 py-0.5 rounded-full font-medium hover:bg-tm-soft transition">
              <span>Kode: <?= $statusKodeFilter === 'BERNOMOR' ? 'Bernomor' : 'Belum bernomor' ?></span><span class="text-slate-400">&times;</span>
            </a>
          <?php endif; ?>
          <?php if ($tindakLanjut === '1'): ?>
            <a href="<?= e($removeFilterUrl('tindak_lanjut')) ?>" class="inline-flex items-center gap-1.5 bg-amber-50 border border-amber-300 text-amber-900 px-2.5 py-0.5 rounded-full font-medium hover:bg-amber-100 transition">
              <span>Perlu tindak lanjut</span><span class="text-amber-600">&times;</span>
            </a>
          <?php endif; ?>
          <a href="index.php" class="text-slate-500 hover:text-rose-600 font-semibold ml-1.5 hover:underline underline-offset-2 transition">Reset semua</a>
        </div>
      <?php endif; ?>
    </div>

    <!-- Bar Info Tabel -->
    <div class="px-4 sm:px-5 py-3 border-b border-slate-100 flex flex-wrap items-center justify-between gap-2.5 text-xs">
      <div class="flex items-center gap-2 text-slate-600">
        <span class="font-bold text-slate-900 text-[13px]">Daftar aset</span>
        <span class="inline-flex items-center px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 font-semibold text-[11px] tabular-nums">
          <?= count($assets) ?><?= $hasFilter ? ' / ' . $totalAset : '' ?>
        </span>
        <span class="hidden md:inline text-slate-400 text-[11.5px]">Centang baris untuk cetak stiker pilihan</span>
      </div>

      <div class="flex items-center gap-3">
        <span class="hidden lg:inline text-[11.5px] text-slate-500">
          Ukuran stiker <strong class="text-slate-700 tabular-nums"><?= (float)$stiker['lebar_mm'] ?>×<?= (float)$stiker['tinggi_mm'] ?> mm</strong>
          (A4 <?= e(strtolower((string)$stiker['orientasi_a4'])) ?>, <?= $stikerPerLembar ?> per lembar)
        </span>
        <button type="button" onclick="printSelected()" id="toolbarPrintBtn"
                class="inline-flex items-center gap-1.5 h-8 px-3 rounded-lg border border-slate-200 bg-white hover:bg-tm-soft hover:border-tm-cobalt/30 hover:text-tm-navy text-slate-600 font-semibold text-[11.5px] transition">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V4h12v5M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v6H6v-6z"/></svg>
          <span>Cetak terpilih (<span id="toolbarSelCount" class="tabular-nums">0</span>)</span>
        </button>
      </div>
    </div>

    <!-- Tabel Data -->
    <div class="overflow-x-auto table-scroll">
      <table class="w-full text-[12.5px] min-w-[980px] border-collapse">
        <thead class="bg-slate-50 text-slate-600 border-b border-slate-200/80 text-left">
          <tr>
            <th class="pl-4 sm:pl-5 pr-2 py-3 w-10">
              <input type="checkbox" id="checkAll" onchange="toggleAll(this)" aria-label="Pilih semua aset"
                     class="w-4 h-4 rounded border-slate-300 text-tm-cobalt focus:ring-tm-cobalt/30 cursor-pointer accent-[#0f52ba]">
            </th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Kode &amp; entitas</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Aset &amp; kategori</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Spesifikasi</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Lokasi &amp; pemakai</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold text-center whitespace-nowrap">Qty (L/C)</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Kondisi</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Status opname</th>
            <th class="pl-3 pr-4 sm:pr-5 py-3 text-[11.5px] font-semibold text-right">Aksi</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php if (!$assets): ?>
            <tr>
              <td colspan="9" class="px-6 py-16 text-center">
                <div class="inline-flex items-center justify-center w-12 h-12 rounded-2xl bg-slate-100 text-slate-400 mb-3">
                  <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="1.6" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35M17 11A6 6 0 115 11a6 6 0 0112 0z"/></svg>
                </div>
                <p class="text-sm font-semibold text-slate-800">Tidak ada aset yang cocok</p>
                <p class="text-xs text-slate-500 mt-1 max-w-sm mx-auto">
                  <?= $hasFilter ? 'Ubah kata kunci pencarian atau hapus filter yang sedang aktif untuk melihat data lainnya.' : 'Belum ada data aset tersimpan. Mulai dengan menambahkan aset pertama.' ?>
                </p>
                <div class="mt-4 flex items-center justify-center gap-2">
                  <?php if ($hasFilter): ?>
                    <a href="index.php" class="inline-flex items-center h-9 px-4 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold transition">
                      Reset filter
                    </a>
                  <?php endif; ?>
                  <?php if ($isAdmin): ?>
                    <a href="<?= e($addUrl) ?>" class="inline-flex items-center h-9 px-4 rounded-lg bg-tm-cobalt hover:bg-tm-cobalt-hover text-white text-xs font-semibold transition">
                      Tambah aset
                    </a>
                  <?php endif; ?>
                </div>
              </td>
            </tr>
          <?php endif; ?>

          <?php foreach ($assets as $a):
            $opData = json_encode([
              'id'              => (int)$a['id'],
              'kode_inventaris' => (string)$a['kode_inventaris'],
              'lokasi_id'       => $a['lokasi_id'] !== null ? (string)$a['lokasi_id'] : '',
              'pemakai'         => (string)($a['pemakai'] ?? ''),
              'qty_lapangan'    => (int)$a['qty_lapangan'],
              'kondisi'         => (string)($a['kondisi'] ?? 'NORMAL'),
              'status_opname'   => (string)$a['status_opname'],
            ], JSON_UNESCAPED_UNICODE);
            $kondisiTxt = trim((string)($a['kondisi'] ?? '')) ?: 'NORMAL';
            $isNormal = strtoupper($kondisiTxt) === 'NORMAL';
            $selisih = (int)$a['selisih'];
            $statusKey = (string)$a['status_opname'];
            $spekParts = array_filter([$a['processor'] ?? '', $a['ram'] ?? '', $a['storage'] ?? '']);
            $spek = implode(', ', $spekParts);
            $merkTipe = trim(($a['merk'] ?? '') . ($a['tipe'] ? ' ' . $a['tipe'] : ''));
          ?>
          <tr class="row-item hover:bg-tm-soft/50 transition-colors align-top">
            <td class="pl-4 sm:pl-5 pr-2 py-3.5">
              <input type="checkbox" class="row-chk w-4 h-4 mt-0.5 rounded border-slate-300 text-tm-cobalt focus:ring-tm-cobalt/30 cursor-pointer accent-[#0f52ba]"
                     value="<?= (int)$a['id'] ?>" aria-label="Pilih <?= e($a['kode_inventaris']) ?>" onchange="updateCount()">
            </td>

            <td class="px-3 py-3.5 whitespace-nowrap">
              <a href="detail.php?id=<?= (int)$a['id'] ?>" class="font-bold text-tm-cobalt hover:text-tm-navy hover:underline underline-offset-2 text-[13px] tabular-nums">
                <?= e($a['kode_inventaris']) ?>
              </a>
              <div class="mt-1.5 flex flex-wrap gap-1 items-center">
                <span class="px-1.5 py-0.5 rounded text-[10.5px] font-semibold <?= $a['status_kode'] === 'BELUM_BERNOMOR' ? 'bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/20' : 'bg-tm-soft text-tm-navy' ?>">
                  <?= e($a['entitas']) ?>
                </span>
                <?php if ((int)$a['jml_subunit'] > 0):
                  $jmlSub = (int)$a['jml_subunit']; ?>
                  <span class="px-1.5 py-0.5 rounded text-[10.5px] font-medium bg-slate-100 text-slate-600 tabular-nums">
                    A–<?= e(unit_suffix($jmlSub)) ?> · <?= $jmlSub + 1 ?> titik
                  </span>
                <?php endif; ?>
              </div>
            </td>

            <td class="px-3 py-3.5 max-w-[260px]">
              <div class="font-semibold text-slate-900 leading-snug"><?= e($a['nama_aset']) ?></div>
              <?php if ($merkTipe !== ''): ?>
                <div class="text-slate-600 text-[12px] mt-0.5"><?= e($merkTipe) ?></div>
              <?php endif; ?>
              <div class="text-[11px] text-slate-400 mt-1">
                <?= e($a['nama_kategori'] ?: 'Tanpa kategori') ?><?php if ($a['tanggal_beli']): ?>, beli <?= e($a['tanggal_beli']) ?><?php endif; ?>
              </div>
            </td>

            <td class="px-3 py-3.5 max-w-[210px] text-slate-600">
              <div class="leading-snug text-[12px]"><?= e($spek ?: '-') ?></div>
              <?php if ((float)($a['harga'] ?? 0) > 1): ?>
                <div class="text-[11px] text-slate-500 mt-1 tabular-nums font-medium"><?= e(rupiah($a['harga'])) ?></div>
              <?php endif; ?>
            </td>

            <td class="px-3 py-3.5">
              <div class="font-semibold text-slate-800" title="<?= e($a['nama_lokasi'] ?: '') ?>"><?= e($a['kode_lokasi'] ?: '-') ?></div>
              <div class="text-slate-500 text-[12px] mt-0.5"><?= e($a['pemakai'] ?: '-') ?></div>
            </td>

            <td class="px-3 py-3.5 text-center whitespace-nowrap tabular-nums">
              <div class="inline-flex items-baseline gap-0.5">
                <span class="font-bold text-slate-900"><?= (int)$a['qty_lapangan'] ?></span>
                <span class="text-slate-300">/</span>
                <span class="text-slate-500"><?= (int)$a['qty_catatan'] ?></span>
              </div>
              <?php if ($selisih !== 0): ?>
                <div class="mt-1">
                  <span class="inline-block px-1.5 py-0.5 rounded text-[10.5px] font-semibold bg-rose-50 text-rose-700 ring-1 ring-inset ring-rose-600/20">
                    <?= $selisih > 0 ? '+' . $selisih : $selisih ?>
                  </span>
                </div>
              <?php endif; ?>
            </td>

            <td class="px-3 py-3.5">
              <span class="inline-flex items-center gap-1.5 font-medium text-[12px] <?= $isNormal ? 'text-emerald-700' : 'text-amber-700' ?>">
                <span class="w-1.5 h-1.5 rounded-full shrink-0 <?= $isNormal ? 'bg-emerald-500' : 'bg-amber-500' ?>"></span>
                <span><?= e($kondisiTxt) ?></span>
              </span>
              <?php if (!empty($a['catatan_it'])): ?>
                <div class="text-[11px] text-slate-400 max-w-[180px] truncate mt-1" title="<?= e($a['catatan_it']) ?>">
                  <?= e($a['catatan_it']) ?>
                </div>
              <?php endif; ?>
            </td>

            <td class="px-3 py-3.5 whitespace-nowrap">
              <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold <?= status_pill_class($statusKey) ?>">
                <span class="w-1.5 h-1.5 rounded-full shrink-0 <?= status_dot_class($statusKey) ?>"></span>
                <?= e(status_label($statusKey)) ?>
              </span>
              <?php if ($a['tanggal_opname_terakhir']): ?>
                <div class="text-[11px] text-slate-400 mt-1 pl-1 tabular-nums"><?= e(substr((string)$a['tanggal_opname_terakhir'], 0, 10)) ?></div>
              <?php endif; ?>
            </td>

            <td class="pl-3 pr-4 sm:pr-5 py-3.5 text-right whitespace-nowrap">
              <div class="inline-flex items-center gap-1">
                <button type="button" data-op="<?= e($opData) ?>" onclick="openOpnameModal(this)"
                        class="h-7 px-2.5 rounded-md bg-emerald-50 hover:bg-emerald-600 text-emerald-700 hover:text-white border border-emerald-200/80 hover:border-emerald-600 text-[11.5px] font-semibold transition">
                  Cek
                </button>
                <a href="form_aset.php?id=<?= (int)$a['id'] ?>" title="<?= $isAdmin ? 'Edit data lengkap' : 'Edit data umum' ?>"
                   class="inline-flex items-center h-7 px-2.5 rounded-md bg-white hover:bg-tm-soft text-slate-700 hover:text-tm-navy border border-slate-200 hover:border-tm-cobalt/30 text-[11.5px] font-medium transition">
                  <?= $isAdmin ? 'Edit' : 'Umum' ?>
                </a>
                <a href="cetak_stiker.php?ids=<?= (int)$a['id'] ?>" target="_blank" title="Cetak stiker QR aset ini"
                   class="inline-flex items-center h-7 px-2 rounded-md bg-white hover:bg-tm-navy text-tm-navy hover:text-white border border-slate-200 hover:border-tm-navy text-[11.5px] font-semibold transition">
                  QR
                </a>
                <?php if ($isAdmin): ?>
                <form method="post" action="index.php" class="inline" data-kode="<?= e($a['kode_inventaris']) ?>" onsubmit="return confirm('Hapus aset ' + this.dataset.kode + ' beserta sub-unit dan riwayatnya?')">
                  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
                  <input type="hidden" name="filter_qs" value="<?= e($filterQs) ?>">
                  <button type="submit" title="Hapus aset" aria-label="Hapus <?= e($a['kode_inventaris']) ?>"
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

<footer class="max-w-[1380px] w-full mx-auto px-4 sm:px-6 lg:px-8 pb-7 pt-2 text-[11.5px] text-slate-500 flex flex-wrap justify-between gap-2">
  <span>&copy; <?= date('Y') ?> <?= e($company) ?>, <?= e($stiker['subjudul']) ?></span>
  <span class="tabular-nums">Total terdaftar: <?= $totalAset ?> aset</span>
</footer>

<!-- Floating Bar saat ada checkbox terpilih -->
<div id="floatingBar" class="hidden fixed bottom-5 left-1/2 -translate-x-1/2 z-40 bg-tm-navy text-white rounded-xl shadow-bar border border-white/10 px-4 py-2.5 flex items-center gap-3 text-xs">
  <span class="font-medium whitespace-nowrap">
    <strong id="floatingCount" class="text-white font-bold tabular-nums">0</strong> aset dipilih
  </span>
  <div class="h-4 w-px bg-white/20"></div>
  <button type="button" onclick="clearSelection()" class="text-blue-100 hover:text-white font-medium px-2 py-1 rounded-md hover:bg-white/10 transition">
    Batal
  </button>
  <button type="button" onclick="printSelected()" class="bg-white hover:bg-blue-50 text-tm-navy font-bold px-3.5 py-1.5 rounded-lg transition whitespace-nowrap">
    Cetak stiker A4
  </button>
</div>

<!-- Modal Quick Stok Opname -->
<div id="opnameModal" role="dialog" aria-modal="true" aria-labelledby="opModalTitle"
     class="hidden fixed inset-0 bg-slate-900/45 backdrop-blur-[2px] z-50 flex items-center justify-center p-4"
     onclick="if (event.target === this) closeModal('opnameModal')">
  <form method="post" action="index.php" class="modal-panel bg-white rounded-2xl shadow-2xl w-full max-w-lg overflow-hidden border border-slate-200">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="opname">
    <input type="hidden" name="id" id="op_id">
    <input type="hidden" name="filter_qs" value="<?= e($filterQs) ?>">

    <div class="px-5 py-4 bg-tm-navy text-white flex justify-between items-center">
      <div>
        <h2 id="opModalTitle" class="font-bold text-[15px] leading-tight">Catat hasil stok opname</h2>
        <p class="text-xs text-blue-200 font-semibold mt-0.5 tabular-nums" id="op_kode"></p>
      </div>
      <button type="button" onclick="closeModal('opnameModal')" aria-label="Tutup dialog"
              class="w-8 h-8 rounded-lg text-blue-100 hover:text-white hover:bg-white/10 flex items-center justify-center text-xl leading-none transition">&times;</button>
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
              <input type="radio" name="status_hasil" value="<?= $val ?>" class="sr-only peer">
              <div class="border border-slate-200 bg-slate-50 rounded-lg py-2 px-2 text-center font-semibold text-xs text-slate-600 hover:bg-slate-100 peer-focus-visible:ring-2 peer-focus-visible:ring-tm-cobalt/40 transition <?= $cls ?>">
                <?= e($lbl) ?>
              </div>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label for="op_periode" class="font-medium text-slate-600">Periode</label>
          <input id="op_periode" name="periode" value="<?= e($defaultPeriode) ?>" required
                 class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label for="op_tanggal" class="font-medium text-slate-600">Tanggal &amp; jam cek</label>
          <input id="op_tanggal" type="datetime-local" name="tanggal_opname" value="<?= date('Y-m-d\TH:i') ?>" required
                 class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label for="op_petugas" class="font-medium text-slate-600">Petugas</label>
          <input id="op_petugas" name="petugas" value="<?= e($defaultPetugas) ?>" required <?= $isAdmin ? '' : 'readonly' ?>
                 class="w-full h-9 mt-1 border border-slate-200 <?= $isAdmin ? 'bg-slate-50 focus:bg-white' : 'bg-slate-100 text-slate-500 cursor-not-allowed' ?> rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label for="op_lokasi_id" class="font-medium text-slate-600">Lokasi aktual</label>
          <select name="lokasi_id" id="op_lokasi_id"
                  class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
            <option value="">Tidak ditentukan</option>
            <?php foreach ($lokasiList as $lok): ?>
              <option value="<?= (int)$lok['id'] ?>"><?= e($lok['kode_lokasi']) ?> - <?= e($lok['nama_lokasi']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <label for="op_pemakai" class="font-medium text-slate-600">Pemakai aktual</label>
          <input name="pemakai_aktual" id="op_pemakai"
                 class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div>
          <label for="op_qty" class="font-medium text-slate-600">Qty fisik</label>
          <input type="number" min="0" name="qty_fisik" id="op_qty"
                 class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition tabular-nums">
        </div>
        <div class="sm:col-span-2">
          <label for="op_kondisi" class="font-medium text-slate-600">Kondisi aktual</label>
          <input name="kondisi_aktual" id="op_kondisi" list="dl_kondisi"
                 class="w-full h-9 mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div class="sm:col-span-2">
          <label for="op_catatan" class="font-medium text-slate-600">Catatan temuan</label>
          <textarea name="catatan" id="op_catatan" rows="2" placeholder="Opsional, misalnya: unit normal dan charger lengkap"
                    class="w-full mt-1 border border-slate-200 bg-slate-50 focus:bg-white rounded-lg px-3 py-2 focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition"></textarea>
        </div>
      </div>
    </div>

    <div class="px-5 py-3.5 border-t border-slate-100 flex justify-end gap-2 bg-slate-50">
      <button type="button" onclick="closeModal('opnameModal')" class="h-9 px-4 text-xs font-semibold text-slate-600 hover:bg-slate-200/70 bg-white border border-slate-200 rounded-lg transition">Batal</button>
      <button type="submit" class="h-9 px-5 text-xs bg-emerald-600 hover:bg-emerald-700 text-white font-semibold rounded-lg shadow-sm transition">Simpan opname</button>
    </div>
  </form>
</div>

<?php if ($isAdmin): ?>
<!-- Modal Import CSV -->
<div id="importModal" role="dialog" aria-modal="true" aria-labelledby="impModalTitle"
     class="hidden fixed inset-0 bg-slate-900/45 backdrop-blur-[2px] z-50 flex items-center justify-center p-4"
     onclick="if (event.target === this) closeModal('importModal')">
  <form method="post" action="import_csv.php" enctype="multipart/form-data" class="modal-panel bg-white rounded-2xl shadow-2xl w-full max-w-md overflow-hidden border border-slate-200">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <div class="px-5 py-4 bg-tm-navy text-white flex justify-between items-center">
      <div>
        <h2 id="impModalTitle" class="font-bold text-[15px] leading-tight">Import data CSV</h2>
        <p class="text-xs text-blue-200 mt-0.5">Pembaruan otomatis berdasarkan kode inventaris</p>
      </div>
      <button type="button" onclick="closeModal('importModal')" aria-label="Tutup dialog"
              class="w-8 h-8 rounded-lg text-blue-100 hover:text-white hover:bg-white/10 flex items-center justify-center text-xl leading-none transition">&times;</button>
    </div>
    <div class="p-5 text-[12.5px] space-y-3">
      <p class="text-slate-600 leading-relaxed">Pilih file CSV (pemisah koma atau titik koma) dengan susunan kolom sama seperti hasil <strong>Export CSV</strong>.</p>
      <input type="file" name="csv_file" accept=".csv,text/csv" required
             class="w-full border border-dashed border-slate-300 hover:border-tm-cobalt bg-slate-50 rounded-xl p-3.5 text-xs file:mr-3 file:py-1.5 file:px-3 file:rounded-lg file:border-0 file:bg-tm-soft file:text-tm-navy file:font-semibold file:cursor-pointer transition">
    </div>
    <div class="px-5 py-3.5 border-t border-slate-100 flex justify-end gap-2 bg-slate-50">
      <button type="button" onclick="closeModal('importModal')" class="h-9 px-4 text-xs font-semibold text-slate-600 hover:bg-slate-200/70 bg-white border border-slate-200 rounded-lg transition">Batal</button>
      <button type="submit" class="h-9 px-5 text-xs bg-tm-cobalt hover:bg-tm-cobalt-hover text-white font-semibold rounded-lg shadow-sm transition">Upload &amp; proses</button>
    </div>
  </form>
</div>
<?php endif; ?>

<datalist id="dl_kondisi">
  <?php foreach ($kondisiList as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?>
</datalist>

<script>
const validHasil = ['SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'];

function openOpnameModal(btn) {
  const data = JSON.parse(btn.dataset.op);
  document.getElementById('op_id').value = data.id;
  document.getElementById('op_kode').textContent = data.kode_inventaris;

  const targetStatus = validHasil.includes(data.status_opname) ? data.status_opname : 'SESUAI';
  document.querySelectorAll('#opnameModal input[name="status_hasil"]').forEach(r => {
    r.checked = (r.value === targetStatus);
  });

  document.getElementById('op_lokasi_id').value = data.lokasi_id || '';
  document.getElementById('op_pemakai').value = data.pemakai || '';
  document.getElementById('op_qty').value = data.qty_lapangan ?? 1;
  document.getElementById('op_kondisi').value = data.kondisi || 'NORMAL';
  document.getElementById('op_catatan').value = '';

  const modal = document.getElementById('opnameModal');
  modal.classList.remove('hidden');
  modal.classList.add('modal-open');
}

function openImportModal() {
  const modal = document.getElementById('importModal');
  modal.classList.remove('hidden');
  modal.classList.add('modal-open');
}

function closeModal(id) {
  const modal = document.getElementById(id);
  modal.classList.add('hidden');
  modal.classList.remove('modal-open');
}

document.addEventListener('keydown', e => {
  if (e.key === 'Escape') {
    closeModal('opnameModal');
    closeModal('importModal');
    return;
  }
  const tag = (e.target.tagName || '').toLowerCase();
  if (e.key === '/' && tag !== 'input' && tag !== 'textarea' && tag !== 'select' && !e.ctrlKey && !e.metaKey) {
    e.preventDefault();
    const search = document.getElementById('f_q');
    if (search) search.focus();
  }
});

function toggleAll(master) {
  document.querySelectorAll('.row-chk').forEach(c => { c.checked = master.checked; });
  updateCount();
}

function clearSelection() {
  document.querySelectorAll('.row-chk').forEach(c => { c.checked = false; });
  const master = document.getElementById('checkAll');
  if (master) master.checked = false;
  updateCount();
}

function updateCount() {
  const chks = document.querySelectorAll('.row-chk');
  let count = 0;
  chks.forEach(c => {
    const row = c.closest('.row-item');
    if (row) row.classList.toggle('is-selected', c.checked);
    if (c.checked) count++;
  });

  document.getElementById('toolbarSelCount').textContent = count;
  document.getElementById('floatingCount').textContent = count;
  document.getElementById('floatingBar').classList.toggle('hidden', count === 0);

  const printBtn = document.getElementById('toolbarPrintBtn');
  if (printBtn) {
    printBtn.classList.toggle('border-tm-cobalt', count > 0);
    printBtn.classList.toggle('bg-tm-soft', count > 0);
    printBtn.classList.toggle('text-tm-navy', count > 0);
  }

  const master = document.getElementById('checkAll');
  if (master) master.checked = chks.length > 0 && count === chks.length;
}

function printSelected() {
  const ids = [...document.querySelectorAll('.row-chk:checked')].map(c => c.value);
  if (!ids.length) return alert('Centang minimal satu aset terlebih dahulu.');
  window.open('cetak_stiker.php?ids=' + ids.join(','), '_blank');
}

// Smooth floating state saat halaman di-scroll (pakai hysteresis agar tidak jitter)
(() => {
  const ledger = document.getElementById('summaryLedger');
  if (!ledger) return;
  let floating = false;
  let ticking = false;

  const updateFloating = () => {
    ticking = false;
    const y = window.scrollY || window.pageYOffset || 0;
    const next = floating ? y > 16 : y > 56;
    if (next !== floating) {
      floating = next;
      ledger.classList.toggle('is-floating', floating);
    }
  };

  window.addEventListener('scroll', () => {
    if (!ticking) {
      ticking = true;
      window.requestAnimationFrame(updateFloating);
    }
  }, { passive: true });
  updateFloating();
})();
</script>
</body>
</html>