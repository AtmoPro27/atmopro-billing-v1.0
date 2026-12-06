<?php
session_start();
if (!isset($_SESSION['portal_login'])) {
    header("Location: login.php");
    exit();
}

require_once '../config/database.php';
$pdo = Database::getInstance()->getConnection();

$id_invoice = (int)($_GET['id'] ?? 0);
if (!$id_invoice) {
    header("Location: tagihan.php");
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM invoice WHERE id = ? AND pelanggan_id = ?");
$stmt->execute([$id_invoice, $_SESSION['pelanggan_id']]);
$invoice = $stmt->fetch();

if (!$invoice) {
    header("Location: tagihan.php");
    exit();
}

// Ambil metode pembayaran langsung dari API Duitku.
$stmt_pg = $pdo->prepare("SELECT * FROM payment_gateway WHERE name = 'Duitku' LIMIT 1");
$stmt_pg->execute();
$pg = $stmt_pg->fetch(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/duitku_methods.php';

$gatewayActive = $pg && (int)$pg['is_active'] === 1;
$methodResult = $pg
    ? duitkuGetPaymentMethods($pg, (int)$invoice['jumlah'])
    : ['ok' => false, 'methods' => []];

$paymentMethods = $methodResult['methods'];

include '../includes/header_portal.php';
?>

<div class="container mt-4">
    <div class="card">
        <div class="card-header bg-success text-white">
            <i class="fas fa-credit-card"></i> Pilih Metode Pembayaran
        </div>
        <div class="card-body">
            <div class="alert alert-info">
                <strong>Invoice: <?= htmlspecialchars($invoice['no_invoice']) ?></strong><br>
                Jumlah: Rp <?= number_format($invoice['jumlah'], 0, ',', '.') ?>
            </div>

            <form action="bayar_online.php" method="GET">
                <input type="hidden" name="id" value="<?= $invoice['id'] ?>">

                <div class="mb-3">
                    <label class="form-label">Pilih Metode:</label>
                    <select name="metode" class="form-control" required>
                        <option value="">-- Pilih Metode --</option>

                        <?php if ($methodResult['ok']): ?>
                            <optgroup label="Metode tersedia di Duitku">
                                <?php foreach ($paymentMethods as $method): ?>
                                    <?php
                                    $code = $method['paymentMethod'] ?? '';
                                    $name = $method['paymentName'] ?? $code;
                                    $fee = $method['totalFee'] ?? '0';
                                    if ($code === '') continue;
                                    ?>
                                    <option value="<?= htmlspecialchars($code) ?>">
                                        <?= htmlspecialchars($name) ?> - Biaya Rp <?= number_format((float)$fee, 0, ',', '.') ?>
                                    </option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endif; ?>
                    </select>
                </div>

                <?php if (!$methodResult['ok']): ?>
                    <div class="alert alert-danger">Daftar metode pembayaran Duitku tidak dapat diambil. Silakan coba lagi nanti.</div>
                <?php elseif (empty($paymentMethods)): ?>
                    <div class="alert alert-warning">Belum ada metode pembayaran Duitku yang tersedia.</div>
                <?php elseif (!$gatewayActive): ?>
                    <div class="alert alert-warning">Pembayaran Duitku sementara belum diaktifkan.</div>
                <?php endif; ?>

                <div class="d-flex justify-content-between align-items-center mt-4">
                    <a href="tagihan.php" class="btn btn-secondary px-4"><i class="fas fa-times"></i> Batal</a>
                    <button type="submit" class="btn btn-success px-4"
                        <?= (!$methodResult['ok'] || !$gatewayActive || empty($paymentMethods)) ? 'disabled' : '' ?>>
                        <i class="fas fa-arrow-right"></i> Lanjut Bayar
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php include '../includes/footer_portal.php'; ?>
