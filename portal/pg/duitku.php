<?php
/**
 * Handler Duitku Payment Gateway
 * 
 * Dokumentasi: https://docs.duitku.com/api/
 * 
 * Variable yang tersedia dari bayar_online.php:
 * - $pdo, $invoice, $pg
 * - $_SESSION['pelanggan_kode'], $_SESSION['pelanggan_nama'], $_SESSION['pelanggan_telp']
 */

// Ambil credential Duitku
$merchant_code = $pg['merchant_id'];
$api_key = $pg['api_key'];
$environment = $pg['environment'] ?? '';

if (
    empty($merchant_code) ||
    empty($api_key) ||
    !in_array($environment, ['production', 'sandbox'], true)
) {
    header("Location: ../tagihan.php?error=pg_not_configured");
    exit();
}

// Tentukan URL API Duitku
$api_url = ($environment === 'production')
    ? 'https://passport.duitku.com/webapi/api/merchant/v2/inquiry'
    : 'https://sandbox.duitku.com/webapi/api/merchant/v2/inquiry';

// Data transaksi
$payment_amount = (int)$invoice['jumlah'];
$payment_method = $_SESSION['payment_method'] ?? 'A1';
$merchant_order_id = $invoice['no_invoice'];
$product_details = 'Tagihan Internet - ' . $invoice['no_invoice'];
$email = 'atmopro2@gmail.com'; // email kontak pembayaran
$phoneNumber = $_SESSION['pelanggan_telp'] ?? '628000000000';
$customerVaName = $_SESSION['pelanggan_nama'] ?? 'Pelanggan';
$callbackUrl = BASE_URL . '/api/duitku_callback.php';
$returnUrl = BASE_URL . '/portal/dashboard.php';
$expiryPeriod = 1440; // 24 jam

// Validasi metode berdasarkan daftar terbaru dari API Duitku.
require_once __DIR__ . '/../../includes/duitku_methods.php';

$methodResult = duitkuGetPaymentMethods($pg, $payment_amount);

if (!$methodResult['ok']) {
    header("Location: ../tagihan.php?error=methods_unavailable");
    exit();
}

$allowed_methods = array_column($methodResult['methods'], 'paymentMethod');

if (!in_array($payment_method, $allowed_methods, true)) {
    header("Location: ../tagihan.php?error=invalid_payment_method");
    exit();
}

// Tandai invoice sebelum inquiry agar callback tidak mendahului penandaan.
// Hanya invoice pending tanpa metode pembayaran yang boleh memulai transaksi.
// Ini juga mencegah inquiry ganda dari klik atau refresh berulang.
$stmt_mark = $pdo->prepare(
    "UPDATE invoice
     SET metode_bayar = 'PAYMENT GATEWAY'
     WHERE id = ?
       AND pelanggan_id = ?
       AND status = 'pending'
       AND metode_bayar IS NULL"
);
$stmt_mark->execute([
    $invoice['id'],
    $invoice['pelanggan_id']
]);

if ($stmt_mark->rowCount() !== 1) {
    header("Location: ../tagihan.php?error=invoice_not_available_for_gateway");
    exit();
}

// Signature Duitku API v2: HMAC-SHA256
$string_to_sign = $merchant_code . $merchant_order_id . $payment_amount;
$signature = hash_hmac('sha256', $string_to_sign, $api_key);

// Susun parameter
$params = [
    'merchantCode' => $merchant_code,
    'paymentAmount' => $payment_amount,
    'paymentMethod' => $payment_method,
    'merchantOrderId' => $merchant_order_id,
    'productDetails' => $product_details,
    'email' => $email,
    'phoneNumber' => $phoneNumber,
    'customerVaName' => $customerVaName,
    'callbackUrl' => $callbackUrl,
    'returnUrl' => $returnUrl,
    'signature' => $signature,
    'expiryPeriod' => $expiryPeriod,
];

// Request ke API Duitku
$ch = curl_init($api_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($params),
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_TIMEOUT => 30,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
]);

$response = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_error = curl_error($ch);
curl_close($ch);

// Log untuk debugging
$log_dir = __DIR__ . '/../../logs';
if (!is_dir($log_dir)) {
    @mkdir($log_dir, 0755, true);
}
$log_params = $params;
foreach (['signature', 'email', 'phoneNumber', 'customerVaName'] as $sensitive_field) {
    if (array_key_exists($sensitive_field, $log_params)) {
        $log_params[$sensitive_field] = '[REDACTED]';
    }
}

$log_response = json_decode((string)$response, true);
if (is_array($log_response)) {
    foreach (['paymentUrl', 'vaNumber', 'qrString', 'appUrl', 'AppUrl'] as $sensitive_field) {
        unset($log_response[$sensitive_field]);
    }
    $log_response = json_encode($log_response);
} else {
    $log_response = '[NON-JSON RESPONSE OMITTED]';
}

@file_put_contents($log_dir . '/duitku_request.log',
    date('[Y-m-d H:i:s]') . ' REQUEST: ' . json_encode($log_params) . PHP_EOL .
    date('[Y-m-d H:i:s]') . ' HTTP: ' . $http_code . PHP_EOL .
    date('[Y-m-d H:i:s]') . ' ERROR: ' . $curl_error . PHP_EOL .
    date('[Y-m-d H:i:s]') . ' RESPONSE: ' . $log_response . PHP_EOL . PHP_EOL,
    FILE_APPEND | LOCK_EX);

// Gangguan koneksi: hasil inquiry belum pasti.
// Penanda PAYMENT GATEWAY sengaja dipertahankan untuk mengantisipasi
// transaksi yang mungkin sudah diterima Duitku.
if ($curl_error) {
    header("Location: ../tagihan.php?error=duitku_connection_uncertain");
    exit();
}

// HTTP 4xx berarti request ditolak oleh endpoint.
// Penanda boleh dilepas agar invoice dapat dicoba kembali.
if ($http_code >= 400 && $http_code < 500) {
    $stmt_reset = $pdo->prepare(
        "UPDATE invoice
         SET metode_bayar = NULL
         WHERE id = ?
           AND status = 'pending'
           AND metode_bayar = 'PAYMENT GATEWAY'"
    );
    $stmt_reset->execute([$invoice['id']]);

    header("Location: ../tagihan.php?error=duitku_request_rejected");
    exit();
}

// Respons selain HTTP 200 tidak dianggap berhasil.
// Untuk HTTP 5xx atau respons tidak terduga, penanda tetap dipertahankan.
$result = json_decode($response, true);
$payment_url = is_array($result) ? ($result['paymentUrl'] ?? '') : '';
$url_parts = is_string($payment_url) ? parse_url($payment_url) : false;
$payment_host = is_array($url_parts)
    ? strtolower($url_parts['host'] ?? '')
    : '';

$host_is_duitku = (
    $payment_host === 'duitku.com' ||
    (
        strlen($payment_host) > strlen('.duitku.com') &&
        substr($payment_host, -strlen('.duitku.com')) === '.duitku.com'
    )
);

$valid_payment_url = (
    is_string($payment_url) &&
    filter_var($payment_url, FILTER_VALIDATE_URL) &&
    is_array($url_parts) &&
    strtolower($url_parts['scheme'] ?? '') === 'https' &&
    $host_is_duitku &&
    empty($url_parts['user']) &&
    empty($url_parts['pass'])
);

$response_merchant = is_array($result)
    ? (string)($result['merchantCode'] ?? '')
    : '';
$response_status = is_array($result)
    ? (string)($result['statusCode'] ?? '')
    : '';

if (
    $http_code === 200 &&
    $response_status === '00' &&
    $response_merchant !== '' &&
    hash_equals($merchant_code, $response_merchant) &&
    $valid_payment_url
) {
    header("Location: " . $payment_url);
    exit();
}

header("Location: ../tagihan.php?error=duitku_response_uncertain");
exit();
