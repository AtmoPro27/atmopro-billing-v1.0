<?php
session_start();
header('Content-Type: application/json');

if (!isset($_SESSION['user_id']) || $_SESSION['user_role'] != 'super_admin') {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit();
}

require_once '../../config/database.php';
require_once '../../includes/telegram_notification.php';

$user_id = $_POST['user_id'] ?? 0;

if (!$user_id) {
    echo json_encode(['success' => false, 'message' => 'User ID tidak ditemukan']);
    exit();
}

try {
    $pdo = Database::getInstance()->getConnection();
    
    $stmt = $pdo->prepare("SELECT fullname, username, role, telegram_chat_id FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch();
    
    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'User tidak ditemukan']);
        exit();
    }
    
    if (empty($user['telegram_chat_id'])) {
        echo json_encode(['success' => false, 'message' => 'User belum memiliki Telegram Chat ID']);
        exit();
    }
    
    // Pesan dengan format yang benar - tanpa karakter khusus yang bermasalah
    $message = "✅ TEST NOTIFIKASI TELEGRAM\n\n";
    $message .= "User: {$user['fullname']}\n";
    $message .= "Username: @{$user['username']}\n";
    $message .= "Role: " . strtoupper($user['role']) . "\n\n";
    $message .= "Waktu: " . date('d/m/Y H:i:s') . "\n";
    $message .= "Status: Koneksi Telegram berhasil!";
    
    // Gunakan fungsi sendTelegramNotification yang sudah ada
    $result = sendTelegramNotification($pdo, $user['telegram_chat_id'], $message, 'test');
    
    echo json_encode($result);
    
} catch(Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
