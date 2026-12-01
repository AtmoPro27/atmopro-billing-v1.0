<?php
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../config/database.php';

$pdo = Database::getInstance()->getConnection();
$id = (int)($_GET['id'] ?? 0);

$stmt = $pdo->prepare("SELECT * FROM zakat_pengeluaran WHERE id = ?");
$stmt->execute([$id]);
$data = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$data) {
    header('Location: zakat.php?error=' . urlencode('Data penyaluran tidak ditemukan.'));
    exit;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $keterangan = trim($_POST['keterangan'] ?? '');
    $jumlah = preg_replace('/\D/', '', $_POST['jumlah'] ?? '');
    $tanggal = $_POST['tanggal'] ?? '';

    if ($keterangan === '' || (float)$jumlah <= 0 ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
        $error = 'Lengkapi data dengan benar. Jumlah harus lebih dari nol.';
    } else {
        $stmt = $pdo->prepare("UPDATE zakat_pengeluaran SET keterangan = ?, jumlah = ?, tanggal = ? WHERE id = ?");
        $stmt->execute([$keterangan, $jumlah, $tanggal, $id]);
        header('Location: zakat.php?success=' . urlencode('Penyaluran zakat berhasil diperbarui.'));
        exit;
    }
}

include '../../includes/header.php';
?>
<div class="card">
    <div class="card-header bg-warning"><i class="fas fa-edit"></i> Edit Penyaluran Zakat</div>
    <div class="card-body">
        <?php if ($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>
        <form method="POST">
            <div class="form-group">
                <label>Tanggal</label>
                <input type="date" name="tanggal" class="form-control" value="<?= htmlspecialchars($_POST['tanggal'] ?? $data['tanggal']) ?>" required>
            </div>
            <div class="form-group">
                <label>Keterangan / Penerima</label>
                <input type="text" name="keterangan" class="form-control" value="<?= htmlspecialchars($_POST['keterangan'] ?? $data['keterangan']) ?>" required>
            </div>
            <div class="form-group">
                <label>Jumlah (Rp)</label>
                <input type="number" name="jumlah" class="form-control" min="1" step="1" value="<?= htmlspecialchars($_POST['jumlah'] ?? (string)(int)$data['jumlah']) ?>" required>
            </div>
            <button class="btn btn-warning"><i class="fas fa-save"></i> Update</button>
            <a href="zakat.php" class="btn btn-secondary">Batal</a>
        </form>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>
