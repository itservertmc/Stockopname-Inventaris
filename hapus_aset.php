<?php
require_once __DIR__ . '/config.php';
require_role('ADMIN');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_verify();
$id = (int)($_POST['id'] ?? 0);

if ($id > 0) {
    $pdo = db();
    $st = $pdo->prepare('SELECT kode_inventaris FROM aset_inventaris WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if ($row) {
        $pdo->prepare('DELETE FROM aset_inventaris WHERE id = ?')->execute([$id]);
        flash_set('success', 'Aset ' . $row['kode_inventaris'] . ' berhasil dihapus.');
    } else {
        flash_set('error', 'Data aset tidak ditemukan.');
    }
}

header('Location: index.php');
exit;
