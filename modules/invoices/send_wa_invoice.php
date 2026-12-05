<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/wa_notification.php';

$pdo = Database::getInstance()->getConnection();

$invoice_id = $_POST['invoice_id'] ?? '';
$phone = $_POST['phone'] ?? '';
$message = $_POST['message'] ?? '';

if (empty($invoice_id) && empty($phone)) {
    echo json_encode(['success' => false, 'message' => 'Invoice ID atau nomor WA wajib diisi']);
    exit;
}

try {
    $invoice = null;
    if (!empty($invoice_id)) {
        $stmt = $pdo->prepare("
            SELECT i.*, p.nama_lengkap, p.id_pelanggan, p.no_telepon
            FROM invoice i
            JOIN pelanggan p ON i.pelanggan_id = p.id
            WHERE i.id = ? OR i.no_invoice = ?
            LIMIT 1
        ");
        $stmt->execute([$invoice_id, $invoice_id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) {
            echo json_encode(['success' => false, 'message' => 'Invoice tidak ditemukan']);
            exit;
        }
        if (empty($phone)) $phone = $invoice['no_telepon'];
    }

    if (empty($phone)) {
        echo json_encode(['success' => false, 'message' => 'Nomor WA kosong']);
        exit;
    }

    // Kalau message kosong, pakai template
    if (empty($message)) {
        $stmt = $pdo->query("SELECT template_message FROM wa_templates WHERE template_name = 'invoice_paid'");
        $template = $stmt->fetchColumn();
        if ($invoice && $template) {
            $stmt = $pdo->prepare("SELECT value FROM pengaturan WHERE key_setting = ?");
            $stmt->execute(["company_name"]); $company_name = $stmt->fetchColumn();
            $stmt->execute(["company_tagline"]); $tagline = $stmt->fetchColumn();
            $stmt->execute(["wa_number"]); $wa_number = $stmt->fetchColumn();

            // Ambil SEMUA kasir aktif
            $stmt_wa_kasir = $pdo->query("SELECT phone FROM users WHERE role = 'kasir' AND is_active = 1 AND phone IS NOT NULL AND phone != ''");
            $wa_kasir_list = $stmt_wa_kasir->fetchAll(PDO::FETCH_COLUMN);
            $no_wa_kasir = !empty($wa_kasir_list) ? implode(' / ', $wa_kasir_list) : ($wa_number ?: '-');

            // Ambil SEMUA teknisi aktif
            $stmt_wa_teknisi = $pdo->query("SELECT phone FROM users WHERE role = 'teknisi' AND is_active = 1 AND phone IS NOT NULL AND phone != ''");
            $wa_teknisi_list = $stmt_wa_teknisi->fetchAll(PDO::FETCH_COLUMN);
            $no_wa_teknisi = !empty($wa_teknisi_list) ? implode(' / ', $wa_teknisi_list) : '-';

            $data = [
                "company_name" => $company_name ?: "Billing System",
                "customer_name" => $invoice["nama_lengkap"],
                "customer_id" => $invoice["id_pelanggan"],
                "invoice_no" => $invoice["no_invoice"],
                "invoice_date" => date("d-m-Y", strtotime($invoice["tgl_terbit"])),
                "due_date" => date("d-m-Y", strtotime($invoice["tgl_jatuh_tempo"])),
                "amount" => "Rp " . number_format($invoice["jumlah"], 0, ",", "."),
                "payment_date" => date("d-m-Y H:i", strtotime($invoice["tgl_bayar"])),
                "portal_url" => BASE_URL . "/portal",
                "wa_kasir" => $no_wa_kasir,
                "wa_teknisi" => $no_wa_teknisi,
                "tagline" => $tagline ?: "HIGH SPEED INTERNET CONNECTION",
                "metode_bayar" => $invoice['metode_bayar'] ?: '-',
                "paid_by" => $invoice['paid_by'] ?: '-'
            ];
            $message = $template;
            foreach ($data as $key => $value) {
                $message = str_replace("{" . $key . "}", $value, $message);
            }
        }
    }

    if (empty($message)) {
        $message = "KONFIRMASI PEMBAYARAN\n\nInvoice telah lunas.\n\nTerima kasih.\n\n*" . strtoupper($company_name ?: "Billing System") . "*";
    }

    $result = sendWANotification($pdo, $phone, $message, 'invoice');

    echo json_encode([
        'success' => $result['success'] ?? false,
        'message' => $result['message'] ?? 'Gagal',
        'phone' => $phone,
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
