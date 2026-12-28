<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_role('ADMIN');

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$pdo = db();
$loggedUser = current_user();
$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];
$csrf = csrf_token();

$csvHeaders = [
    'kode_inventaris',
    'kode_program',
    'status_kode',
    'entitas',
    'nama_aset',
    'kategori',
    'merk',
    'tipe',
    'processor',
    'ram',
    'storage',
    'tanggal_beli',
    'harga',
    'kode_lokasi',
    'pemakai',
    'qty_lapangan',
    'qty_catatan',
    'kondisi',
    'catatan_it',
    'keputusan',
    'status_opname',
    'tanggal_opname_terakhir',
];

// Unduh template CSV kosong + 1 baris contoh
if (isset($_GET['template']) && $_GET['template'] === '1') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="template-import-inventaris.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $csvHeaders, ',', '"', '\\');
    fputcsv($out, [
        'INVE-999', 'INVE-999', 'BERNOMOR', 'INVE', 'LAPTOP', 'Laptop', 'LENOVO', 'V14',
        'Intel Core i5 Gen 11', '8 GB', 'SSD 512 GB', date('Y-m-d'), '7500000', 'TM - SDA',
        'CADANGAN', '1', '1', 'NORMAL', 'Contoh baris — hapus sebelum import', '', 'BELUM_DICEK', '',
    ], ',', '"', '\\');
    fclose($out);
    exit;
}

function unescape_csv_cell(?string $val): string
{
    $s = trim((string)($val ?? ''));
    // Kembalikan apostrof escape anti-formula dari export_csv.php
    if (strlen($s) >= 2 && $s[0] === "'" && preg_match('/^[\=+\-@\t\r]/', $s[1])) {
        $s = substr($s, 1);
    }
    return $s;
}

function parse_csv_date(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return $raw;
    }
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $raw, $m)) {
        return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
    }
    return null;
}

function parse_csv_datetime(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $raw)) {
        return strlen($raw) === 16 ? $raw . ':00' : $raw;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return $raw . ' 00:00:00';
    }
    return null;
}

function parse_csv_price(string $raw): ?float
{
    $s = trim($raw);
    if ($s === '' || $s === '-') {
        return null;
    }
    $s = preg_replace('/[^0-9,\.]/', '', $s);
    if ($s === '') {
        return null;
    }
    if (str_contains($s, ',') && str_contains($s, '.')) {
        if (strrpos($s, ',') > strrpos($s, '.')) {
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        } else {
            $s = str_replace(',', '', $s);
        }
    } elseif (str_contains($s, ',')) {
        $parts = explode(',', $s);
        $s = (count($parts) === 2 && strlen($parts[1]) <= 2) ? str_replace(',', '.', $s) : str_replace(',', '', $s);
    } elseif (substr_count($s, '.') > 1) {
        $s = str_replace('.', '', $s);
    }
    return is_numeric($s) && (float)$s >= 0 ? (float)$s : null;
}

function detect_csv_delimiter(string $firstLine): string
{
    $semi = substr_count($firstLine, ';');
    $comma = substr_count($firstLine, ',');
    return $semi > $comma ? ';' : ',';
}

// Proses POST upload CSV
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    if (!isset($_FILES['csv_file']) || !is_array($_FILES['csv_file'])) {
        flash_set('error', 'Tidak ada file CSV yang diunggah.');
        header('Location: index.php');
        exit;
    }

    $file = $_FILES['csv_file'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        flash_set('error', 'Gagal mengunggah file (kode error: ' . (int)($file['error'] ?? -1) . ').');
        header('Location: index.php');
        exit;
    }

    if ((int)($file['size'] ?? 0) <= 0 || (int)$file['size'] > 5 * 1024 * 1024) {
        flash_set('error', 'Ukuran file tidak valid (maksimal 5 MB).');
        header('Location: index.php');
        exit;
    }

    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'txt'], true)) {
        flash_set('error', 'Format file harus .csv.');
        header('Location: index.php');
        exit;
    }

    $tmpPath = (string)$file['tmp_name'];
    $fp = fopen($tmpPath, 'rb');
    if (!$fp) {
        flash_set('error', 'File unggahan tidak dapat dibaca.');
        header('Location: index.php');
        exit;
    }

    $firstLine = (string)fgets($fp);
    $firstLine = preg_replace('/^\xEF\xBB\xBF/', '', $firstLine);
    $delim = detect_csv_delimiter($firstLine);
    rewind($fp);

    $rawHeader = fgetcsv($fp, 0, $delim, '"', '\\');
    if (!is_array($rawHeader) || !$rawHeader) {
        fclose($fp);
        flash_set('error', 'Header CSV kosong atau tidak terbaca.');
        header('Location: index.php');
        exit;
    }

    $aliasMap = [
        'kode_inv'      => 'kode_inventaris',
        'nama_kategori' => 'kategori',
        'lokasi'        => 'kode_lokasi',
        'catatan'       => 'catatan_it',
    ];
    $colIndex = [];
    foreach ($rawHeader as $idx => $h) {
        $key = strtolower(trim((string)preg_replace('/^\xEF\xBB\xBF/', '', (string)$h)));
        $key = $aliasMap[$key] ?? $key;
        if ($key !== '' && !isset($colIndex[$key])) {
            $colIndex[$key] = $idx;
        }
    }

    if (!isset($colIndex['kode_inventaris']) || !isset($colIndex['nama_aset'])) {
        fclose($fp);
        flash_set('error', 'Header wajib minimal memuat kolom kode_inventaris dan nama_aset.');
        header('Location: index.php');
        exit;
    }

    // Cache master kategori & lokasi
    $katCache = [];
    foreach ($pdo->query('SELECT id, nama_kategori FROM kategori_aset')->fetchAll() as $r) {
        $katCache[strtolower(trim((string)$r['nama_kategori']))] = (int)$r['id'];
    }
    $lokCache = [];
    foreach ($pdo->query('SELECT id, kode_lokasi FROM lokasi_cabang')->fetchAll() as $r) {
        $lokCache[strtolower(trim((string)$r['kode_lokasi']))] = (int)$r['id'];
    }

    $validEntitas = ['INVE', 'PT', 'CV', 'SN', 'BLM'];
    $validStatusKode = ['BERNOMOR', 'BELUM_BERNOMOR'];
    $validStatusOp = ['BELUM_DICEK', 'SESUAI', 'PERLU_PERBAIKAN', 'HILANG', 'DIHAPUSKAN'];

    $inserted = 0;
    $updated = 0;
    $skipped = 0;
    $warnings = [];

    $stmtFind = $pdo->prepare('SELECT id, status_opname, tanggal_opname_terakhir FROM aset_inventaris WHERE kode_inventaris = ? LIMIT 1');
    $stmtInsertKat = $pdo->prepare('INSERT INTO kategori_aset (nama_kategori) VALUES (?)');
    $stmtInsertLok = $pdo->prepare('INSERT INTO lokasi_cabang (kode_lokasi, nama_lokasi) VALUES (?, ?)');

    $stmtInsertAset = $pdo->prepare(
        'INSERT INTO aset_inventaris
            (kode_inventaris, kode_program, status_kode, entitas, nama_aset, kategori_id, merk, tipe,
             processor, ram, storage, tanggal_beli, harga, lokasi_id, pemakai,
             qty_lapangan, qty_catatan, kondisi, catatan_it, keputusan, status_opname, tanggal_opname_terakhir)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $stmtUpdateAset = $pdo->prepare(
        'UPDATE aset_inventaris SET
            kode_program = ?, status_kode = ?, entitas = ?, nama_aset = ?, kategori_id = ?, merk = ?, tipe = ?,
            processor = ?, ram = ?, storage = ?, tanggal_beli = ?, harga = ?, lokasi_id = ?, pemakai = ?,
            qty_lapangan = ?, qty_catatan = ?, kondisi = ?, catatan_it = ?, keputusan = ?,
            status_opname = ?, tanggal_opname_terakhir = ?
         WHERE id = ?'
    );

    $getVal = static function (array $row, array $colIndex, string $key): string {
        if (!isset($colIndex[$key]) || !array_key_exists($colIndex[$key], $row)) {
            return '';
        }
        return unescape_csv_cell((string)$row[$colIndex[$key]]);
    };

    try {
        $pdo->beginTransaction();

        while (($row = fgetcsv($fp, 0, $delim, '"', '\\')) !== false) {
            if ($row === [null] || count(array_filter($row, static fn($c) => trim((string)$c) !== '')) === 0) {
                continue;
            }

            $kodeInv = $getVal($row, $colIndex, 'kode_inventaris');
            $namaAset = $getVal($row, $colIndex, 'nama_aset');
            if ($kodeInv === '' || $namaAset === '') {
                $skipped++;
                continue;
            }

            $entRaw = strtoupper($getVal($row, $colIndex, 'entitas'));
            $entitas = in_array($entRaw, $validEntitas, true) ? $entRaw : (str_starts_with(strtoupper($kodeInv), 'BLM') ? 'BLM' : 'INVE');

            $skRaw = strtoupper($getVal($row, $colIndex, 'status_kode'));
            $statusKode = in_array($skRaw, $validStatusKode, true) ? $skRaw : ($entitas === 'BLM' ? 'BELUM_BERNOMOR' : 'BERNOMOR');

            $kodeProgram = $getVal($row, $colIndex, 'kode_program') ?: null;
            $merk = $getVal($row, $colIndex, 'merk') ?: null;
            $tipe = $getVal($row, $colIndex, 'tipe') ?: null;
            $processor = $getVal($row, $colIndex, 'processor') ?: null;
            $ram = $getVal($row, $colIndex, 'ram') ?: null;
            $storage = $getVal($row, $colIndex, 'storage') ?: null;
            $tanggalBeli = parse_csv_date($getVal($row, $colIndex, 'tanggal_beli'));
            $harga = parse_csv_price($getVal($row, $colIndex, 'harga'));
            $pemakai = $getVal($row, $colIndex, 'pemakai') ?: null;

            $qtyLapRaw = $getVal($row, $colIndex, 'qty_lapangan');
            $qtyLap = $qtyLapRaw !== '' ? max(0, (int)$qtyLapRaw) : 1;
            $qtyCatRaw = $getVal($row, $colIndex, 'qty_catatan');
            $qtyCat = $qtyCatRaw !== '' ? max(0, (int)$qtyCatRaw) : $qtyLap;

            $kondisi = $getVal($row, $colIndex, 'kondisi') ?: 'NORMAL';
            $catatanIt = $getVal($row, $colIndex, 'catatan_it') ?: null;
            $keputusan = $getVal($row, $colIndex, 'keputusan') ?: null;

            // Resolve kategori_id (tambah otomatis jika kategori baru)
            $kategoriId = null;
            $katName = $getVal($row, $colIndex, 'kategori');
            if ($katName !== '') {
                $katKey = strtolower($katName);
                if (isset($katCache[$katKey])) {
                    $kategoriId = $katCache[$katKey];
                } else {
                    try {
                        $stmtInsertKat->execute([$katName]);
                        $kategoriId = (int)$pdo->lastInsertId();
                        $katCache[$katKey] = $kategoriId;
                    } catch (Throwable) {
                        $warnings[] = 'Kategori "' . $katName . '" gagal dibuat.';
                    }
                }
            }

            // Resolve lokasi_id (tambah otomatis jika kode lokasi baru)
            $lokasiId = null;
            $lokCode = $getVal($row, $colIndex, 'kode_lokasi');
            if ($lokCode !== '') {
                $lokKey = strtolower($lokCode);
                if (isset($lokCache[$lokKey])) {
                    $lokasiId = $lokCache[$lokKey];
                } else {
                    try {
                        $stmtInsertLok->execute([$lokCode, $lokCode]);
                        $lokasiId = (int)$pdo->lastInsertId();
                        $lokCache[$lokKey] = $lokasiId;
                    } catch (Throwable) {
                        $warnings[] = 'Lokasi "' . $lokCode . '" gagal dibuat.';
                    }
                }
            }

            $opRaw = strtoupper($getVal($row, $colIndex, 'status_opname'));
            $tglOpRaw = parse_csv_datetime($getVal($row, $colIndex, 'tanggal_opname_terakhir'));

            $stmtFind->execute([$kodeInv]);
            $existing = $stmtFind->fetch();

            if ($existing) {
                $finalOp = in_array($opRaw, $validStatusOp, true) ? $opRaw : (string)$existing['status_opname'];
                $finalTglOp = $tglOpRaw ?? $existing['tanggal_opname_terakhir'];
                $stmtUpdateAset->execute([
                    $kodeProgram, $statusKode, $entitas, $namaAset, $kategoriId, $merk, $tipe,
                    $processor, $ram, $storage, $tanggalBeli, $harga, $lokasiId, $pemakai,
                    $qtyLap, $qtyCat, $kondisi, $catatanIt, $keputusan, $finalOp, $finalTglOp,
                    (int)$existing['id'],
                ]);
                $updated++;
            } else {
                $finalOp = in_array($opRaw, $validStatusOp, true) ? $opRaw : 'BELUM_DICEK';
                $stmtInsertAset->execute([
                    $kodeInv, $kodeProgram, $statusKode, $entitas, $namaAset, $kategoriId, $merk, $tipe,
                    $processor, $ram, $storage, $tanggalBeli, $harga, $lokasiId, $pemakai,
                    $qtyLap, $qtyCat, $kondisi, $catatanIt, $keputusan, $finalOp, $tglOpRaw,
                ]);
                $inserted++;
            }
        }

        $pdo->commit();
        fclose($fp);

        $summary = sprintf('Import selesai: %d aset ditambahkan, %d diperbarui, %d dilewati.', $inserted, $updated, $skipped);
        if ($warnings) {
            $summary .= ' Catatan: ' . implode(' ', array_unique($warnings));
        }
        flash_set('success', $summary);
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        fclose($fp);
        flash_set('error', 'Import gagal dan seluruh perubahan dibatalkan: ' . $ex->getMessage());
    }

    header('Location: index.php');
    exit;
}

// Halaman GET jika import_csv.php dibuka langsung
$flash = flash_get();
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Import CSV — <?= e($company) ?></title>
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
    :focus-visible { outline: 2px solid #0f52ba; outline-offset: 2px; }
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-3xl mx-auto px-4 sm:px-6 h-16 flex items-center justify-between gap-3">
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
          <h1 class="font-bold text-[14px] text-slate-900 leading-tight truncate">Import data CSV</h1>
          <p class="text-[11.5px] text-slate-500 leading-tight truncate"><?= e($stiker['subjudul']) ?></p>
        </div>
      </a>
    </div>
    <div class="flex items-center gap-2 shrink-0">
      <?php if ($loggedUser): ?>
        <form method="post" action="logout.php" class="inline">
          <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
          <button type="submit" title="Keluar" aria-label="Keluar" class="inline-flex items-center justify-center w-9 h-9 rounded-lg text-slate-400 hover:text-rose-600 hover:bg-rose-50 transition">
            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="1.9" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M17 16l4-4m0 0l-4-4m4 4H9m4 4v1a2 2 0 01-2 2H6a2 2 0 01-2-2V7a2 2 0 012-2h5a2 2 0 012 2v1"/></svg>
          </button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</header>

<main class="max-w-3xl w-full mx-auto px-4 sm:px-6 py-5 sm:py-6 space-y-4 flex-1">
  <nav aria-label="Breadcrumb" class="flex flex-wrap items-center gap-1.5 text-xs text-slate-500">
    <a href="index.php" class="hover:text-tm-navy font-medium transition">Daftar aset</a>
    <svg class="w-3.5 h-3.5 text-slate-300 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
    <span class="text-slate-800 font-semibold" aria-current="page">Import CSV</span>
  </nav>
  <?php if ($flash): ?>
    <div role="status" class="px-4 py-3 rounded-xl border text-[13px] font-medium shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <?= e($flash['msg']) ?>
    </div>
  <?php endif; ?>

  <form method="post" action="import_csv.php" enctype="multipart/form-data" class="bg-white border border-slate-200/90 rounded-2xl overflow-hidden shadow-sheet text-[12.5px]">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <div class="bg-tm-navy px-6 py-4 text-white">
      <h2 class="text-[15px] font-bold">Unggah file CSV</h2>
      <p class="text-xs text-blue-100/90 mt-0.5">Pembaruan otomatis berdasarkan kolom <code>kode_inventaris</code>.</p>
    </div>

    <div class="p-6 space-y-4">
      <p class="text-slate-600 leading-relaxed">
        Sistem mendukung pemisah koma atau titik koma (maks. 5 MB) dan otomatis melakukan <strong>update</strong> jika kode sudah ada, atau <strong>insert</strong> jika belum ada.
      </p>

      <input type="file" name="csv_file" accept=".csv,text/csv" required
             class="w-full border border-dashed border-slate-300 hover:border-tm-cobalt bg-slate-50 rounded-xl p-4 text-xs file:mr-3 file:py-1.5 file:px-3.5 file:rounded-lg file:border-0 file:bg-tm-soft file:text-tm-navy file:font-semibold file:cursor-pointer transition">

      <div class="flex flex-wrap items-center justify-between gap-2 pt-2">
        <a href="import_csv.php?template=1" class="text-tm-cobalt font-semibold hover:text-tm-navy hover:underline">
          Unduh template CSV contoh
        </a>
        <button type="submit" class="h-9 bg-tm-cobalt hover:bg-tm-cobalt-hover text-white font-semibold px-5 rounded-lg shadow-sm transition">
          Upload &amp; proses
        </button>
      </div>
    </div>
  </form>

  <section class="bg-white border border-slate-200/90 rounded-2xl p-5 shadow-sheet text-xs space-y-2">
    <h3 class="font-bold text-slate-900">Kolom yang didukung</h3>
    <p class="text-slate-500">Wajib: <code class="text-slate-800 font-semibold">kode_inventaris</code>, <code class="text-slate-800 font-semibold">nama_aset</code>. Kolom lainnya opsional dan kolom <code>selisih</code> otomatis dihitung database.</p>
    <div class="bg-slate-50 border border-slate-200/80 rounded-lg p-3 text-[11px] text-slate-600 leading-relaxed break-words">
      <?= e(implode(', ', $csvHeaders)) ?>
    </div>
  </section>
</main>
</body>
</html>