<?php
require_once __DIR__ . '/../../config/database.php';

$settings = [];

try {
    $pdo = Database::getInstance()->getConnection();
    $stmt = $pdo->query("
        SELECT key_setting, value
        FROM pengaturan
        WHERE key_setting IN (
            'company_name',
            'company_tagline',
            'company_logo',
            'company_favicon',
            'company_phone'
        )
    ");

    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[$row['key_setting']] = $row['value'];
    }
} catch (Throwable $e) {
    // Halaman tetap dapat ditampilkan dengan identitas default.
}

$company_name = $settings['company_name'] ?? 'Billing System';
$company_tagline = $settings['company_tagline'] ?? 'Layanan Internet';
$company_logo = $settings['company_logo'] ?? '';
$company_favicon = $settings['company_favicon'] ?? '';
$company_phone = $settings['company_phone'] ?? '';

$logo_url = !empty($company_logo)
    ? '/' . ltrim($company_logo, '/')
    : '';

$favicon_url = !empty($company_favicon)
    ? '/' . ltrim($company_favicon, '/')
    : '';

$wa_number = preg_replace('/\D+/', '', $company_phone);
$login_url = rtrim(BASE_URL, '/') . '/portal/login.php';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0d5c1e">

    <title>Informasi Layanan - <?= htmlspecialchars($company_name, ENT_QUOTES, 'UTF-8') ?></title>

    <?php if ($favicon_url): ?>
        <link rel="icon" href="<?= htmlspecialchars($favicon_url, ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">

    <style>
        * { box-sizing: border-box; }

        body {
            min-height: 100vh;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px 15px;
            background: linear-gradient(135deg, #0d5c1e, #073d14);
            font-family: 'Segoe UI', Tahoma, sans-serif;
        }

        .portal-card {
            width: 100%;
            max-width: 480px;
            overflow: hidden;
            border: 0;
            border-radius: 22px;
            box-shadow: 0 18px 45px rgba(0,0,0,.22);
        }

        .portal-header {
            padding: 32px 24px 20px;
            text-align: center;
            background: #fff;
        }

        .portal-logo {
            max-width: 110px;
            max-height: 90px;
            object-fit: contain;
            margin-bottom: 14px;
        }

        .portal-body {
            padding: 28px 26px;
            background: #fff;
            text-align: center;
        }

        .warning-icon {
            width: 76px;
            height: 76px;
            margin: 0 auto 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 50%;
            color: #b7791f;
            background: #fff3cd;
            font-size: 34px;
        }

        .btn-login {
            display: block;
            width: 100%;
            padding: 13px;
            border: 0;
            border-radius: 10px;
            background: #0d5c1e;
            color: #fff;
            font-weight: 700;
            text-decoration: none;
        }

        .btn-login:hover {
            background: #094716;
            color: #fff;
        }

        .contact-link {
            color: #0d5c1e;
            font-weight: 600;
            text-decoration: none;
        }

        .portal-footer {
            padding: 15px;
            background: #f8f9fa;
            color: #777;
            text-align: center;
            font-size: 12px;
        }
    </style>
</head>
<body>

<div class="portal-card">

    <div class="portal-header">
        <?php if ($logo_url): ?>
            <img
                src="<?= htmlspecialchars($logo_url, ENT_QUOTES, 'UTF-8') ?>"
                alt="Logo <?= htmlspecialchars($company_name, ENT_QUOTES, 'UTF-8') ?>"
                class="portal-logo"
            >
        <?php else: ?>
            <div class="mb-3 text-success">
                <i class="fas fa-globe fa-4x"></i>
            </div>
        <?php endif; ?>

        <h4 class="fw-bold mb-1">
            <?= htmlspecialchars($company_name, ENT_QUOTES, 'UTF-8') ?>
        </h4>

        <div class="text-muted small">
            <?= htmlspecialchars($company_tagline, ENT_QUOTES, 'UTF-8') ?>
        </div>
    </div>

    <div class="portal-body">
        <div class="warning-icon">
            <i class="fas fa-wifi"></i>
        </div>

        <div class="alert alert-danger fw-bold mb-3 py-3" role="alert">
    <i class="fas fa-exclamation-triangle me-2"></i>
    LAYANAN INTERNET ANDA ISOLIR
</div>

        <p class="text-muted">
            Akses internet Anda sedang dibatasi sementara.
            Jika pembatasan ini berkaitan dengan tagihan layanan,
            silakan masuk ke Portal Pelanggan untuk memeriksa
            informasi tagihan dan melakukan pembayaran.
        </p>

        <a
            href="<?= htmlspecialchars($login_url, ENT_QUOTES, 'UTF-8') ?>"
            class="btn-login mt-4"
        >
            <i class="fas fa-sign-in-alt me-2"></i>
            LOGIN PELANGGAN
        </a>

        <div class="mt-4">
            <div class="text-muted small mb-2 fw-bold">
                INFO HUBUNGI :
            </div>

            <?php if (!empty($wa_number)): ?>
                <a
                    href="https://wa.me/<?= htmlspecialchars($wa_number, ENT_QUOTES, 'UTF-8') ?>"
                    class="contact-link"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <i class="fab fa-whatsapp me-1"></i>
                    <?= htmlspecialchars($company_phone, ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="portal-footer">
        &copy; <?= date('Y') ?>
        <?= htmlspecialchars($company_name, ENT_QUOTES, 'UTF-8') ?>
        by AtmoPro - All Rights Reserved
    </div>

</div>

</body>
</html>
