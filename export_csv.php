<?php
declare(strict_types=1);
require __DIR__ . '/config.php';
require_login();

$pdo = db();

// Filter identik dengan index.php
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

$sql = 'SELECT a.kode_inventaris,
               a.kode_program,
               a.status_kode,
               a.entitas,
               a.nama_aset,
               k.nama_kategori AS kategori,
               a.merk,
               a.tipe,
               a.processor,
               a.ram,
               a.storage,
               a.tanggal_beli,
               a.harga,
               l.kode_lokasi,
               a.pemakai,
               a.qty_lapangan,
               a.qty_catatan,
               a.selisih,
               a.kondisi,
               a.catatan_it,
               a.keputusan,
               a.status_opname,
               a.tanggal_opname_terakhir
        FROM aset_inventaris a
        LEFT JOIN kategori_aset k ON k.id = a.kategori_id
        LEFT JOIN lokasi_cabang l ON l.id = a.lokasi_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY FIELD(a.entitas, "INVE", "PT", "CV", "SN", "BLM"), a.kode_inventaris ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

function csv_safe($value): string
{
    $str = (string)($value ?? '');
    if ($str === '' || is_numeric($str)) {
        return $str;
    }
    $first = $str[0];
    if ($first === '=' || $first === '+' || $first === '@' || $first === "\t" || $first === "\r" || ($first === '-' && strlen($str) > 1)) {
        return "'" . $str;
    }
    return $str;
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

$filename = 'inventaris-it-' . date('Ymd-His') . '.csv';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");

$headers = [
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
    'selisih',
    'kondisi',
    'catatan_it',
    'keputusan',
    'status_opname',
    'tanggal_opname_terakhir',
];
fputcsv($out, $headers, ',', '"', '\\');

while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $line = [];
    foreach ($headers as $col) {
        $line[] = csv_safe($row[$col] ?? '');
    }
    fputcsv($out, $line, ',', '"', '\\');
}

fclose($out);
exit;