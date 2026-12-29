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
$lastPetugas = (string)($loggedUser['nama_lengkap'] ?? ($_SESSION['last_petugas'] ?? 'IT Staff'));
$bulanIndo = ['', 'JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'];
$defaultPeriode = $bulanIndo[(int)date('n')] . ' ' . date('Y');
$validHasil = ['SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'];

// Handle POST: Simpan hasil cek / update status
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $asetId = (int)($_POST['aset_id'] ?? 0);
    $periode = trim((string)($_POST['periode'] ?? '')) ?: $defaultPeriode;
    $petugas = $isAdmin
        ? (trim((string)($_POST['petugas'] ?? '')) ?: $lastPetugas)
        : (string)($loggedUser['nama_lengkap'] ?? $loggedUser['username'] ?? $lastPetugas);
    $_SESSION['last_petugas'] = $petugas;

    $statusHasil = (string)($_POST['status_hasil'] ?? 'SESUAI');
    if (!in_array($statusHasil, $validHasil, true)) {
        $statusHasil = 'SESUAI';
    }

    $lokasiRaw = trim((string)($_POST['lokasi_id'] ?? ''));
    $lokasiId = (ctype_digit($lokasiRaw) && (int)$lokasiRaw > 0) ? (int)$lokasiRaw : null;
    $pemakaiAktual = trim((string)($_POST['pemakai_aktual'] ?? '')) ?: null;
    $qtyFisik = max(0, (int)($_POST['qty_fisik'] ?? 1));
    $kondisiAktual = trim((string)($_POST['kondisi_aktual'] ?? '')) ?: 'NORMAL';
    $catatanTemuan = trim((string)($_POST['catatan'] ?? '')) ?: null;
    $tglOpname = date('Y-m-d H:i:s');

    $updateMasterNotes = $isAdmin && isset($_POST['update_master_notes']);
    $catatanIt = trim((string)($_POST['catatan_it'] ?? '')) ?: null;
    $keputusan = trim((string)($_POST['keputusan'] ?? '')) ?: null;

    $asetRow = ba_asset_with_lokasi($pdo, $asetId);

    if (!$asetRow) {
        flash_set('error', 'Aset tidak ditemukan.');
        header('Location: opname.php');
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
            $pemakaiAktual, $qtyFisik, $kondisiAktual, $statusHasil, $catatanTemuan,
        ]);

        if ($updateMasterNotes) {
            $upd = $pdo->prepare(
                'UPDATE aset_inventaris
                 SET lokasi_id = ?, pemakai = ?, qty_lapangan = ?, kondisi = ?,
                     status_opname = ?, tanggal_opname_terakhir = ?, catatan_it = ?, keputusan = ?
                 WHERE id = ?'
            );
            $upd->execute([
                $lokasiId, $pemakaiAktual, $qtyFisik, $kondisiAktual,
                $statusHasil, $tglOpname, $catatanIt, $keputusan, $asetId,
            ]);
        } else {
            $upd = $pdo->prepare(
                'UPDATE aset_inventaris
                 SET lokasi_id = ?, pemakai = ?, qty_lapangan = ?, kondisi = ?,
                     status_opname = ?, tanggal_opname_terakhir = ?
                 WHERE id = ?'
            );
            $upd->execute([
                $lokasiId, $pemakaiAktual, $qtyFisik, $kondisiAktual,
                $statusHasil, $tglOpname, $asetId,
            ]);
        }

        $pdo->commit();
        $msg = 'Status ' . $asetRow['kode_inventaris'] . ' diperbarui ke ' . status_label($statusHasil) . '.';
        if ($oldLokasiId !== $lokasiId) {
            $after = ba_asset_with_lokasi($pdo, $asetId) ?: $asetRow;
            $ba = ba_create_from_asset($pdo, 'PINDAH', $after, [
                'lokasi_lama' => (string)($asetRow['kode_lokasi'] ?? '-'),
                'lokasi_baru' => (string)($after['kode_lokasi'] ?? '-'),
                'keterangan'  => $catatanTemuan ?: '',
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

    header('Location: opname.php?kode=' . rawurlencode((string)$asetRow['kode_inventaris']));
    exit;
}

$kodeParam = trim((string)($_GET['kode'] ?? ''));
$idParam = (int)($_GET['id'] ?? 0);
$a = null;

$baseSql = 'SELECT a.*, k.nama_kategori, l.kode_lokasi, l.nama_lokasi
            FROM aset_inventaris a
            LEFT JOIN kategori_aset k ON k.id = a.kategori_id
            LEFT JOIN lokasi_cabang l ON l.id = a.lokasi_id';

if ($kodeParam !== '') {
    $stmt = $pdo->prepare($baseSql . ' WHERE a.kode_inventaris = ?');
    $stmt->execute([$kodeParam]);
    $a = $stmt->fetch() ?: null;
} elseif ($idParam > 0) {
    $stmt = $pdo->prepare($baseSql . ' WHERE a.id = ?');
    $stmt->execute([$idParam]);
    $a = $stmt->fetch() ?: null;
}

$subunits = [];
$logs = [];
if ($a) {
    $sStmt = $pdo->prepare('SELECT * FROM aset_detail_unit WHERE aset_id = ? ORDER BY id ASC');
    $sStmt->execute([$a['id']]);
    $subunits = $sStmt->fetchAll();

    $lStmt = $pdo->prepare('SELECT * FROM riwayat_opname WHERE aset_id = ? ORDER BY tanggal_opname DESC, id DESC LIMIT 5');
    $lStmt->execute([$a['id']]);
    $logs = $lStmt->fetchAll();
}

$lokasiList = $pdo->query('SELECT id, kode_lokasi, nama_lokasi FROM lokasi_cabang ORDER BY kode_lokasi ASC')->fetchAll();
$kondisiList = ['NORMAL', 'BATERAI DROP', 'DROP', 'ADAPTOR RUSAK', 'LCD RUSAK', 'HEAD WARNA RUSAK', 'MESIN PENCACAH RUSAK'];
$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$flash = flash_get();
$recentBa = ba_pop_recent();
$csrf = csrf_token();
$inputCls = 'w-full mt-1 px-3 py-2.5 text-[13px] bg-slate-50 focus:bg-white border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition';
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= $a ? 'Cek ' . e($a['kode_inventaris']) : 'Cek aset' ?> — <?= e($company) ?></title>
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
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-lg mx-auto px-4 h-16 flex items-center justify-between gap-2">
    <div class="flex items-center gap-2.5 min-w-0">
      <a href="index.php" title="Kembali ke daftar aset" aria-label="Kembali ke daftar aset"
         class="group inline-flex items-center justify-center h-9 w-9 rounded-lg bg-slate-50 hover:bg-tm-soft text-slate-600 hover:text-tm-navy border border-slate-200 hover:border-tm-cobalt/30 transition shrink-0">
        <svg class="w-4 h-4 transition-transform duration-200 group-hover:-translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
      </a>
      <div class="h-6 w-px bg-slate-200 shrink-0"></div>
      <a href="index.php" class="flex items-center gap-2 min-w-0">
        <img src="assets/tm_logo.png" alt="<?= e($company) ?>" data-company="<?= e($company) ?>" class="h-7 w-auto object-contain shrink-0"
             onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'text-xs font-extrabold text-tm-navy tracking-tight whitespace-nowrap',textContent:this.dataset.company}))">
        <div class="truncate">
          <h1 class="font-bold text-[13.5px] text-slate-900 leading-tight truncate">Cek opname IT</h1>
          <p class="text-[11px] text-slate-500 truncate"><?= e($loggedUser['nama_lengkap'] ?? $company) ?></p>
        </div>
      </a>
    </div>

    <div class="flex items-center gap-1.5 shrink-0">
      <form method="post" action="logout.php" class="inline">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <button type="submit" title="Keluar" aria-label="Keluar" class="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
        </button>
      </form>
    </div>
  </div>
</header>

<main class="max-w-lg w-full mx-auto px-4 py-5 space-y-4 flex-1">
  <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
    <a href="index.php" class="hover:text-tm-navy font-medium transition">Daftar aset</a>
    <?php if ($a): ?>
      <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
      <a href="detail.php?id=<?= (int)$a['id'] ?>" class="hover:text-tm-navy font-medium tabular-nums transition"><?= e($a['kode_inventaris']) ?></a>
    <?php endif; ?>
    <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
    <span class="text-slate-800 font-semibold" aria-current="page">Cek opname</span>
  </nav>
  <?php if ($flash): ?>
    <div id="flashAlert" role="status" class="flex items-center justify-between gap-2 px-4 py-3 rounded-xl border text-[13px] font-medium shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <span><?= e($flash['msg']) ?></span>
      <button type="button" onclick="document.getElementById('flashAlert')?.remove()" aria-label="Tutup notifikasi" class="opacity-60 hover:opacity-100 w-7 h-7 rounded-lg hover:bg-black/5 flex items-center justify-center text-base leading-none">&times;</button>
    </div>
  <?php endif; ?>
  <?= ba_render_recent_banner($recentBa) ?>

  <?php if (!$a): ?>
    <section class="bg-white border border-slate-200/90 rounded-2xl p-5 space-y-3.5 shadow-sheet">
      <?php if ($kodeParam !== '' || $idParam > 0): ?>
        <div role="alert" class="p-3 rounded-lg bg-rose-50 border border-rose-200 text-rose-800 text-xs">
          Aset dengan kode <strong><?= e($kodeParam ?: (string)$idParam) ?></strong> tidak ditemukan.
        </div>
      <?php endif; ?>
      <form method="get" action="opname.php" class="space-y-3 text-xs">
        <div>
          <label for="kode" class="font-bold text-slate-900 block text-sm">Cari kode inventaris</label>
          <p class="text-[11.5px] text-slate-500 mt-0.5">Scan ulang QR stiker atau ketik kode aset secara manual.</p>
        </div>
        <input type="text" name="kode" id="kode" value="<?= e($kodeParam) ?>" required placeholder="Contoh: INVE-063"
               class="w-full bg-slate-50 focus:bg-white border border-slate-300 rounded-lg px-3.5 py-3 text-sm font-semibold focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        <button type="submit" class="w-full bg-tm-navy hover:bg-tm-navy-deep text-white font-semibold py-2.5 rounded-lg text-sm shadow-sm transition">
          Buka data aset
        </button>
      </form>
    </section>
  <?php else:
    $spek = implode(', ', array_filter([$a['processor'] ?? '', $a['ram'] ?? '', $a['storage'] ?? '']));
    $selectedHasil = in_array((string)$a['status_opname'], $validHasil, true) ? (string)$a['status_opname'] : 'SESUAI';
    $selisih = (int)$a['selisih'];
    $kondisiTxt = trim((string)($a['kondisi'] ?? '')) ?: 'NORMAL';
    $isNormal = strtoupper($kondisiTxt) === 'NORMAL';
  ?>
    <!-- Kartu Info Aset -->
    <section class="bg-white border border-slate-200/90 rounded-2xl overflow-hidden shadow-sheet">
      <div class="bg-tm-navy px-4 sm:px-5 py-4 text-white flex items-start justify-between gap-2">
        <div class="space-y-0.5">
          <div class="text-[11px] font-medium text-blue-200"><?= e($a['entitas']) ?>, <?= e($a['nama_kategori'] ?: 'Tanpa kategori') ?></div>
          <h2 class="text-xl font-bold tracking-tight tabular-nums"><?= e($a['kode_inventaris']) ?></h2>
          <p class="text-[13px] font-semibold text-white"><?= e($a['nama_aset']) ?></p>
          <p class="text-xs text-blue-100/85"><?= e(trim(($a['merk'] ?? '') . ($a['tipe'] ? ' ' . $a['tipe'] : '')) ?: '-') ?></p>
        </div>
        <span class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[11px] font-semibold bg-white text-slate-800 shadow-sm">
          <span class="w-1.5 h-1.5 rounded-full <?= status_dot_class((string)$a['status_opname']) ?>"></span>
          <?= e(status_label((string)$a['status_opname'])) ?>
        </span>
      </div>

      <div class="p-4 sm:p-5 space-y-3.5">
        <div class="grid grid-cols-2 gap-3 text-xs">
          <div class="col-span-2">
            <span class="text-[11px] text-slate-400 block">Spesifikasi</span>
            <span class="font-medium text-slate-800"><?= e($spek ?: '-') ?></span>
          </div>
          <div>
            <span class="text-[11px] text-slate-400 block">Lokasi sekarang</span>
            <strong class="text-slate-900"><?= e($a['kode_lokasi'] ?: '-') ?></strong>
          </div>
          <div>
            <span class="text-[11px] text-slate-400 block">Pemakai</span>
            <strong class="text-slate-900"><?= e($a['pemakai'] ?: '-') ?></strong>
          </div>
          <div>
            <span class="text-[11px] text-slate-400 block">Qty (L / C / Sel)</span>
            <strong class="text-slate-900 tabular-nums">
              <?= (int)$a['qty_lapangan'] ?> / <?= (int)$a['qty_catatan'] ?> /
              <span class="<?= $selisih === 0 ? 'text-emerald-700' : 'text-rose-600' ?>"><?= $selisih > 0 ? '+' . $selisih : $selisih ?></span>
            </strong>
          </div>
          <div>
            <span class="text-[11px] text-slate-400 block">Kondisi</span>
            <strong class="inline-flex items-center gap-1.5 <?= $isNormal ? 'text-emerald-700' : 'text-amber-700' ?>">
              <span class="w-1.5 h-1.5 rounded-full <?= $isNormal ? 'bg-emerald-500' : 'bg-amber-500' ?>"></span>
              <?= e($kondisiTxt) ?>
            </strong>
          </div>
          <?php if (!empty($a['catatan_it'])): ?>
            <div class="col-span-2 bg-slate-50 border border-slate-200/70 rounded-lg px-3 py-2">
              <span class="text-[10.5px] text-slate-400 block">Catatan IT</span>
              <p class="text-slate-700 whitespace-pre-line mt-0.5"><?= e($a['catatan_it']) ?></p>
            </div>
          <?php endif; ?>
          <?php if (!empty($a['keputusan'])): ?>
            <div class="col-span-2 bg-slate-50 border border-slate-200/70 rounded-lg px-3 py-2">
              <span class="text-[10.5px] text-slate-400 block">Keputusan</span>
              <p class="text-slate-700 whitespace-pre-line mt-0.5"><?= e($a['keputusan']) ?></p>
            </div>
          <?php endif; ?>
          <div class="col-span-2 text-[11px] text-slate-400">
            Cek terakhir: <strong class="text-slate-600 tabular-nums"><?= e($a['tanggal_opname_terakhir'] ?: 'Belum pernah dicek') ?></strong>
          </div>
        </div>

        <div class="grid grid-cols-2 gap-2 pt-3 border-t border-slate-100">
          <a href="form_aset.php?id=<?= (int)$a['id'] ?>"
             class="text-center bg-tm-soft hover:bg-[#dfe9f8] text-tm-navy border border-tm-cobalt/20 text-xs font-semibold py-2.5 rounded-lg transition">
            <?= $isAdmin ? 'Edit data lengkap' : 'Edit data umum' ?>
          </a>
          <a href="detail.php?id=<?= (int)$a['id'] ?>"
             class="text-center bg-white hover:bg-slate-50 border border-slate-200 text-slate-700 text-xs font-semibold py-2.5 rounded-lg transition">
            Detail (<?= count($subunits) ?> titik)
          </a>
        </div>
      </div>
    </section>

    <!-- Form Update Status & Hasil Cek -->
    <form method="post" action="opname.php" class="bg-white border border-slate-200/90 rounded-2xl p-4 sm:p-5 space-y-4 shadow-sheet text-xs">
      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
      <input type="hidden" name="aset_id" value="<?= (int)$a['id'] ?>">

      <h3 class="text-[13.5px] font-bold text-slate-900 border-b border-slate-100 pb-2.5">Update status &amp; simpan hasil cek</h3>

      <div>
        <span class="font-medium text-slate-600 block mb-2">Hasil verifikasi</span>
        <div class="grid grid-cols-2 gap-2">
          <?php
          $opOptions = [
              'SESUAI'          => ['Sesuai', 'peer-checked:bg-emerald-600 peer-checked:text-white peer-checked:border-emerald-600'],
              'PERLU_PERBAIKAN' => ['Perlu perbaikan', 'peer-checked:bg-amber-500 peer-checked:text-white peer-checked:border-amber-500'],
              'HILANG'          => ['Hilang', 'peer-checked:bg-rose-600 peer-checked:text-white peer-checked:border-rose-600'],
              'DIHAPUSKAN'      => ['Dihapuskan', 'peer-checked:bg-slate-700 peer-checked:text-white peer-checked:border-slate-700'],
          ];
          foreach ($opOptions as $opt => [$lbl, $cls]): ?>
            <label class="cursor-pointer">
              <input type="radio" name="status_hasil" value="<?= $opt ?>" class="sr-only peer" <?= $selectedHasil === $opt ? 'checked' : '' ?>>
              <div class="border border-slate-200 bg-slate-50 rounded-lg py-2.5 px-2 text-center font-semibold text-xs text-slate-600 peer-focus-visible:ring-2 peer-focus-visible:ring-tm-cobalt/40 transition <?= $cls ?>">
                <?= e($lbl) ?>
              </div>
            </label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="grid grid-cols-2 gap-3">
        <div>
          <label for="periode" class="font-medium text-slate-600">Periode</label>
          <input type="text" name="periode" id="periode" value="<?= e($defaultPeriode) ?>" required class="<?= $inputCls ?>">
        </div>
        <div>
          <label for="petugas" class="font-medium text-slate-600">Petugas</label>
          <input type="text" name="petugas" id="petugas" value="<?= e($lastPetugas) ?>" required <?= $isAdmin ? '' : 'readonly' ?> class="w-full mt-1 px-3 py-2.5 text-[13px] <?= $isAdmin ? 'bg-slate-50 focus:bg-white' : 'bg-slate-100 text-slate-500 cursor-not-allowed' ?> border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
      </div>

      <div>
        <label for="lokasi_id" class="font-medium text-slate-600">Lokasi aktual</label>
        <select name="lokasi_id" id="lokasi_id" class="<?= $inputCls ?>">
          <option value="">Tidak ditentukan</option>
          <?php foreach ($lokasiList as $lok): ?>
            <option value="<?= (int)$lok['id'] ?>" <?= (string)$a['lokasi_id'] === (string)$lok['id'] ? 'selected' : '' ?>>
              <?= e($lok['kode_lokasi']) ?> - <?= e($lok['nama_lokasi']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="grid grid-cols-3 gap-3">
        <div class="col-span-2">
          <label for="pemakai_aktual" class="font-medium text-slate-600">Pemakai aktual</label>
          <input type="text" name="pemakai_aktual" id="pemakai_aktual" value="<?= e($a['pemakai']) ?>" class="<?= $inputCls ?>">
        </div>
        <div>
          <label for="qty_fisik" class="font-medium text-slate-600">Qty fisik</label>
          <input type="number" min="0" name="qty_fisik" id="qty_fisik" value="<?= (int)$a['qty_lapangan'] ?>" class="<?= $inputCls ?> tabular-nums">
        </div>
      </div>

      <div>
        <label for="kondisi_aktual" class="font-medium text-slate-600">Kondisi aktual</label>
        <input type="text" name="kondisi_aktual" id="kondisi_aktual" list="dl_kondisi" value="<?= e($kondisiTxt) ?>" class="<?= $inputCls ?>">
      </div>

      <div>
        <label for="catatan" class="font-medium text-slate-600">Catatan temuan (riwayat cek)</label>
        <textarea name="catatan" id="catatan" rows="2" placeholder="Opsional, misalnya: unit normal, kabel charger lengkap" class="<?= $inputCls ?>"></textarea>
      </div>

      <?php if ($isAdmin): ?>
      <details class="border border-slate-200 rounded-lg p-3 bg-slate-50">
        <summary class="cursor-pointer font-semibold text-slate-700">Ubah juga catatan IT &amp; keputusan master aset</summary>
        <div class="mt-3 space-y-2.5">
          <label class="flex items-center gap-2 text-slate-700">
            <input type="checkbox" name="update_master_notes" value="1" class="rounded border-slate-300 accent-[#0f52ba]">
            <span>Ikut perbarui field di bawah</span>
          </label>
          <div>
            <label for="catatan_it" class="text-slate-500">Catatan IT</label>
            <textarea name="catatan_it" id="catatan_it" rows="2" class="w-full mt-1 border border-slate-200 rounded-lg px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt"><?= e($a['catatan_it']) ?></textarea>
          </div>
          <div>
            <label for="keputusan" class="text-slate-500">Keputusan / tindak lanjut</label>
            <textarea name="keputusan" id="keputusan" rows="2" class="w-full mt-1 border border-slate-200 rounded-lg px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt"><?= e($a['keputusan']) ?></textarea>
          </div>
        </div>
      </details>
      <?php endif; ?>

      <button type="submit" class="w-full bg-emerald-600 hover:bg-emerald-700 text-white font-semibold py-3 rounded-lg text-sm shadow-sm transition">
        Simpan hasil opname
      </button>
    </form>

    <?php if ($subunits):
      $baseKode = trim((string)$a['kode_inventaris']); ?>
      <section class="bg-white border border-slate-200/90 rounded-2xl p-4 sm:p-5 space-y-2 shadow-sheet">
        <h3 class="text-xs font-bold text-slate-900">Titik / sub-unit terkelompok <span class="text-slate-400 font-medium tabular-nums">(A–<?= e(unit_suffix(count($subunits))) ?> · <?= count($subunits) + 1 ?> titik)</span></h3>
        <ul class="divide-y divide-slate-100 text-xs">
          <li class="py-2 flex items-center justify-between gap-2">
            <div>
              <div class="flex flex-wrap items-center gap-1.5">
                <span class="font-bold text-tm-navy tabular-nums"><?= e($baseKode . ' A') ?></span>
                <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-tm-soft text-tm-navy">Induk</span>
              </div>
              <div class="font-semibold text-slate-800 mt-0.5"><?= e($a['pemakai'] ?: '-') ?></div>
              <div class="text-[11px] text-slate-400"><?= e($a['kode_lokasi'] ?: '-') ?><?= $a['merk'] ? ', ' . e($a['merk']) : '' ?></div>
            </div>
            <span class="font-bold text-slate-700 shrink-0 tabular-nums bg-slate-100 px-2 py-0.5 rounded-md">Qty 1</span>
          </li>
          <?php foreach ($subunits as $i => $s): ?>
            <li class="py-2 flex items-center justify-between gap-2">
              <div>
                <div class="font-bold text-slate-700 tabular-nums"><?= e($baseKode . ' ' . unit_suffix($i + 1)) ?></div>
                <div class="font-semibold text-slate-800 mt-0.5"><?= e($s['lokasi_pemakai']) ?></div>
                <div class="text-[11px] text-slate-400"><?= e($s['lokasi_kode'] ?: '-') ?><?= $s['merk'] ? ', ' . e($s['merk']) : '' ?></div>
              </div>
              <span class="font-bold text-slate-700 shrink-0 tabular-nums bg-slate-100 px-2 py-0.5 rounded-md">Qty <?= (int)$s['qty'] ?></span>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php endif; ?>

    <section class="bg-white border border-slate-200/90 rounded-2xl p-4 sm:p-5 space-y-2 shadow-sheet">
      <h3 class="text-xs font-bold text-slate-900">5 riwayat cek terakhir</h3>
      <?php if ($logs): ?>
        <ul class="divide-y divide-slate-100 text-xs">
          <?php foreach ($logs as $l): ?>
            <li class="py-2.5 space-y-1">
              <div class="flex items-center justify-between gap-2">
                <strong class="text-slate-800"><?= e($l['periode']) ?>, <?= e($l['petugas']) ?></strong>
                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10.5px] font-semibold <?= status_pill_class((string)$l['status_hasil']) ?>">
                  <span class="w-1.5 h-1.5 rounded-full <?= status_dot_class((string)$l['status_hasil']) ?>"></span>
                  <?= e(status_label((string)$l['status_hasil'])) ?>
                </span>
              </div>
              <div class="text-[11px] text-slate-400 tabular-nums">
                <?= e($l['tanggal_opname']) ?>, <?= e($l['lokasi_aktual'] ?: '-') ?> / <?= e($l['pemakai_aktual'] ?: '-') ?>, Qty <?= (int)$l['qty_fisik'] ?> (<?= e($l['kondisi_aktual'] ?: 'NORMAL') ?>)
              </div>
              <?php if (!empty($l['catatan'])): ?>
                <div class="text-[11px] text-slate-600"><?= e($l['catatan']) ?></div>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      <?php else: ?>
        <p class="text-xs text-slate-400">Belum ada riwayat pengecekan.</p>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</main>

<datalist id="dl_kondisi">
  <?php foreach ($kondisiList as $v): ?><option value="<?= e($v) ?>"><?php endforeach; ?>
</datalist>
</body>
</html>