<?php
session_start();

if (!isset($_SESSION['portal_login'])) {
    header("Location: login.php");
    exit();
}

require_once '../config/database.php';
$pdo = Database::getInstance()->getConnection();

$id_invoice = (int)($_GET['id'] ?? 0);
$metode = strtoupper(trim($_GET['metode'] ?? ''));

if ($id_invoice <= 0) {
    header("Location: tagihan.php?error=invalid_invoice");
    exit();
}

// Ambil invoice milik pelanggan yang sedang login.
$stmt = $pdo->prepare(
    "SELECT * FROM invoice WHERE id = ? AND pelanggan_id = ? LIMIT 1"
);
$stmt->execute([$id_invoice, $_SESSION['pelanggan_id']]);
$invoice = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$invoice) {
    header("Location: tagihan.php?error=invoice_not_found");
    exit();
}

// Hanya invoice pending yang boleh dibayar.
if ($invoice['status'] !== 'pending') {
    header("Location: tagihan.php?error=invoice_not_available");
    exit();
}

// Invoice yang sudah memiliki metode pembayaran tidak boleh dialihkan.
if ($invoice['metode_bayar'] !== null) {
    header("Location: tagihan.php?error=payment_method_already_set");
    exit();
}

// Jika metode belum dipilih, arahkan ke halaman pilihan.
if ($metode === '') {
    header("Location: pilih_metode.php?id=" . $id_invoice);
    exit();
}

// Pastikan gateway yang aktif memang Duitku.
$stmt_pg = $pdo->prepare(
    "SELECT * FROM payment_gateway
     WHERE name = 'Duitku' AND is_active = 1
     LIMIT 1"
);
$stmt_pg->execute();
$pg = $stmt_pg->fetch(PDO::FETCH_ASSOC);

if (!$pg) {
    header("Location: tagihan.php?error=pg_inactive");
    exit();
}

// Validasi metode berdasarkan daftar terbaru dari API Duitku.
require_once __DIR__ . '/../includes/duitku_methods.php';

$methodResult = duitkuGetPaymentMethods($pg, (int)$invoice['jumlah']);

if (!$methodResult['ok']) {
    header("Location: pilih_metode.php?id=" . $id_invoice . "&error=methods_unavailable");
    exit();
}

$allowed_methods = array_column($methodResult['methods'], 'paymentMethod');

if (!in_array($metode, $allowed_methods, true)) {
    header("Location: pilih_metode.php?id=" . $id_invoice . "&error=invalid_payment_method");
    exit();
}

// Simpan metode setelah seluruh validasi berhasil.
$_SESSION['payment_method'] = $metode;

// Catat aktivitas mulai pembayaran.
require_once __DIR__ . '/../includes/activity_logger.php';

logActivity($pdo, 'PORTAL_PAY_START', [
    'pelanggan_id' => $_SESSION['pelanggan_id'],
    'id_pelanggan' => $_SESSION['pelanggan_kode'] ?? null,
    'details' => 'Mulai bayar invoice ' . $invoice['no_invoice'] .
                 ' (metode: ' . $metode . ')',
]);

// Handler aktif tetap dipanggil melalui file .php.
$handler = __DIR__ . '/pg/duitku.php';

if (!is_file($handler)) {
    http_response_code(500);
    exit('Payment gateway Duitku belum tersedia.');
}

include $handler;
