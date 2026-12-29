<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/ba_helper.php';
require_role('ADMIN');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_verify();
$id = (int)($_POST['id'] ?? 0);

if ($id > 0) {
    $pdo = db();
    $row = ba_asset_with_lokasi($pdo, $id);
    if ($row) {
        $pdo->prepare('DELETE FROM aset_inventaris WHERE id = ?')->execute([$id]);
        $ba = ba_create_from_asset($pdo, 'KELUAR', $row);
        $msg = 'Aset ' . $row['kode_inventaris'] . ' berhasil dihapus.';
        if ($ba) {
            $msg .= ' Berita Acara ' . $ba['nomor_ba'] . ' telah dibuat.';
        }
        flash_set('success', $msg);
    } else {
        flash_set('error', 'Data aset tidak ditemukan.');
    }
}

header('Location: index.php');
exit;
