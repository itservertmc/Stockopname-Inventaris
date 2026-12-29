<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_once __DIR__ . '/ba_helper.php';
require_login();

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

$pdo = db();
ba_ensure_tables($pdo);
$loggedUser = current_user();
$isAdmin = is_admin();
$stiker = get_stiker_setting();
$company = (string)$stiker['nama_perusahaan'];

// Handle POST: Pengaturan Penandatangan & Hapus Arsip (khusus Admin)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    require_role('ADMIN');
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_setting') {
        $fields = [
            'kota'                => trim((string)($_POST['kota'] ?? '')),
            'kantor'              => trim((string)($_POST['kantor'] ?? '')),
            'petugas_nama'        => trim((string)($_POST['petugas_nama'] ?? '')),
            'petugas_jabatan'     => trim((string)($_POST['petugas_jabatan'] ?? '')),
            'menyetujui_nama'     => trim((string)($_POST['menyetujui_nama'] ?? '')),
            'menyetujui_jabatan'  => trim((string)($_POST['menyetujui_jabatan'] ?? '')),
            'mengetahui1_nama'    => trim((string)($_POST['mengetahui1_nama'] ?? '')),
            'mengetahui1_jabatan' => trim((string)($_POST['mengetahui1_jabatan'] ?? '')),
            'mengetahui2_nama'    => trim((string)($_POST['mengetahui2_nama'] ?? '')),
            'mengetahui2_jabatan' => trim((string)($_POST['mengetahui2_jabatan'] ?? '')),
            'mengetahui3_nama'    => trim((string)($_POST['mengetahui3_nama'] ?? '')),
            'mengetahui3_jabatan' => trim((string)($_POST['mengetahui3_jabatan'] ?? '')),
        ];

        $defaults = ba_default_setting();
        foreach (['kota', 'kantor', 'petugas_nama', 'menyetujui_nama', 'mengetahui1_nama', 'mengetahui2_nama', 'mengetahui3_nama'] as $req) {
            if ($fields[$req] === '') {
                $fields[$req] = $defaults[$req];
            }
        }

        if (ba_is_pgsql($pdo)) {
            $sql = 'INSERT INTO pengaturan_ba (
                        id, kota, kantor,
                        petugas_nama, petugas_jabatan,
                        menyetujui_nama, menyetujui_jabatan,
                        mengetahui1_nama, mengetahui1_jabatan,
                        mengetahui2_nama, mengetahui2_jabatan,
                        mengetahui3_nama, mengetahui3_jabatan, updated_at
                    ) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ON CONFLICT (id) DO UPDATE SET
                        kota = EXCLUDED.kota,
                        kantor = EXCLUDED.kantor,
                        petugas_nama = EXCLUDED.petugas_nama,
                        petugas_jabatan = EXCLUDED.petugas_jabatan,
                        menyetujui_nama = EXCLUDED.menyetujui_nama,
                        menyetujui_jabatan = EXCLUDED.menyetujui_jabatan,
                        mengetahui1_nama = EXCLUDED.mengetahui1_nama,
                        mengetahui1_jabatan = EXCLUDED.mengetahui1_jabatan,
                        mengetahui2_nama = EXCLUDED.mengetahui2_nama,
                        mengetahui2_jabatan = EXCLUDED.mengetahui2_jabatan,
                        mengetahui3_nama = EXCLUDED.mengetahui3_nama,
                        mengetahui3_jabatan = EXCLUDED.mengetahui3_jabatan,
                        updated_at = NOW()';
        } else {
            $sql = 'INSERT INTO pengaturan_ba (
                        id, kota, kantor,
                        petugas_nama, petugas_jabatan,
                        menyetujui_nama, menyetujui_jabatan,
                        mengetahui1_nama, mengetahui1_jabatan,
                        mengetahui2_nama, mengetahui2_jabatan,
                        mengetahui3_nama, mengetahui3_jabatan
                    ) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        kota = VALUES(kota),
                        kantor = VALUES(kantor),
                        petugas_nama = VALUES(petugas_nama),
                        petugas_jabatan = VALUES(petugas_jabatan),
                        menyetujui_nama = VALUES(menyetujui_nama),
                        menyetujui_jabatan = VALUES(menyetujui_jabatan),
                        mengetahui1_nama = VALUES(mengetahui1_nama),
                        mengetahui1_jabatan = VALUES(mengetahui1_jabatan),
                        mengetahui2_nama = VALUES(mengetahui2_nama),
                        mengetahui2_jabatan = VALUES(mengetahui2_jabatan),
                        mengetahui3_nama = VALUES(mengetahui3_nama),
                        mengetahui3_jabatan = VALUES(mengetahui3_jabatan)';
        }

        $pdo->prepare($sql)->execute(array_values($fields));
        flash_set('success', 'Pengaturan penandatangan Berita Acara berhasil disimpan.');
        header('Location: berita_acara.php');
        exit;
    }

    if ($action === 'delete_ba') {
        $delId = (int)($_POST['id'] ?? 0);
        if ($delId > 0) {
            $st = $pdo->prepare('DELETE FROM berita_acara WHERE id = ?');
            $st->execute([$delId]);
            flash_set(
                $st->rowCount() > 0 ? 'success' : 'error',
                $st->rowCount() > 0 ? 'Arsip Berita Acara berhasil dihapus.' : 'Arsip tidak ditemukan.'
            );
        }
        header('Location: berita_acara.php');
        exit;
    }
}

// Handle GET: Download DOCX atau Halaman Cetak/PDF
$downloadMode = strtolower(trim((string)($_GET['download'] ?? '')));
$downloadId = (int)($_GET['id'] ?? 0);

if (in_array($downloadMode, ['docx', 'pdf'], true) && $downloadId > 0) {
    $st = $pdo->prepare('SELECT * FROM berita_acara WHERE id = ? LIMIT 1');
    $st->execute([$downloadId]);
    $ba = $st->fetch();
    if (!$ba) {
        http_response_code(404);
        exit('Berita Acara tidak ditemukan. <a href="berita_acara.php">Kembali</a>');
    }

    $safeFile = preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$ba['nomor_ba'] . '_' . (string)$ba['kode_inventaris']);

    if ($downloadMode === 'docx') {
        try {
            $bin = ba_build_docx($ba);
        } catch (Throwable $ex) {
            http_response_code(500);
            exit('Gagal membuat file DOCX: ' . e($ex->getMessage()));
        }
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header('Content-Disposition: attachment; filename="' . $safeFile . '.docx"');
        header('Content-Length: ' . strlen($bin));
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo $bin;
        exit;
    }

    // Print-ready A4 PDF view
    $meta = ba_jenis_meta((string)$ba['jenis']);
    $tglIndo = ba_tanggal_indo((string)$ba['tanggal']);
    $autoPrint = isset($_GET['auto']) && $_GET['auto'] === '1';
    $hargaTxt = ($ba['harga_satuan'] !== null && $ba['harga_satuan'] !== '') ? rupiah($ba['harga_satuan']) : '-';
    $totalTxt = ($ba['total_harga'] !== null && $ba['total_harga'] !== '') ? rupiah($ba['total_harga']) : '-';
    ?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($ba['nomor_ba']) ?> — Berita Acara</title>
  <style>
    @page {
      size: A4 portrait;
      margin: 18mm 18mm 18mm 18mm;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      background: #eef1f5;
      color: #000;
      font-family: "Times New Roman", Times, Georgia, serif;
      -webkit-print-color-adjust: exact;
      print-color-adjust: exact;
    }
    .toolbar {
      position: sticky;
      top: 0;
      z-index: 10;
      background: #003b6f;
      color: #fff;
      padding: 10px 18px;
      font-family: "Plus Jakarta Sans", system-ui, -apple-system, sans-serif;
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      box-shadow: 0 2px 10px rgba(0, 0, 0, .18);
    }
    .toolbar-title { font-size: 13px; font-weight: 600; }
    .toolbar-sub { font-size: 11px; color: #cbdcf5; }
    .toolbar-actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .btn {
      display: inline-flex;
      align-items: center;
      height: 34px;
      padding: 0 14px;
      border-radius: 7px;
      font-size: 12px;
      font-weight: 600;
      text-decoration: none;
      border: 1px solid rgba(255,255,255,.28);
      color: #fff;
      background: transparent;
      cursor: pointer;
    }
    .btn:hover { background: rgba(255,255,255,.12); }
    .btn-primary { background: #fff; color: #003b6f; border-color: #fff; }
    .btn-primary:hover { background: #e8f0fc; }
    .sheet {
      width: 210mm;
      min-height: 297mm;
      margin: 20px auto;
      padding: 18mm;
      background: #fff;
      box-shadow: 0 6px 24px rgba(15, 23, 42, .12);
      font-size: 11pt;
      line-height: 1.45;
    }
    .doc-title {
      text-align: center;
      font-weight: 700;
      line-height: 1.3;
    }
    .doc-title .l1 { font-size: 14pt; }
    .doc-title .l2 { font-size: 12pt; }
    .doc-title .l3 { font-size: 12pt; }
    .doc-nomor {
      text-align: center;
      font-size: 9.5pt;
      margin: 4px 0 18px;
    }
    .doc-intro, .doc-closing {
      text-align: justify;
      margin: 0 0 14px;
    }
    .doc-closing { margin-top: 18px; }
    .sec-title {
      font-weight: 700;
      font-size: 11pt;
      margin: 12px 0 8px;
    }
    table.ba-table {
      width: 100%;
      border-collapse: collapse;
      table-layout: fixed;
      font-size: 9pt;
      line-height: 1.3;
    }
    table.ba-table th, table.ba-table td {
      border: 1px solid #000;
      padding: 5px 6px;
      word-wrap: break-word;
      overflow-wrap: break-word;
    }
    table.ba-table th {
      text-align: center;
      font-weight: 700;
      vertical-align: middle;
    }
    table.ba-table td { vertical-align: top; }
    .c { text-align: center; }
    .r { text-align: right; white-space: nowrap; }
    .date-line { margin: 16px 0 14px; }
    .sign-grid-top {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 16px;
      font-size: 10.5pt;
    }
    .sign-grid-bot {
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 24px;
      width: 78%;
      margin: 26px auto 0;
      font-size: 10.5pt;
    }
    .sign-role { font-weight: 700; margin-bottom: 62px; }
    .sign-name { font-weight: 700; }
    .sign-pos { font-size: 9.5pt; }
    @media print {
      body { background: #fff; }
      .toolbar { display: none !important; }
      .sheet {
        width: auto;
        min-height: 0;
        margin: 0;
        padding: 0;
        box-shadow: none;
      }
    }
  </style>
</head>
<body>
  <div class="toolbar">
    <div>
      <div class="toolbar-title">Pratinjau Cetak / Simpan PDF — <?= e($ba['nomor_ba']) ?></div>
      <div class="toolbar-sub">Pada dialog cetak, pilih tujuan &ldquo;Save as PDF&rdquo; dengan ukuran kertas A4 portrait.</div>
    </div>
    <div class="toolbar-actions">
      <button type="button" onclick="window.print()" class="btn btn-primary">Cetak / Simpan PDF</button>
      <a href="berita_acara.php?download=docx&amp;id=<?= (int)$ba['id'] ?>" class="btn">Download DOCX</a>
      <a href="berita_acara.php" class="btn">Kembali</a>
    </div>
  </div>

  <article class="sheet">
    <div class="doc-title">
      <div class="l1">BERITA ACARA</div>
      <div class="l2"><?= e($meta['judul']) ?></div>
      <div class="l3"><?= e($meta['subjudul']) ?></div>
    </div>
    <div class="doc-nomor">Nomor: <?= e($ba['nomor_ba']) ?></div>

    <p class="doc-intro">
      Pada hari ini tanggal <?= e($tglIndo) ?> di <?= e($ba['kantor']) ?>, kami yang bertanda tangan dibawah ini telah melaksanakan stock opname inventaris, dan ditemukan beberapa inventaris yang diubah dengan ketentuan berikut :
    </p>

    <div class="sec-title"><?= e($meta['tabel_judul']) ?></div>

    <table class="ba-table">
      <colgroup>
        <col style="width:5%;">
        <col style="width:12%;">
        <col style="width:17%;">
        <col style="width:14%;">
        <col style="width:11%;">
        <col style="width:5.5%;">
        <col style="width:11%;">
        <col style="width:11%;">
        <col style="width:13.5%;">
      </colgroup>
      <thead>
        <tr>
          <th>No</th>
          <th>Kode Inventaris</th>
          <th>Nama</th>
          <th>Area</th>
          <th><?= e($meta['kolom_tgl']) ?></th>
          <th>Qty</th>
          <th>Harga satuan</th>
          <th>Total</th>
          <th>Keterangan</th>
        </tr>
      </thead>
      <tbody>
        <tr>
          <td class="c">1</td>
          <td><?= e($ba['kode_inventaris']) ?></td>
          <td><?= e($ba['nama_aset']) ?></td>
          <td><?= e($ba['area'] ?: '-') ?></td>
          <td class="c"><?= e($ba['tgl_perolehan'] ?: '-') ?></td>
          <td class="c"><?= (int)$ba['qty'] ?></td>
          <td class="r"><?= e($hargaTxt) ?></td>
          <td class="r"><?= e($totalTxt) ?></td>
          <td><?= nl2br(e($ba['keterangan'] ?: '-')) ?></td>
        </tr>
      </tbody>
    </table>

    <p class="doc-closing">
      Demikian Berita Acara ini kami buat dengan sebenarnya serta dapat dipertanggung jawabkan atas kebenarannya, kemudian ditutup dan ditanda tangani pada hari dan tanggal serta tempat seperti tersebut diatas.
    </p>

    <div class="date-line"><?= e($ba['kota']) ?>, <?= e($tglIndo) ?></div>

    <div class="sign-grid-top">
      <div>
        <div class="sign-role">Petugas,</div>
        <div class="sign-name"><?= e($ba['petugas_nama']) ?></div>
        <?php if (trim((string)$ba['petugas_jabatan']) !== ''): ?>
          <div class="sign-pos">(<?= e($ba['petugas_jabatan']) ?>)</div>
        <?php endif; ?>
      </div>
      <div>
        <div class="sign-role">Menyetujui,</div>
        <div class="sign-name"><?= e($ba['menyetujui_nama']) ?></div>
        <?php if (trim((string)$ba['menyetujui_jabatan']) !== ''): ?>
          <div class="sign-pos">(<?= e($ba['menyetujui_jabatan']) ?>)</div>
        <?php endif; ?>
      </div>
      <div>
        <div class="sign-role">Mengetahui,</div>
        <div class="sign-name"><?= e($ba['mengetahui1_nama']) ?></div>
        <?php if (trim((string)$ba['mengetahui1_jabatan']) !== ''): ?>
          <div class="sign-pos">(<?= e($ba['mengetahui1_jabatan']) ?>)</div>
        <?php endif; ?>
      </div>
    </div>

    <div class="sign-grid-bot">
      <div>
        <div class="sign-role">Mengetahui,</div>
        <div class="sign-name"><?= e($ba['mengetahui2_nama']) ?></div>
        <?php if (trim((string)$ba['mengetahui2_jabatan']) !== ''): ?>
          <div class="sign-pos">(<?= e($ba['mengetahui2_jabatan']) ?>)</div>
        <?php endif; ?>
      </div>
      <div>
        <div class="sign-role">Mengetahui,</div>
        <div class="sign-name"><?= e($ba['mengetahui3_nama']) ?></div>
        <?php if (trim((string)$ba['mengetahui3_jabatan']) !== ''): ?>
          <div class="sign-pos">(<?= e($ba['mengetahui3_jabatan']) ?>)</div>
        <?php endif; ?>
      </div>
    </div>
  </article>
  <?php if ($autoPrint): ?>
    <script>window.addEventListener('load', () => window.print());</script>
  <?php endif; ?>
</body>
</html>
    <?php
    exit;
}

// Halaman Arsip Berita Acara
$q = trim((string)($_GET['q'] ?? ''));
$jenisFilter = strtoupper(trim((string)($_GET['jenis'] ?? '')));
if (!in_array($jenisFilter, ['MASUK', 'PINDAH', 'KELUAR'], true)) {
    $jenisFilter = '';
}

$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(nomor_ba LIKE ? OR kode_inventaris LIKE ? OR nama_aset LIKE ? OR area LIKE ? OR keterangan LIKE ?)';
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if ($jenisFilter !== '') {
    $where[] = 'jenis = ?';
    $params[] = $jenisFilter;
}

$sql = 'SELECT * FROM berita_acara'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY id DESC';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$counts = $pdo->query("SELECT
    COUNT(*) AS total,
    COALESCE(SUM(CASE WHEN jenis = 'MASUK' THEN 1 ELSE 0 END), 0) AS masuk,
    COALESCE(SUM(CASE WHEN jenis = 'PINDAH' THEN 1 ELSE 0 END), 0) AS pindah,
    COALESCE(SUM(CASE WHEN jenis = 'KELUAR' THEN 1 ELSE 0 END), 0) AS keluar
    FROM berita_acara")->fetch() ?: [];

$baSetting = get_ba_setting($pdo);
$flash = flash_get();
$csrf = csrf_token();
$inputCls = 'w-full h-9 mt-1 px-3 text-[12.5px] bg-slate-50 focus:bg-white border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition';
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Berita Acara — <?= e($company) ?></title>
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
    @media (prefers-reduced-motion: no-preference) {
      .modal-open .modal-panel { animation: panelIn 180ms cubic-bezier(0.16, 1, 0.3, 1); }
      @keyframes panelIn {
        from { opacity: 0; transform: translateY(8px) scale(0.985); }
        to { opacity: 1; transform: translateY(0) scale(1); }
      }
    }
  </style>
</head>
<body class="text-slate-700 min-h-screen flex flex-col">

<header class="bg-white/95 backdrop-blur-md border-b border-slate-200/80 sticky top-0 z-30">
  <div class="max-w-[1280px] mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-3">
    <div class="flex items-center gap-2.5 sm:gap-3 min-w-0">
      <a href="index.php" title="Kembali ke daftar aset" aria-label="Kembali ke daftar aset"
         class="group inline-flex items-center justify-center sm:justify-start gap-1.5 h-9 w-9 sm:w-auto sm:px-3 rounded-lg bg-slate-50 hover:bg-tm-soft text-slate-600 hover:text-tm-navy border border-slate-200 hover:border-tm-cobalt/30 text-xs font-semibold transition shrink-0">
        <svg class="w-4 h-4 transition-transform duration-200 group-hover:-translate-x-0.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M15 19l-7-7 7-7"/></svg>
        <span class="hidden sm:inline">Kembali</span>
      </a>
      <div class="h-6 w-px bg-slate-200 shrink-0"></div>
      <a href="index.php" class="flex items-center gap-2.5 min-w-0">
        <img src="assets/tm_logo.png" alt="<?= e($company) ?>" data-company="<?= e($company) ?>" class="h-7 sm:h-8 w-auto object-contain shrink-0"
             onerror="this.replaceWith(Object.assign(document.createElement('span'),{className:'text-sm font-extrabold text-tm-navy tracking-tight whitespace-nowrap',textContent:this.dataset.company}))">
        <div class="hidden md:block h-6 w-px bg-slate-200 shrink-0"></div>
        <div class="hidden md:block min-w-0">
          <h1 class="font-bold text-[14px] text-slate-900 leading-tight truncate">Arsip Berita Acara</h1>
          <p class="text-[11.5px] text-slate-500 leading-tight truncate">Otomatis dari tambah, hapus &amp; pindah lokasi aset</p>
        </div>
      </a>
    </div>

    <div class="flex items-center gap-2 shrink-0">
      <?php if ($isAdmin): ?>
        <button type="button" onclick="openSettingModal()"
                class="inline-flex items-center gap-1.5 h-9 px-3 rounded-lg bg-tm-soft hover:bg-[#dfe9f8] text-tm-navy border border-tm-cobalt/25 text-xs font-semibold transition">
          <svg class="w-4 h-4 text-tm-cobalt" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
          <span>Pengaturan TTD</span>
        </button>
      <?php endif; ?>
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

<main class="max-w-[1280px] w-full mx-auto px-4 sm:px-6 lg:px-8 py-5 sm:py-6 space-y-4 flex-1">
  <nav aria-label="Breadcrumb" class="flex items-center gap-1.5 text-xs text-slate-500">
    <a href="index.php" class="hover:text-tm-navy font-medium transition">Daftar aset</a>
    <svg class="w-3.5 h-3.5 text-slate-300" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
    <span class="text-slate-800 font-semibold" aria-current="page">Berita Acara</span>
  </nav>

  <?php if ($flash): ?>
    <div id="flashAlert" role="status" class="flex items-center justify-between gap-3 px-4 py-3 rounded-xl border text-[13px] shadow-sm <?= $flash['type'] === 'success' ? 'bg-emerald-50 border-emerald-200 text-emerald-800' : 'bg-rose-50 border-rose-200 text-rose-800' ?>">
      <span class="font-medium"><?= e($flash['msg']) ?></span>
      <button type="button" onclick="document.getElementById('flashAlert')?.remove()" aria-label="Tutup notifikasi" class="opacity-60 hover:opacity-100 w-7 h-7 rounded-lg hover:bg-black/5 flex items-center justify-center text-lg leading-none">&times;</button>
    </div>
  <?php endif; ?>

  <!-- Ringkasan jumlah -->
  <section class="grid grid-cols-2 sm:grid-cols-4 gap-3">
    <?php
    $cards = [
        ['Semua', (int)($counts['total'] ?? 0), '', 'text-tm-navy', 'bg-tm-soft/80 border-tm-cobalt/30'],
        ['Masuk (Tambah)', (int)($counts['masuk'] ?? 0), 'MASUK', 'text-emerald-700', 'bg-emerald-50/80 border-emerald-300'],
        ['Pindah lokasi', (int)($counts['pindah'] ?? 0), 'PINDAH', 'text-amber-700', 'bg-amber-50/80 border-amber-300'],
        ['Keluar (Hapus)', (int)($counts['keluar'] ?? 0), 'KELUAR', 'text-rose-700', 'bg-rose-50/80 border-rose-300'],
    ];
    foreach ($cards as [$lbl, $val, $key, $numCls, $activeCls]):
        $active = $jenisFilter === $key;
        $url = 'berita_acara.php' . ($key !== '' ? '?jenis=' . $key : '');
    ?>
      <a href="<?= e($url) ?>" class="rounded-2xl border p-4 shadow-sheet transition <?= $active ? $activeCls : 'bg-white border-slate-200/90 hover:bg-slate-50' ?>">
        <div class="text-xs font-semibold text-slate-600"><?= e($lbl) ?></div>
        <div class="text-2xl font-bold mt-1 tabular-nums <?= $numCls ?>"><?= $val ?></div>
      </a>
    <?php endforeach; ?>
  </section>

  <!-- Tabel Arsip -->
  <section class="bg-white border border-slate-200/90 rounded-2xl shadow-sheet overflow-hidden">
    <div class="p-4 sm:px-5 border-b border-slate-200/80 bg-slate-50/50 flex flex-col sm:flex-row sm:items-end justify-between gap-3">
      <form method="get" action="berita_acara.php" class="flex flex-col sm:flex-row sm:items-end gap-2.5 flex-1">
        <div class="flex-1 min-w-0">
          <label for="ba_q" class="block text-[11.5px] font-medium text-slate-600 mb-1">Cari Berita Acara</label>
          <input type="text" id="ba_q" name="q" value="<?= e($q) ?>" placeholder="Nomor BA, kode aset, nama, area, keterangan"
                 class="w-full h-9 px-3 text-[13px] bg-white border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
        </div>
        <div class="sm:w-44">
          <label for="ba_jenis" class="block text-[11.5px] font-medium text-slate-600 mb-1">Jenis</label>
          <select id="ba_jenis" name="jenis" class="w-full h-9 px-2.5 text-[12.5px] bg-white border border-slate-200 rounded-lg focus:outline-none focus:ring-2 focus:ring-tm-cobalt/15 focus:border-tm-cobalt transition">
            <option value="">Semua jenis</option>
            <option value="MASUK" <?= $jenisFilter === 'MASUK' ? 'selected' : '' ?>>Masuk (Tambah)</option>
            <option value="PINDAH" <?= $jenisFilter === 'PINDAH' ? 'selected' : '' ?>>Pindah lokasi</option>
            <option value="KELUAR" <?= $jenisFilter === 'KELUAR' ? 'selected' : '' ?>>Keluar (Hapus)</option>
          </select>
        </div>
        <button type="submit" class="h-9 px-5 rounded-lg bg-tm-navy hover:bg-tm-navy-deep text-white text-xs font-semibold shadow-sm transition shrink-0">Terapkan</button>
        <?php if ($q !== '' || $jenisFilter !== ''): ?>
          <a href="berita_acara.php" class="inline-flex items-center justify-center h-9 px-3 text-xs font-semibold text-slate-500 hover:text-rose-600">Reset</a>
        <?php endif; ?>
      </form>
    </div>

    <div class="overflow-x-auto">
      <table class="w-full text-[12.5px] min-w-[920px] border-collapse">
        <thead class="bg-slate-50 text-slate-600 border-b border-slate-200/80 text-left">
          <tr>
            <th class="px-5 py-3 text-[11.5px] font-semibold">Nomor &amp; tanggal</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Jenis</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Aset</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Area</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold text-center">Qty</th>
            <th class="px-3 py-3 text-[11.5px] font-semibold">Keterangan</th>
            <th class="px-5 py-3 text-[11.5px] font-semibold text-right">Download</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php if (!$rows): ?>
            <tr>
              <td colspan="7" class="px-6 py-14 text-center">
                <p class="text-sm font-semibold text-slate-800">Belum ada Berita Acara</p>
                <p class="text-xs text-slate-500 mt-1">Berita Acara dibuat otomatis setiap kali Anda menambah aset, menghapus aset, atau memindahkan lokasi aset.</p>
              </td>
            </tr>
          <?php endif; ?>

          <?php foreach ($rows as $r):
            $meta = ba_jenis_meta((string)$r['jenis']);
          ?>
            <tr class="hover:bg-tm-soft/45 align-top transition-colors">
              <td class="px-5 py-3.5 whitespace-nowrap">
                <div class="font-bold text-slate-900 tabular-nums"><?= e($r['nomor_ba']) ?></div>
                <div class="text-[11px] text-slate-400 mt-0.5 tabular-nums"><?= e(ba_tanggal_indo((string)$r['tanggal'])) ?></div>
              </td>
              <td class="px-3 py-3.5 whitespace-nowrap">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold <?= $meta['badge_cls'] ?>">
                  <span class="w-1.5 h-1.5 rounded-full <?= $meta['dot_cls'] ?>"></span>
                  <?= e($meta['label']) ?>
                </span>
              </td>
              <td class="px-3 py-3.5 max-w-[230px]">
                <div class="font-bold text-tm-cobalt tabular-nums"><?= e($r['kode_inventaris']) ?></div>
                <div class="text-slate-700 text-[12px] mt-0.5"><?= e($r['nama_aset']) ?></div>
              </td>
              <td class="px-3 py-3.5 text-slate-600 max-w-[180px]"><?= e($r['area'] ?: '-') ?></td>
              <td class="px-3 py-3.5 text-center font-semibold tabular-nums"><?= (int)$r['qty'] ?></td>
              <td class="px-3 py-3.5 text-slate-600 max-w-[220px]">
                <div class="line-clamp-2"><?= e($r['keterangan'] ?: '-') ?></div>
                <?php if (!empty($r['dibuat_oleh'])): ?>
                  <div class="text-[10.5px] text-slate-400 mt-0.5">Oleh: <?= e($r['dibuat_oleh']) ?></div>
                <?php endif; ?>
              </td>
              <td class="px-5 py-3.5 text-right whitespace-nowrap">
                <div class="inline-flex items-center gap-1.5">
                  <a href="berita_acara.php?download=docx&amp;id=<?= (int)$r['id'] ?>"
                     class="inline-flex items-center h-8 px-2.5 rounded-md bg-tm-soft hover:bg-tm-navy text-tm-navy hover:text-white border border-tm-cobalt/25 hover:border-tm-navy text-[11.5px] font-semibold transition">
                    DOCX
                  </a>
                  <a href="berita_acara.php?download=pdf&amp;id=<?= (int)$r['id'] ?>" target="_blank"
                     class="inline-flex items-center h-8 px-2.5 rounded-md bg-white hover:bg-rose-600 text-rose-700 hover:text-white border border-slate-200 hover:border-rose-600 text-[11.5px] font-semibold transition">
                    PDF
                  </a>
                  <?php if ($isAdmin): ?>
                    <form method="post" action="berita_acara.php" class="inline" data-no="<?= e($r['nomor_ba']) ?>" onsubmit="return confirm('Hapus arsip ' + this.dataset.no + '?')">
                      <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                      <input type="hidden" name="action" value="delete_ba">
                      <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                      <button type="submit" title="Hapus arsip" aria-label="Hapus <?= e($r['nomor_ba']) ?>"
                              class="inline-flex items-center justify-center w-8 h-8 rounded-md text-slate-400 hover:bg-rose-50 hover:text-rose-600 transition">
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

<?php if ($isAdmin): ?>
<!-- Modal Pengaturan Penandatangan -->
<div id="settingModal" role="dialog" aria-modal="true" aria-labelledby="setModalTitle"
     class="hidden fixed inset-0 bg-slate-900/45 backdrop-blur-[2px] z-50 flex items-center justify-center p-4"
     onclick="if (event.target === this) closeSettingModal()">
  <form method="post" action="berita_acara.php" class="modal-panel bg-white rounded-2xl shadow-2xl w-full max-w-2xl overflow-hidden border border-slate-200 max-h-[92vh] flex flex-col">
    <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="save_setting">

    <div class="px-5 py-4 bg-tm-navy text-white flex justify-between items-center shrink-0">
      <div>
        <h2 id="setModalTitle" class="font-bold text-[15px] leading-tight">Pengaturan Berita Acara &amp; Penandatangan</h2>
        <p class="text-xs text-blue-200 mt-0.5">Berlaku untuk Berita Acara baru yang dibuat otomatis setelah disimpan</p>
      </div>
      <button type="button" onclick="closeSettingModal()" aria-label="Tutup dialog"
              class="w-8 h-8 rounded-lg text-blue-100 hover:text-white hover:bg-white/10 flex items-center justify-center text-xl leading-none transition">&times;</button>
    </div>

    <div class="p-5 space-y-4 text-xs overflow-y-auto">
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 pb-3 border-b border-slate-100">
        <div>
          <label for="s_kota" class="font-medium text-slate-600">Kota</label>
          <input id="s_kota" name="kota" required maxlength="80" value="<?= e($baSetting['kota']) ?>" class="<?= $inputCls ?>">
        </div>
        <div>
          <label for="s_kantor" class="font-medium text-slate-600">Nama Kantor / Lokasi Acara</label>
          <input id="s_kantor" name="kantor" required maxlength="120" value="<?= e($baSetting['kantor']) ?>" class="<?= $inputCls ?>">
        </div>
      </div>

      <?php
      $signFields = [
          ['petugas',     '1. Petugas',     $baSetting['petugas_nama'],     $baSetting['petugas_jabatan']],
          ['menyetujui',  '2. Menyetujui',  $baSetting['menyetujui_nama'],  $baSetting['menyetujui_jabatan']],
          ['mengetahui1', '3. Mengetahui 1', $baSetting['mengetahui1_nama'], $baSetting['mengetahui1_jabatan']],
          ['mengetahui2', '4. Mengetahui 2', $baSetting['mengetahui2_nama'], $baSetting['mengetahui2_jabatan']],
          ['mengetahui3', '5. Mengetahui 3', $baSetting['mengetahui3_nama'], $baSetting['mengetahui3_jabatan']],
      ];
      foreach ($signFields as [$prefix, $label, $namaVal, $jabVal]): ?>
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <div>
            <label for="s_<?= $prefix ?>_nama" class="font-medium text-slate-600"><?= e($label) ?> — Nama</label>
            <input id="s_<?= $prefix ?>_nama" name="<?= $prefix ?>_nama" required maxlength="100" value="<?= e($namaVal) ?>" class="<?= $inputCls ?>">
          </div>
          <div>
            <label for="s_<?= $prefix ?>_jab" class="font-medium text-slate-600">Jabatan (opsional)</label>
            <input id="s_<?= $prefix ?>_jab" name="<?= $prefix ?>_jabatan" maxlength="120" value="<?= e($jabVal) ?>" placeholder="Kosongkan jika tidak ditampilkan" class="<?= $inputCls ?>">
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="px-5 py-3.5 border-t border-slate-100 flex justify-end gap-2 bg-slate-50 shrink-0">
      <button type="button" onclick="closeSettingModal()" class="h-9 px-4 text-xs font-semibold text-slate-600 bg-white border border-slate-200 hover:bg-slate-200/70 rounded-lg transition">Batal</button>
      <button type="submit" class="h-9 px-5 text-xs bg-tm-navy hover:bg-tm-navy-deep text-white font-semibold rounded-lg shadow-sm transition">Simpan pengaturan</button>
    </div>
  </form>
</div>
<script>
function openSettingModal() {
  const m = document.getElementById('settingModal');
  m.classList.remove('hidden');
  m.classList.add('modal-open');
}
function closeSettingModal() {
  const m = document.getElementById('settingModal');
  m.classList.add('hidden');
  m.classList.remove('modal-open');
}
document.addEventListener('keydown', e => { if (e.key === 'Escape') closeSettingModal(); });
</script>
<?php endif; ?>

<footer class="max-w-[1280px] w-full mx-auto px-4 sm:px-6 lg:px-8 pb-7 pt-2 text-[11.5px] text-slate-500 flex flex-wrap justify-between gap-2">
  <span>&copy; <?= date('Y') ?> <?= e($company) ?>, <?= e($stiker['subjudul']) ?></span>
  <a href="index.php" class="hover:text-tm-cobalt">Kembali ke daftar</a>
</footer>
</body>
</html>
