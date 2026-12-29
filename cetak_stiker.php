<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_login();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$pdo = db();
$loggedUser = current_user();
$csrf = csrf_token();
$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$subjudul = (string)$stiker['subjudul'];

// Ukuran stiker 5 x 2,5 cm (50 x 25 mm) di kertas A4
$lebarMm = 50.0;
$tinggiMm = 25.0;

// Orientasi default mengikuti DB (bisa diganti cepat dari toolbar ?orient=)
$dbOrient = strtolower((string)($stiker['orientasi_a4'] ?? 'landscape')) === 'portrait' ? 'portrait' : 'landscape';
$orientParam = strtolower(trim((string)($_GET['orient'] ?? '')));
$orientasi = in_array($orientParam, ['portrait', 'landscape'], true) ? $orientParam : $dbOrient;

if ($orientasi === 'landscape') {
    $kolom = 5;
    $baris = 7;
    $gapXMm = 3.0;
    $gapYMm = 2.0;
} else {
    $kolom = 3;
    $baris = 10;
    $gapXMm = 4.0;
    $gapYMm = 2.0;
}

// Gunakan jarak kustom dari DB jika sudah diset 50x25 dengan orientasi yang sama
if (
    !isset($_GET['orient']) &&
    (float)($stiker['lebar_mm'] ?? 0) === $lebarMm &&
    (float)($stiker['tinggi_mm'] ?? 0) === $tinggiMm &&
    $orientasi === $dbOrient
) {
    $kolom = max(1, (int)$stiker['kolom_a4']);
    $baris = max(1, (int)$stiker['baris_a4']);
    $gapXMm = max(0.0, (float)$stiker['gap_x_mm']);
    $gapYMm = max(0.0, (float)$stiker['gap_y_mm']);
}

$perLembar = $kolom * $baris;

// Proporsi dalam stiker 50 x 25 mm: padding 1.4mm + QR box 19.6mm (kode QR 18.6mm) + gap 1.8mm + teks 25.8mm
$qrBoxMm = 19.6;
$qrQuietMm = 0.5;
$qrActualMm = $qrBoxMm - (2 * $qrQuietMm);
$qrPx = (int)max(200, round($qrActualMm * 14));

$showQr = !isset($_GET['qr']) || $_GET['qr'] !== '0';
$mode = ($_GET['mode'] ?? 'url') === 'text' ? 'text' : 'url';
$offset = max(0, min($perLembar - 1, (int)($_GET['offset'] ?? 0)));
$showBorder = !isset($_GET['border']) || $_GET['border'] === '1';
$showLogo = !isset($_GET['logo']) || $_GET['logo'] === '1';

// Parse filter atau ?ids=
$idsParam = trim((string)($_GET['ids'] ?? ($_GET['id'] ?? '')));
$selectedIds = [];
if ($idsParam !== '') {
    foreach (explode(',', $idsParam) as $part) {
        $n = (int)trim($part);
        if ($n > 0) {
            $selectedIds[$n] = $n;
        }
    }
    $selectedIds = array_values($selectedIds);
}

$where = [];
$params = [];
if ($selectedIds) {
    $placeholders = implode(',', array_fill(0, count($selectedIds), '?'));
    $where[] = "a.id IN ($placeholders)";
    $params = $selectedIds;
} else {
    $q = trim((string)($_GET['q'] ?? ''));
    $entitas = trim((string)($_GET['entitas'] ?? ''));
    $lokasiIdFilter = trim((string)($_GET['lokasi_id'] ?? ''));
    $kategoriIdFilter = trim((string)($_GET['kategori_id'] ?? ''));
    $statusOp = trim((string)($_GET['status'] ?? ''));
    $statusKodeFilter = trim((string)($_GET['status_kode'] ?? ''));
    $tindakLanjut = trim((string)($_GET['tindak_lanjut'] ?? '')) === '1' ? '1' : '';

    if ($q !== '') {
        $where[] = '(a.kode_inventaris LIKE ? OR a.kode_program LIKE ? OR a.nama_aset LIKE ? OR a.merk LIKE ? OR a.tipe LIKE ? OR a.pemakai LIKE ? OR l.kode_lokasi LIKE ? OR l.nama_lokasi LIKE ? OR k.nama_kategori LIKE ? OR a.catatan_it LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }
    if ($entitas !== '' && in_array($entitas, ['INVE', 'PT', 'CV', 'SN', 'BLM'], true)) {
        $where[] = 'a.entitas = ?';
        $params[] = $entitas;
    }
    if ($lokasiIdFilter !== '' && ctype_digit($lokasiIdFilter)) {
        $where[] = 'a.lokasi_id = ?';
        $params[] = (int)$lokasiIdFilter;
    }
    if ($kategoriIdFilter !== '' && ctype_digit($kategoriIdFilter)) {
        $where[] = 'a.kategori_id = ?';
        $params[] = (int)$kategoriIdFilter;
    }
    if ($statusOp !== '' && in_array($statusOp, ['BELUM_DICEK', 'SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'], true)) {
        $where[] = 'a.status_opname = ?';
        $params[] = $statusOp;
    } elseif ($tindakLanjut === '1') {
        $where[] = "a.status_opname IN ('PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN')";
    }
    if ($statusKodeFilter !== '' && in_array($statusKodeFilter, ['BERNOMOR', 'BELUM_BERNOMOR'], true)) {
        $where[] = 'a.status_kode = ?';
        $params[] = $statusKodeFilter;
    }
}

$sql = 'SELECT a.*, k.nama_kategori, l.kode_lokasi, l.nama_lokasi
        FROM aset_inventaris a
        LEFT JOIN kategori_aset k ON k.id = a.kategori_id
        LEFT JOIN lokasi_cabang l ON l.id = a.lokasi_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY ' . entitas_order_sql('a') . ', a.kode_inventaris ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Ekspansi sub-unit agar kode cetak diberi huruf belakang (A, B, C, ...) seperti di laporan Excel
$subunitsByAsset = [];
if ($rows) {
    $assetIds = array_column($rows, 'id');
    $subPh = implode(',', array_fill(0, count($assetIds), '?'));
    $subStmt = $pdo->prepare("SELECT * FROM aset_detail_unit WHERE aset_id IN ($subPh) ORDER BY aset_id ASC, id ASC");
    $subStmt->execute($assetIds);
    foreach ($subStmt->fetchAll() as $sub) {
        $subunitsByAsset[(int)$sub['aset_id']][] = $sub;
    }
}

$stickerRows = [];
foreach ($rows as $a) {
    $baseKode = trim((string)$a['kode_inventaris']);
    $subs = $subunitsByAsset[(int)$a['id']] ?? [];
    if (!$subs) {
        $a['kode_tampil'] = $baseKode;
        $stickerRows[] = $a;
        continue;
    }

    $a['kode_tampil'] = $baseKode . ' A';
    $stickerRows[] = $a;

    foreach ($subs as $subIdx => $sub) {
        $subMerk = trim((string)($sub['merk'] ?? ''));
        $sameMerk = $subMerk === '' || strcasecmp($subMerk, trim((string)($a['merk'] ?? ''))) === 0;
        $stickerRows[] = array_merge($a, [
            'kode_tampil'  => $baseKode . ' ' . unit_suffix($subIdx + 1),
            'nama_aset'    => trim((string)($sub['nama_item'] ?? '')) ?: $a['nama_aset'],
            'merk'         => $subMerk !== '' ? $subMerk : $a['merk'],
            'tipe'         => $sameMerk ? $a['tipe'] : '',
            'tanggal_beli' => trim((string)($sub['tanggal_beli'] ?? '')) ?: $a['tanggal_beli'],
            'kode_lokasi'  => trim((string)($sub['lokasi_kode'] ?? '')) ?: $a['kode_lokasi'],
            'pemakai'      => trim((string)($sub['lokasi_pemakai'] ?? '')) ?: $a['pemakai'],
        ]);
    }
}

// Sisipkan slot kosong jika lembar stiker sudah terpakai sebagian
$cells = [];
for ($i = 0; $i < $offset; $i++) {
    $cells[] = null;
}
$qrItems = [];
foreach ($stickerRows as $idx => $a) {
    $qrId = null;
    if ($showQr) {
        // Mode URL tetap ke kode induk agar scan QR selalu ditemukan di opname.php
        $qrAsset = $mode === 'text' ? array_merge($a, ['kode_inventaris' => $a['kode_tampil']]) : $a;
        $payload = build_qr_payload($qrAsset, $mode, $company);
        $qrId = 'qr_' . $idx;
        $qrItems[] = ['id' => $qrId, 'text' => $payload];
    }
    $cells[] = ['asset' => $a, 'qr_id' => $qrId];
}
$pages = $cells ? array_chunk($cells, $perLembar) : [];

$sampleUrl = base_url() . '/opname.php';
$isLocalUrl = (bool)preg_match('#^https?://(localhost|127\.0\.0\.1)(:\d+)?(/|$)#i', $sampleUrl);

$buildSelfUrl = static function (array $overrides): string {
    $params = $_GET;
    foreach ($overrides as $k => $v) {
        if ($v === null || $v === '') {
            unset($params[$k]);
        } else {
            $params[$k] = $v;
        }
    }
    return 'cetak_stiker.php' . ($params ? '?' . http_build_query($params) : '');
};
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Cetak stiker <?= $showQr ? 'QR' : 'tanpa QR' ?> 5×2,5 cm (<?= count($stickerRows) ?> stiker) — <?= e($company) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <?php if ($showQr): ?>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
  <?php endif; ?>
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

    @page {
      size: A4 <?= $orientasi ?>;
      margin: 6mm;
    }

    .sheet {
      width: <?= $orientasi === 'landscape' ? '285mm' : '198mm' ?>;
      min-height: <?= $orientasi === 'landscape' ? '198mm' : '285mm' ?>;
      margin: 18px auto;
      padding: 4mm;
      background: #ffffff;
      box-shadow: 0 4px 20px rgba(15, 23, 42, 0.08);
      border-radius: 10px;
      box-sizing: border-box;
    }

    .sticker-grid {
      display: grid;
      grid-template-columns: repeat(<?= $kolom ?>, <?= $lebarMm ?>mm);
      column-gap: <?= $gapXMm ?>mm;
      row-gap: <?= $gapYMm ?>mm;
      justify-content: center;
    }

    .sticker {
      width: <?= $lebarMm ?>mm;
      height: <?= $tinggiMm ?>mm;
      box-sizing: border-box;
      display: flex;
      align-items: center;
      gap: 1.8mm;
      padding: 1.4mm;
      overflow: hidden;
      background: #ffffff;
      border-radius: 1mm;
    }

    .sticker.has-border {
      border: 0.2mm dashed #94a3b8;
    }

    .sticker.no-qr {
      gap: 0;
      padding: 0;
      align-items: stretch;
    }

    .sticker-accent-bar {
      width: 1.35mm;
      background: #003b6f;
      flex-shrink: 0;
    }

    .sticker-empty {
      width: <?= $lebarMm ?>mm;
      height: <?= $tinggiMm ?>mm;
      box-sizing: border-box;
    }

    .qr-box {
      width: <?= $qrBoxMm ?>mm;
      height: <?= $qrBoxMm ?>mm;
      padding: <?= $qrQuietMm ?>mm;
      box-sizing: border-box;
      background: #ffffff;
      flex-shrink: 0;
      display: flex;
      align-items: center;
      justify-content: center;
    }

    .qr-box img,
    .qr-box canvas {
      width: 100% !important;
      height: 100% !important;
      object-fit: contain;
    }

    @media print {
      html, body {
        background: #ffffff !important;
        margin: 0 !important;
        padding: 0 !important;
        -webkit-print-color-adjust: exact;
        print-color-adjust: exact;
      }
      .sheet {
        margin: 0 auto !important;
        padding: 0 !important;
        box-shadow: none !important;
        border-radius: 0 !important;
        width: auto !important;
        min-height: 0 !important;
        page-break-after: always;
        break-after: page;
      }
      .sheet:last-of-type {
        page-break-after: auto;
        break-after: auto;
      }
      .sticker {
        border-radius: 0;
        break-inside: avoid;
      }
    }
  </style>
</head>
<body class="text-slate-700 min-h-screen">

<!-- Toolbar Kontrol (disembunyikan saat print) -->
<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30 print:hidden">
  <div class="max-w-[1380px] mx-auto px-4 sm:px-6 py-3 flex flex-wrap items-center justify-between gap-3">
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
          <h1 class="font-bold text-[14px] text-slate-900 leading-tight truncate">Cetak stiker <?= $showQr ? 'dengan QR' : 'tanpa QR' ?> (5 × 2,5 cm)</h1>
          <p class="text-[11.5px] text-slate-500 leading-tight truncate tabular-nums">
            <?= count($rows) ?> aset<?php if (count($stickerRows) !== count($rows)): ?> (<?= count($stickerRows) ?> stiker)<?php endif; ?>, <?= count($pages) ?> lembar A4 <?= e(strtolower($orientasi)) ?> (<?= $kolom ?>×<?= $baris ?> = <?= $perLembar ?>/lbr)
          </p>
        </div>
      </a>
    </div>

    <div class="flex flex-wrap items-center gap-2 text-xs">
      <!-- Switch Jenis Stiker: Dengan QR / Tanpa QR -->
      <div class="inline-flex bg-slate-100 p-1 rounded-lg gap-0.5" role="group" aria-label="Pilih format stiker">
        <a href="<?= e($buildSelfUrl(['qr' => '1'])) ?>"
           class="px-2.5 py-1 rounded-md font-semibold transition whitespace-nowrap <?= $showQr ? 'bg-tm-navy text-white shadow-sm' : 'text-slate-600 hover:text-slate-900' ?>">
          Dengan QR
        </a>
        <a href="<?= e($buildSelfUrl(['qr' => '0'])) ?>"
           class="px-2.5 py-1 rounded-md font-semibold transition whitespace-nowrap <?= !$showQr ? 'bg-tm-navy text-white shadow-sm' : 'text-slate-600 hover:text-slate-900' ?>">
          Tanpa QR
        </a>
      </div>

      <!-- Switch Orientasi A4 -->
      <div class="inline-flex bg-slate-100 p-1 rounded-lg gap-0.5">
        <a href="<?= e($buildSelfUrl(['orient' => 'landscape', 'offset' => null])) ?>"
           class="px-2.5 py-1 rounded-md font-semibold transition <?= $orientasi === 'landscape' ? 'bg-white text-tm-navy shadow-sm' : 'text-slate-500 hover:text-slate-800' ?>">
          Landscape (35)
        </a>
        <a href="<?= e($buildSelfUrl(['orient' => 'portrait', 'offset' => null])) ?>"
           class="px-2.5 py-1 rounded-md font-semibold transition <?= $orientasi === 'portrait' ? 'bg-white text-tm-navy shadow-sm' : 'text-slate-500 hover:text-slate-800' ?>">
          Portrait (30)
        </a>
      </div>

      <?php if ($showQr): ?>
        <!-- Switch Mode QR -->
        <div class="inline-flex bg-slate-100 p-1 rounded-lg gap-0.5">
          <a href="<?= e($buildSelfUrl(['mode' => 'url'])) ?>"
             class="px-2.5 py-1 rounded-md font-semibold transition <?= $mode === 'url' ? 'bg-white text-tm-navy shadow-sm' : 'text-slate-500 hover:text-slate-800' ?>">
            URL
          </a>
          <a href="<?= e($buildSelfUrl(['mode' => 'text'])) ?>"
             class="px-2.5 py-1 rounded-md font-semibold transition <?= $mode === 'text' ? 'bg-white text-tm-navy shadow-sm' : 'text-slate-500 hover:text-slate-800' ?>">
            Teks
          </a>
        </div>
      <?php endif; ?>

      <!-- Offset slot kosong -->
      <form method="get" action="cetak_stiker.php" class="inline-flex items-center gap-1.5 bg-white border border-slate-200 rounded-lg px-2.5 h-8">
        <?php foreach ($_GET as $gk => $gv):
          if ($gk === 'offset' || is_array($gv)) continue; ?>
          <input type="hidden" name="<?= e((string)$gk) ?>" value="<?= e((string)$gv) ?>">
        <?php endforeach; ?>
        <label for="f_offset" class="text-[11px] text-slate-500 whitespace-nowrap">Lewati slot:</label>
        <input type="number" id="f_offset" name="offset" min="0" max="<?= max(0, $perLembar - 1) ?>" value="<?= $offset ?>"
               onchange="this.form.submit()"
               class="w-11 text-center font-semibold bg-slate-50 border border-slate-200 rounded py-0.5 text-xs tabular-nums">
      </form>

      <a href="<?= e($buildSelfUrl(['border' => $showBorder ? '0' : '1'])) ?>"
         class="inline-flex items-center h-8 px-2.5 rounded-lg border font-medium transition <?= $showBorder ? 'bg-tm-soft border-tm-cobalt/25 text-tm-navy' : 'bg-white border-slate-200 text-slate-500' ?>">
        Garis potong
      </a>

      <a href="<?= e($buildSelfUrl(['logo' => $showLogo ? '0' : '1'])) ?>"
         class="inline-flex items-center h-8 px-2.5 rounded-lg border font-medium transition <?= $showLogo ? 'bg-tm-soft border-tm-cobalt/25 text-tm-navy' : 'bg-white border-slate-200 text-slate-500' ?>">
        Logo
      </a>

      <button type="button" onclick="window.print()"
              class="inline-flex items-center gap-1.5 h-8 bg-tm-navy hover:bg-tm-navy-deep text-white font-semibold px-3.5 rounded-lg shadow-sm transition">
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V4h12v5M6 18H4a2 2 0 01-2-2v-5a2 2 0 012-2h16a2 2 0 012 2v5a2 2 0 01-2 2h-2M6 14h12v6H6v-6z"/></svg>
        Print A4
      </button>

      <?php if ($loggedUser): ?>
        <form method="post" action="logout.php" class="inline pl-1.5 border-l border-slate-200">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <button type="submit" title="Keluar" aria-label="Keluar" class="inline-flex items-center justify-center w-8 h-8 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</header>

<?php if ($showQr && $mode === 'url' && $isLocalUrl): ?>
  <div class="max-w-3xl mx-auto mt-4 px-4 print:hidden">
    <div class="bg-amber-50 border border-amber-200 text-amber-900 rounded-xl px-4 py-3 text-xs leading-relaxed shadow-sm">
      <strong>Perhatian sebelum cetak permanen:</strong> URL QR masih mengarah ke <code><?= e($sampleUrl) ?></code>. Atur <code>APP_BASE_URL</code> di <code>config.php</code> ke IP LAN atau domain HTTPS kantor agar bisa dibuka saat di-scan HP.
    </div>
  </div>
<?php endif; ?>

<?php if (!$rows): ?>
  <div class="max-w-md mx-auto my-12 px-4 print:hidden">
    <div class="bg-white border border-slate-200/90 rounded-2xl p-8 text-center shadow-sheet space-y-2">
      <p class="text-sm font-bold text-slate-900">Tidak ada aset untuk dicetak</p>
      <p class="text-xs text-slate-500">Kembali ke daftar aset lalu centang minimal satu baris atau sesuaikan filter.</p>
      <a href="index.php" class="inline-flex items-center h-9 mt-2 bg-tm-navy hover:bg-tm-navy-deep text-white text-xs font-semibold px-4 rounded-lg transition">Kembali ke daftar</a>
    </div>
  </div>
<?php else: ?>
  <?php foreach ($pages as $pageIdx => $pageCells): ?>
    <div class="text-center text-[11px] text-slate-500 mt-4 -mb-2 print:hidden tabular-nums">
      Lembar <?= $pageIdx + 1 ?> dari <?= count($pages) ?>, A4 <?= e(strtolower($orientasi)) ?>, <?= $lebarMm ?>×<?= $tinggiMm ?> mm
    </div>
    <section class="sheet">
      <div class="sticker-grid">
        <?php foreach ($pageCells as $cell):
          if ($cell === null): ?>
            <div class="sticker-empty"></div>
          <?php else:
            $a = $cell['asset'];
            $merkTipe = trim(trim((string)($a['merk'] ?? '')) . ' ' . trim((string)($a['tipe'] ?? '')));
            $lokasiTxt = trim((string)($a['kode_lokasi'] ?? '')) ?: '-';
            $pemakaiTxt = trim((string)($a['pemakai'] ?? ''));
            $tglBeliTxt = trim((string)($a['tanggal_beli'] ?? ''));
            $detailMeta = $merkTipe !== '' ? $merkTipe : trim((string)($a['nama_kategori'] ?? ''));
          ?>
            <?php if ($showQr): ?>
              <div class="sticker <?= $showBorder ? 'has-border' : '' ?>">
                <div class="qr-box" id="<?= e($cell['qr_id']) ?>"></div>
                <div style="flex:1; min-width:0; height:100%; display:flex; flex-direction:column; justify-content:space-between; color:#0f172a; line-height:1.12; padding:0.4mm 0;">
                  <!-- Header kecil logo/nama perusahaan + entitas -->
                  <div style="display:flex; align-items:center; justify-content:space-between; gap:0.8mm; border-bottom:0.2mm solid #cbd5e1; padding-bottom:0.5mm;">
                    <div style="display:flex; align-items:center; gap:0.7mm; min-width:0;">
                      <?php if ($showLogo): ?>
                        <img src="assets/tm_logo.png" alt="" style="height:2.2mm; object-fit:contain; flex-shrink:0;" onerror="this.style.display='none'">
                      <?php endif; ?>
                      <span style="font-size:3.9pt; font-weight:800; color:#003b6f; letter-spacing:0.1px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                        <?= e($company) ?>
                      </span>
                    </div>
                    <span style="font-size:3.7pt; font-weight:700; color:#003b6f; background:#edf3fb; padding:0.15mm 0.6mm; border-radius:0.4mm; flex-shrink:0;">
                      <?= e($a['entitas']) ?>
                    </span>
                  </div>

                  <!-- Kode & nama aset -->
                  <div style="min-width:0;">
                    <div style="font-size:6.8pt; font-weight:800; color:#0f172a; letter-spacing:0.05px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                      <?= e($a['kode_tampil']) ?>
                    </div>
                    <div style="font-size:5.0pt; font-weight:700; color:#1e293b; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:0.35mm;">
                      <?= e($a['nama_aset']) ?>
                    </div>
                    <?php if ($merkTipe !== ''): ?>
                      <div style="font-size:4.3pt; color:#475569; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:0.15mm;">
                        <?= e($merkTipe) ?>
                      </div>
                    <?php endif; ?>
                  </div>

                  <!-- Footer lokasi & pemakai -->
                  <div style="display:flex; justify-content:space-between; gap:1mm; font-size:4.1pt; color:#64748b; border-top:0.2mm solid #e2e8f0; padding-top:0.45mm; white-space:nowrap; overflow:hidden;">
                    <span style="overflow:hidden; text-overflow:ellipsis; font-weight:600; color:#475569;"><?= e($lokasiTxt) ?></span>
                    <span style="overflow:hidden; text-overflow:ellipsis;"><?= e($pemakaiTxt ?: ($tglBeliTxt ?: $subjudul)) ?></span>
                  </div>
                </div>
              </div>
            <?php else: ?>
              <!-- Layout penuh 50×25 mm tanpa QR code -->
              <div class="sticker no-qr <?= $showBorder ? 'has-border' : '' ?>">
                <div class="sticker-accent-bar"></div>
                <div style="flex:1; min-width:0; display:flex; flex-direction:column; justify-content:space-between; padding:1.5mm 2.1mm 1.3mm 1.9mm; color:#0f172a; line-height:1.12;">
                  <!-- Header identitas perusahaan + badge entitas -->
                  <div style="display:flex; align-items:center; justify-content:space-between; gap:1.4mm; border-bottom:0.25mm solid #003b6f; padding-bottom:0.7mm;">
                    <div style="display:flex; align-items:center; gap:1.1mm; min-width:0;">
                      <?php if ($showLogo): ?>
                        <img src="assets/tm_logo.png" alt="" style="height:3.1mm; object-fit:contain; flex-shrink:0;" onerror="this.style.display='none'">
                      <?php endif; ?>
                      <div style="min-width:0; line-height:1.05;">
                        <div style="font-size:4.5pt; font-weight:800; color:#003b6f; letter-spacing:0.15px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis;">
                          <?= e($company) ?>
                        </div>
                        <div style="font-size:3.1pt; font-weight:600; color:#64748b; letter-spacing:0.2px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:0.15mm;">
                          <?= e($subjudul) ?>
                        </div>
                      </div>
                    </div>
                    <span style="font-size:4.4pt; font-weight:800; color:#ffffff; background:#003b6f; padding:0.45mm 1.15mm; border-radius:0.55mm; letter-spacing:0.2px; flex-shrink:0;">
                      <?= e($a['entitas']) ?>
                    </span>
                  </div>

                  <!-- Fokus utama: Kode inventaris besar + nama aset + merk/tipe -->
                  <div style="min-width:0; display:flex; flex-direction:column; justify-content:center; padding:0.6mm 0;">
                    <div style="font-size:10.0pt; font-weight:800; color:#0f172a; letter-spacing:0.1px; line-height:1.02; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; font-variant-numeric:tabular-nums;">
                      <?= e($a['kode_tampil']) ?>
                    </div>
                    <div style="font-size:5.7pt; font-weight:700; color:#003b6f; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:0.55mm;">
                      <?= e($a['nama_aset']) ?>
                    </div>
                    <?php if ($detailMeta !== ''): ?>
                      <div style="font-size:4.6pt; font-weight:500; color:#475569; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; margin-top:0.25mm;">
                        <?= e($detailMeta) ?>
                      </div>
                    <?php endif; ?>
                  </div>

                  <!-- Footer lokasi, pemakai, dan tanggal beli -->
                  <div style="display:flex; align-items:center; justify-content:space-between; gap:1.5mm; font-size:4.3pt; color:#475569; border-top:0.2mm solid #cbd5e1; padding-top:0.55mm; white-space:nowrap; overflow:hidden;">
                    <span style="min-width:0; overflow:hidden; text-overflow:ellipsis;">
                      <strong style="color:#0f172a; font-weight:700;"><?= e($lokasiTxt) ?></strong><?php if ($pemakaiTxt !== ''): ?> <span style="color:#94a3b8;">|</span> <?= e($pemakaiTxt) ?><?php endif; ?>
                    </span>
                    <?php if ($tglBeliTxt !== ''): ?>
                      <span style="color:#64748b; font-weight:600; flex-shrink:0; font-variant-numeric:tabular-nums;"><?= e($tglBeliTxt) ?></span>
                    <?php endif; ?>
                  </div>
                </div>
              </div>
            <?php endif; ?>
          <?php endif;
        endforeach; ?>
      </div>
    </section>
  <?php endforeach; ?>
<?php endif; ?>

<?php if ($showQr): ?>
<script>
const qrItems = <?= json_encode($qrItems, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const qrPx = <?= $qrPx ?>;
const correctLevel = <?= $mode === 'url' ? 'QRCode.CorrectLevel.M' : 'QRCode.CorrectLevel.L' ?>;

qrItems.forEach(item => {
  const el = document.getElementById(item.id);
  if (!el) return;
  new QRCode(el, {
    text: item.text,
    width: qrPx,
    height: qrPx,
    colorDark: '#000000',
    colorLight: '#ffffff',
    correctLevel: correctLevel
  });
});
</script>
<?php endif; ?>
</body>
</html>