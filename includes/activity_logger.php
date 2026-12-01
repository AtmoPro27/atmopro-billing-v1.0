<?php

/**
 * Ambil IP asli klien — support Cloudflare & reverse proxy
 */
function getClientIp() {
    $candidates = [];
    
    // Cloudflare: CF-Connecting-IP (bisa IPv4/IPv6)
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $candidates[] = $_SERVER['HTTP_CF_CONNECTING_IP'];
    }
    // Cloudflare: CF-Pseudo-IPv4 (selalu IPv4)
    if (!empty($_SERVER['HTTP_CF_PSEUDO_IPV4'])) {
        $candidates[] = $_SERVER['HTTP_CF_PSEUDO_IPV4'];
    }
    // X-Forwarded-For (bisa multiple)
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        foreach ($ips as $ip) {
            $candidates[] = trim($ip);
        }
    }
    // X-Real-IP
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $candidates[] = $_SERVER['HTTP_X_REAL_IP'];
    }
    // Remote address (fallback)
    if (!empty($_SERVER['REMOTE_ADDR'])) {
        $candidates[] = $_SERVER['REMOTE_ADDR'];
    }
    
    // Prioritas 1: IPv4 valid
    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $ip;
        }
    }
    
    // Prioritas 2: IPv6 valid (kalau tidak ada IPv4)
    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return $ip;
        }
    }
    
    return null;
}


/**
 * Log aktivitas — admin & portal pelanggan
 * 
 * @param PDO $pdo
 * @param string $action  Contoh: PORTAL_LOGIN, PORTAL_VIEW_TAGIHAN, PORTAL_PAY
 * @param array $options  ['user_id'=>, 'pelanggan_id'=>, 'id_pelanggan'=>, 'details'=>, 'ip_address'=>, 'user_agent'=>]
 */
function logActivity($pdo, $action, $options = []) {
    try {
        // Pastikan tabel ada
        $pdo->exec("CREATE TABLE IF NOT EXISTS activity_logs (
            id INT(11) AUTO_INCREMENT PRIMARY KEY,
            user_id INT(11) NULL,
            pelanggan_id INT(11) NULL,
            id_pelanggan VARCHAR(50) NULL,
            action VARCHAR(255) NOT NULL,
            details TEXT NULL,
            ip_address VARCHAR(50) NULL,
            user_agent TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_action (action),
            INDEX idx_pelanggan (pelanggan_id),
            INDEX idx_created (created_at)
        )");

        $ip = $options['ip_address'] ?? getClientIp();
        $ua = $options['user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? null);

        $stmt = $pdo->prepare("
            INSERT INTO activity_logs 
            (user_id, pelanggan_id, id_pelanggan, action, details, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([
            $options['user_id'] ?? null,
            $options['pelanggan_id'] ?? null,
            $options['id_pelanggan'] ?? null,
            $action,
            $options['details'] ?? null,
            $ip,
            $ua,
        ]);
        return true;
    } catch (Exception $e) {
        error_log("logActivity error: " . $e->getMessage());
        return false;
    }
}
