<?php
/**
 * Duitku Callback Handler
 * Menggunakan HMAC-SHA256 sesuai Duitku API v2.
 */

require_once __DIR__ . '/../config/database.php';

$pdo = Database::getInstance()->getConnection();

$log_dir = __DIR__ . '/../logs';

if (!is_dir($log_dir)) {
    @mkdir($log_dir, 0755, true);
}

$log = function ($message) use ($log_dir) {
    @file_put_contents(
        $log_dir . '/duitku_callback.log',
        date('[Y-m-d H:i:s] ') . $message . PHP_EOL,
        FILE_APPEND | LOCK_EX
    );
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);

if (!is_array($data)) {
    $data = $_POST;
}

if (!is_array($data) || !$data) {
    http_response_code(400);
    exit('Invalid data');
}

$merchant_code = (string)($data['merchantCode'] ?? '');
$amount = (string)($data['amount'] ?? '');
$merchant_order_id = (string)($data['merchantOrderId'] ?? '');
$signature = (string)($data['signature'] ?? '');
$result_code = (string)($data['resultCode'] ?? '');
$reference = (string)($data['reference'] ?? '');

if (
    $merchant_code === '' ||
    $amount === '' ||
    $merchant_order_id === '' ||
    $signature === '' ||
    $result_code === '' ||
    !is_numeric($amount) ||
    (float)$amount <= 0
) {
    http_response_code(400);
    exit('Missing or invalid callback data');
}

try {
    // Ambil konfigurasi Duitku aktif.
    $stmt_pg = $pdo->prepare(
        "SELECT api_key, merchant_id
         FROM payment_gateway
         WHERE name = 'Duitku'
         LIMIT 1"
    );
    $stmt_pg->execute();
    $pg = $stmt_pg->fetch(PDO::FETCH_ASSOC);

    if (!$pg || empty($pg['api_key']) || empty($pg['merchant_id'])) {
        http_response_code(500);
        exit('Payment gateway not configured');
    }

    // Validasi Merchant Code.
    if (!hash_equals((string)$pg['merchant_id'], $merchant_code)) {
        $log('REJECTED: merchant code mismatch');
        http_response_code(403);
        exit('Invalid merchant');
    }

    // Signature HMAC-SHA256 sesuai dokumentasi Duitku API v2.
    $string_to_sign = $merchant_code . $amount . $merchant_order_id;
    $hmac_signature = hash_hmac(
        'sha256',
        $string_to_sign,
        $pg['api_key']
    );

    // Hanya menerima signature HMAC-SHA256 terbaru.
    if (!hash_equals($hmac_signature, $signature)) {
        $log('REJECTED: invalid signature, invoice=' . $merchant_order_id);
        http_response_code(403);
        exit('Invalid signature');
    }

    // Proses invoice secara atomik agar callback ganda tidak
    // memperpanjang jatuh tempo lebih dari satu kali.
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT id, pelanggan_id, jumlah, status, metode_bayar
         FROM invoice
         WHERE no_invoice = ?
         LIMIT 1
         FOR UPDATE"
    );
    $stmt->execute([$merchant_order_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        $pdo->rollBack();
        $log('INVOICE NOT FOUND: ' . $merchant_order_id);
        http_response_code(404);
        exit('Invoice not found');
    }

    // Callback hanya boleh memproses invoice yang dimulai melalui Duitku.
    if ($invoice['metode_bayar'] !== 'PAYMENT GATEWAY') {
        $pdo->rollBack();
        $log('REJECTED: invoice is not marked as gateway, invoice=' . $merchant_order_id);
        http_response_code(403);
        exit('Invoice not assigned to payment gateway');
    }

    // Nominal harus sama dengan nominal yang dikirim saat inquiry.
    $expected_amount = (int)$invoice['jumlah'];

    if ((float)$amount != (float)$expected_amount) {
        $pdo->rollBack();
        $log('REJECTED: amount mismatch, invoice=' . $merchant_order_id);
        http_response_code(400);
        exit('Invalid amount');
    }

    // Callback gagal atau pending tidak mengubah tagihan.
    if ($result_code !== '00') {
        $pdo->commit();
        $log('NOT PAID: invoice=' . $merchant_order_id .
             ' resultCode=' . $result_code);
        http_response_code(200);
        exit('OK');
    }

    // Callback sukses yang dikirim ulang tidak diproses dua kali.
    if ($invoice['status'] === 'paid') {
        $pdo->commit();
        $log('DUPLICATE CALLBACK IGNORED: invoice=' . $merchant_order_id);
        http_response_code(200);
        exit('OK');
    }

    // Invoice yang dibatalkan tidak otomatis diaktifkan kembali.
    if ($invoice['status'] !== 'pending') {
        $pdo->commit();
        $log('IGNORED: invoice status=' . $invoice['status'] .
             ', invoice=' . $merchant_order_id);
        http_response_code(200);
        exit('OK');
    }

    // Ambil data pelanggan dan kunci baris.
    $stmt_pel = $pdo->prepare(
        "SELECT id, id_pelanggan, jatuh_tempo
         FROM pelanggan WHERE id = ? LIMIT 1 FOR UPDATE"
    );
    $stmt_pel->execute([$invoice['pelanggan_id']]);
    $customer = $stmt_pel->fetch(PDO::FETCH_ASSOC);

    if (!$customer) {
        throw new RuntimeException('Customer not found');
    }

    // Simpan jatuh tempo lama.
    if (!empty($customer['jatuh_tempo'])) {
        $stmt_old = $pdo->prepare(
            "UPDATE invoice SET jatuh_tempo_sebelum = ? WHERE id = ?"
        );
        $stmt_old->execute([$customer['jatuh_tempo'], $invoice['id']]);
    }

    // Samakan perhitungan jatuh tempo dengan pembayaran manual.
    $stmt_terbit = $pdo->prepare("SELECT tgl_terbit FROM invoice WHERE id = ?");
    $stmt_terbit->execute([$invoice['id']]);
    $tgl_terbit = $stmt_terbit->fetchColumn();

    $bulan_terbit = date('Y-m', strtotime($tgl_terbit));
    $bulan_ini = date('Y-m');
    $hari_ini = (int)date('j');

    if ($bulan_terbit === $bulan_ini) {
        $jatuh_tempo_baru = date('Y-m-20 23:59:59', strtotime('+1 month'));
    } elseif ($hari_ini <= 14) {
        $jatuh_tempo_baru = date('Y-m-20 23:59:59');
    } else {
        $jatuh_tempo_baru = date('Y-m-20 23:59:59', strtotime('+1 month'));
    }

    // Tandai invoice lunas.
    $stmt_upd = $pdo->prepare(
        "UPDATE invoice
         SET status = 'paid',
             tgl_bayar = NOW(),
             paid_by = 'PG',
             metode_bayar = 'PAYMENT GATEWAY'
         WHERE id = ? AND status = 'pending'"
    );
    $stmt_upd->execute([$invoice['id']]);

    if ($stmt_upd->rowCount() !== 1) {
        throw new RuntimeException('Invoice status update failed');
    }

    // Perpanjang jatuh tempo dan aktifkan pelanggan.
    $stmt_pel_upd = $pdo->prepare(
        "UPDATE pelanggan
         SET jatuh_tempo = ?, status = 'active'
         WHERE id = ?"
    );
    $stmt_pel_upd->execute([$jatuh_tempo_baru, $invoice['pelanggan_id']]);

    // Ambil router PPPoE pelanggan.
    $stmt_router = $pdo->prepare(
        "SELECT pk.router_id
         FROM pelanggan p
         LEFT JOIN paket_internet pk ON p.paket_id = pk.id
         WHERE p.id = ?"
    );
    $stmt_router->execute([$invoice['pelanggan_id']]);
    $router_id = $stmt_router->fetchColumn();

    $pdo->commit();

    // Aktifkan secret PPPoE setelah database berhasil commit.
    if ($router_id) {
        try {
            require_once __DIR__ . '/../includes/mikrotik_api.php';
            $result = enable_pppoe_user($router_id, $customer['id_pelanggan']);
            $log('PPPOE ENABLE: customer=' . $customer['id_pelanggan'] .
                 ' result=' . json_encode($result));
        } catch (Throwable $e) {
            $log('PPPOE ENABLE ERROR: ' . $e->getMessage());
        }
    } else {
        $log('PPPOE ENABLE SKIPPED: router tidak ditemukan, customer=' .
             $customer['id_pelanggan']);
    }

    // Kirim notifikasi WhatsApp otomatis setelah pembayaran PG sukses.
    // Hanya dijalankan untuk callback pertama yang berhasil memproses invoice.
    try {
        require_once __DIR__ . '/../includes/wa_notification.php';

        $stmt_wa = $pdo->prepare("
            SELECT i.*, p.nama_lengkap, p.id_pelanggan, p.no_telepon
            FROM invoice i
            JOIN pelanggan p ON i.pelanggan_id = p.id
            WHERE i.id = ?
            LIMIT 1
        ");
        $stmt_wa->execute([$invoice['id']]);
        $wa_invoice = $stmt_wa->fetch(PDO::FETCH_ASSOC);

        if (!$wa_invoice || empty($wa_invoice['no_telepon'])) {
            $log('WA AUTO SKIPPED: nomor pelanggan kosong, invoice=' . $merchant_order_id);
        } else {
            $stmt_tpl = $pdo->query("
                SELECT template_message
                FROM wa_templates
                WHERE template_name = 'invoice_paid'
                LIMIT 1
            ");
            $template = $stmt_tpl->fetchColumn();

            if (!$template) {
                $template = "KONFIRMASI PEMBAYARAN\n\n"
                    . "Kepada Yth. {customer_name}\n"
                    . "ID Pelanggan: {customer_id}\n"
                    . "No Invoice: {invoice_no}\n"
                    . "Jumlah: {amount}\n"
                    . "Status: LUNAS / {metode_bayar}\n"
                    . "Tgl Bayar: {payment_date}\n\n"
                    . "Terima kasih telah menggunakan layanan kami.\n*{company_name}*";
            }

            $stmt_setting = $pdo->prepare("
                SELECT value FROM pengaturan WHERE key_setting = ?
            ");

            $stmt_setting->execute(['company_name']);
            $company_name = $stmt_setting->fetchColumn();

            $stmt_setting->execute(['company_tagline']);
            $tagline = $stmt_setting->fetchColumn();

            $stmt_setting->execute(['wa_number']);
            $wa_number = $stmt_setting->fetchColumn();

            $stmt_kasir = $pdo->query("
                SELECT phone FROM users
                WHERE role = 'kasir' AND is_active = 1
                  AND phone IS NOT NULL AND phone != ''
            ");
            $kasir_list = $stmt_kasir->fetchAll(PDO::FETCH_COLUMN);

            $stmt_teknisi = $pdo->query("
                SELECT phone FROM users
                WHERE role = 'teknisi' AND is_active = 1
                  AND phone IS NOT NULL AND phone != ''
            ");
            $teknisi_list = $stmt_teknisi->fetchAll(PDO::FETCH_COLUMN);

            $wa_data = [
                'company_name' => $company_name ?: 'KLASNET',
                'customer_name' => $wa_invoice['nama_lengkap'],
                'customer_id' => $wa_invoice['id_pelanggan'],
                'invoice_no' => $wa_invoice['no_invoice'],
                'invoice_date' => date('d-m-Y', strtotime($wa_invoice['tgl_terbit'])),
                'due_date' => date('d-m-Y', strtotime($wa_invoice['tgl_jatuh_tempo'])),
                'amount' => 'Rp ' . number_format($wa_invoice['jumlah'], 0, ',', '.'),
                'payment_date' => date('d-m-Y H:i', strtotime($wa_invoice['tgl_bayar'])),
                'portal_url' => (defined('BASE_URL') ? BASE_URL : '') . '/portal',
                'wa_number' => $wa_number ?: '-',
                'wa_kasir' => $kasir_list ? implode(' / ', $kasir_list) : ($wa_number ?: '-'),
                'wa_teknisi' => $teknisi_list ? implode(' / ', $teknisi_list) : '-',
                'tagline' => $tagline ?: 'HIGH SPEED INTERNET CONNECTION',
                'metode_bayar' => $wa_invoice['metode_bayar'] ?: 'PAYMENT GATEWAY',
                'paid_by' => $wa_invoice['paid_by'] ?: 'PG'
            ];

            $wa_message = $template;
            foreach ($wa_data as $key => $value) {
                $wa_message = str_replace('{' . $key . '}', (string)$value, $wa_message);
            }

            $wa_result = sendWANotification(
                $pdo,
                $wa_invoice['no_telepon'],
                $wa_message,
                'invoice_paid_pg'
            );

            $log('WA AUTO: invoice=' . $merchant_order_id .
                 ' success=' . (!empty($wa_result['success']) ? 'YES' : 'NO') .
                 ' message=' . ($wa_result['message'] ?? 'Tidak ada respons'));
        }
    } catch (Throwable $wa_error) {
        // Kegagalan WA tidak boleh membatalkan pembayaran yang sudah sukses.
        $log('WA AUTO ERROR: invoice=' . $merchant_order_id .
             ' error=' . $wa_error->getMessage());
    }

    // Kirim notifikasi ke Admin & Kasir (Telegram + WhatsApp) setelah pembayaran PG sukses.
    try {
        $stmt_adm_inv = $pdo->prepare("
            SELECT i.*, p.nama_lengkap, p.id_pelanggan, p.no_telepon
            FROM invoice i
            JOIN pelanggan p ON i.pelanggan_id = p.id
            WHERE i.id = ?
            LIMIT 1
        ");
        $stmt_adm_inv->execute([$invoice['id']]);
        $adm_inv = $stmt_adm_inv->fetch(PDO::FETCH_ASSOC);

        if ($adm_inv) {
            $stmt_cfg = $pdo->prepare("SELECT value FROM pengaturan WHERE key_setting = ?");
            $stmt_cfg->execute(['company_name']);
            $comp_name = $stmt_cfg->fetchColumn() ?: 'BILLING SYSTEM';

            $cust_name_safe = str_replace(['*', '_', '`', '['], '', (string)($adm_inv['nama_lengkap'] ?? '-'));
            $amt_fmt = 'Rp ' . number_format((float)$adm_inv['jumlah'], 0, ',', '.');
            $paid_time = !empty($adm_inv['tgl_bayar']) ? date('d-m-Y H:i', strtotime($adm_inv['tgl_bayar'])) : date('d-m-Y H:i');

            // 1. Notifikasi Telegram ke Admin / Super Admin / Kasir
            if (file_exists(__DIR__ . '/../includes/telegram_notification.php')) {
                require_once __DIR__ . '/../includes/telegram_notification.php';

                $stmt_tg_users = $pdo->query("
                    SELECT DISTINCT telegram_chat_id
                    FROM users
                    WHERE role IN ('admin', 'super_admin', 'kasir')
                      AND is_active = 1
                      AND telegram_chat_id IS NOT NULL
                      AND telegram_chat_id != ''
                ");
                $tg_chat_ids = $stmt_tg_users->fetchAll(PDO::FETCH_COLUMN);

                $stmt_cfg->execute(['telegram_chat_id']);
                $default_chat_id = $stmt_cfg->fetchColumn();
                if (!empty($default_chat_id) && !in_array($default_chat_id, $tg_chat_ids, true)) {
                    $tg_chat_ids[] = $default_chat_id;
                }

                if (!empty($tg_chat_ids) && function_exists('sendTelegramNotification')) {
                    $tg_msg = "💰 *PEMBAYARAN ONLINE BERHASIL*\n\n"
                        . "Pelanggan: *{$cust_name_safe}* (`{$adm_inv['id_pelanggan']}`)\n"
                        . "No. Invoice: `{$adm_inv['no_invoice']}`\n"
                        . "Nominal: *{$amt_fmt}*\n"
                        . "Metode: PAYMENT GATEWAY (Duitku)\n"
                        . ($reference !== '' ? "Ref: `{$reference}`\n" : '')
                        . "Waktu: {$paid_time}\n\n"
                        . "_{$comp_name}_";

                    $tg_sent = 0;
                    foreach ($tg_chat_ids as $cid) {
                        $tg_res = sendTelegramNotification($pdo, $cid, $tg_msg, 'payment_gateway_admin');
                        if (!empty($tg_res['success'])) {
                            $tg_sent++;
                        }
                    }
                    $log('TG ADMIN AUTO: invoice=' . $merchant_order_id . ' sent=' . $tg_sent . '/' . count($tg_chat_ids));
                } else {
                    $log('TG ADMIN SKIPPED: tidak ada telegram_chat_id admin/kasir');
                }
            }

            // 2. Notifikasi WhatsApp ke Admin / Super Admin / Kasir
            if (file_exists(__DIR__ . '/../includes/wa_notification.php')) {
                require_once __DIR__ . '/../includes/wa_notification.php';

                $stmt_wa_users = $pdo->query("
                    SELECT DISTINCT phone
                    FROM users
                    WHERE role IN ('admin', 'super_admin', 'kasir')
                      AND is_active = 1
                      AND phone IS NOT NULL
                      AND phone != ''
                ");
                $admin_phones = $stmt_wa_users->fetchAll(PDO::FETCH_COLUMN);

                if (!empty($admin_phones) && function_exists('sendWANotification')) {
                    $wa_adm_msg = "*PEMBAYARAN ONLINE BERHASIL*\n\n"
                        . "Pelanggan: *{$adm_inv['nama_lengkap']}* ({$adm_inv['id_pelanggan']})\n"
                        . "No. Invoice: {$adm_inv['no_invoice']}\n"
                        . "Nominal: *{$amt_fmt}*\n"
                        . "Metode: PAYMENT GATEWAY (Duitku)\n"
                        . ($reference !== '' ? "Ref: {$reference}\n" : '')
                        . "Waktu: {$paid_time}\n\n"
                        . "_{$comp_name}_";

                    $wa_sent = 0;
                    foreach ($admin_phones as $adm_phone) {
                        $wa_adm_res = sendWANotification($pdo, $adm_phone, $wa_adm_msg, 'invoice_paid_pg_admin');
                        if (!empty($wa_adm_res['success'])) {
                            $wa_sent++;
                        }
                    }
                    $log('WA ADMIN AUTO: invoice=' . $merchant_order_id . ' sent=' . $wa_sent . '/' . count($admin_phones));
                } else {
                    $log('WA ADMIN SKIPPED: tidak ada nomor WA admin/kasir');
                }
            }
        }
    } catch (Throwable $adm_notif_err) {
        $log('ADMIN NOTIF ERROR: invoice=' . $merchant_order_id . ' error=' . $adm_notif_err->getMessage());
    }
    $log('SUCCESS: invoice=' . $merchant_order_id .
         ' reference=' . $reference);

    http_response_code(200);
    echo 'OK';

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $log('PROCESSING ERROR: ' . $e->getMessage());
    http_response_code(500);
    echo 'Server error';
}
