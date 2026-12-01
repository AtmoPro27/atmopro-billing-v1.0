<?php
require_once __DIR__ . '/../../includes/auth_check.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: zakat.php');
    exit;
}

require_once __DIR__ . '/../../config/database.php';
$pdo = Database::getInstance()->getConnection();
$id = (int)($_POST['id'] ?? 0);

if ($id <= 0) {
    header('Location: zakat.php?error=' . urlencode('ID tidak valid.'));
    exit;
}

$stmt = $pdo->prepare("DELETE FROM zakat_pengeluaran WHERE id = ?");
$stmt->execute([$id]);

header('Location: zakat.php?success=' . urlencode(
    $stmt->rowCount() ? 'Penyaluran zakat berhasil dihapus.' : 'Data tidak ditemukan.'
));
exit;
