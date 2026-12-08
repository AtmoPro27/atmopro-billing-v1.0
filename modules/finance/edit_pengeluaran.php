<?php
require_once __DIR__ . '/../../includes/auth_check.php';

include '../../includes/header.php';

$id = $_GET['id'] ?? 0;

try {
    require_once __DIR__ . "/../../config/database.php";
    $pdo = Database::getInstance()->getConnection();
    
    $stmt = $pdo->prepare("SELECT * FROM pengeluaran WHERE id = ?");
    $stmt->execute([$id]);
    $data = $stmt->fetch();
    
    if (!$data) {
        echo '<div class="alert alert-danger">Data tidak ditemukan</div>';
        include '../../includes/footer.php';
        exit();
    }
    
    if ($_SERVER['REQUEST_METHOD'] == 'POST') {
        $jenis = $_POST['jenis'];
        $keterangan = $_POST['keterangan'];
        $jumlah = str_replace(['.', ','], '', $_POST['jumlah']);
        $tanggal = $_POST['tanggal'];
        
        $colCheck = $pdo->query("SHOW COLUMNS FROM pengeluaran LIKE 'bukti_belanja'")->fetch();
        if (!$colCheck) $pdo->exec("ALTER TABLE pengeluaran ADD COLUMN bukti_belanja VARCHAR(255) NULL AFTER tanggal");
        $buktiPath = $data['bukti_belanja'] ?? null;
        if (!empty($_FILES['bukti_belanja']['name']) && $_FILES['bukti_belanja']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['bukti_belanja']['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'pdf'], true)) throw new Exception('Format file harus JPG, PNG, WEBP, atau PDF.');
            $dir = __DIR__ . '/../../uploads/bukti_belanja/';
            if (!is_dir($dir)) mkdir($dir, 0755, true);
            $fn = 'nota_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
            if (move_uploaded_file($_FILES['bukti_belanja']['tmp_name'], $dir . $fn)) $buktiPath = 'uploads/bukti_belanja/' . $fn;
        }
        if (empty($buktiPath) && $jenis !== 'psb') throw new Exception('Bukti belanja wajib diunggah untuk kategori selain PSB!');
        $stmt = $pdo->prepare("UPDATE pengeluaran SET jenis = ?, keterangan = ?, jumlah = ?, tanggal = ?, bukti_belanja = ? WHERE id = ?");
        $stmt->execute([$jenis, $keterangan, $jumlah, $tanggal, $buktiPath, $id]);
        $data['bukti_belanja'] = $buktiPath;
        
        echo '<div class="alert alert-success">Data berhasil diupdate! <a href="pengeluaran.php">Kembali</a></div>';
    }
} catch(Exception $e) {
    echo '<div class="alert alert-danger">Error: ' . $e->getMessage() . '</div>';
}
?>

<div class="card">
    <div class="card-header bg-warning text-dark">
        <i class="fas fa-edit"></i> Edit Pengeluaran
    </div>
    <div class="card-body">
        <form method="POST" enctype="multipart/form-data">
            <div class="mb-3">
                <label class="form-label">Jenis</label>
                <select name="jenis" class="form-select" required>
                    <option value="rutin" <?= $data['jenis'] == 'rutin' ? 'selected' : '' ?>>Rutin</option>
                    <option value="maintenance" <?= $data['jenis'] == 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                    <option value="bagi_hasil" <?= $data['jenis'] == 'bagi_hasil' ? 'selected' : '' ?>>Bagi Hasil</option>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label">Keterangan</label>
                <input type="text" name="keterangan" class="form-control" value="<?= htmlspecialchars($data['keterangan']) ?>">
            </div>
            <div class="mb-3">
                <label class="form-label">Jumlah (Rp)</label>
                <input type="text" name="jumlah" class="form-control" value="<?= number_format($data['jumlah'], 0, ',', '.') ?>" required>
            </div>
            <div class="mb-3">
                <label class="form-label">Tanggal</label>
                <input type="date" name="tanggal" class="form-control" value="<?= date('Y-m-d', strtotime($data['tanggal'])) ?>" required>
            </div>
            <div class="mb-3"><label class="form-label fw-bold">Bukti Belanja / Foto Nota <span class="text-danger">* (Wajib)</span></label><?php if (!empty($data['bukti_belanja'])): ?><div class="mb-2"><a href="/<?= htmlspecialchars($data['bukti_belanja']) ?>" target="_blank" class="btn btn-sm btn-info text-white"><i class="fas fa-eye"></i> Lihat Bukti Tersimpan</a></div><?php endif; ?><input type="file" name="bukti_belanja" class="form-control" accept="image/*,.pdf" <?= empty($data['bukti_belanja']) ? 'required' : '' ?>></div><button type="submit" class="btn btn-warning"><i class="fas fa-save"></i> Update</button>
            <a href="pengeluaran.php" class="btn btn-secondary">Batal</a>
        </form>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
