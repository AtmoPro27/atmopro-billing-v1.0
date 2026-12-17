<?php
require_once __DIR__ . '/../../includes/auth_check.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/olt_collector.php';

$userRole = $_SESSION['user_role'] ?? '';
if (!in_array($userRole, ['super_admin', 'admin', 'teknisi'], true)) {
    header('Location: /dashboard_fix.php');
    exit;
}

$canManageOlt = ($userRole === 'super_admin');
$canSyncOlt = in_array($userRole, ['super_admin', 'teknisi'], true);

$pdo = Database::getInstance()->getConnection();
ensureOltTables($pdo);

// Endpoint AJAX Tes Koneksi OLT sebelum disimpan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['ajax'] ?? '') === 'test_olt') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$canManageOlt) {
        echo json_encode(['ok' => false, 'message' => 'Akses ditolak.']);
        exit;
    }

    $oltId = (int)($_POST['olt_id'] ?? 0);
    $brand = in_array($_POST['brand'] ?? '', ['hioso', 'hsgq'], true) ? $_POST['brand'] : 'hioso';
    $ip = trim((string)($_POST['ip_address'] ?? ''));
    $port = max(1, (int)($_POST['http_port'] ?? 80));
    $user = trim((string)($_POST['username'] ?? 'admin'));
    $passPlain = (string)($_POST['password'] ?? '');
    $snmp = trim((string)($_POST['snmp_community'] ?? 'public'));

    if ($ip === '') {
        echo json_encode(['ok' => false, 'message' => 'IP Address OLT wajib diisi.']);
        exit;
    }

    $passEnc = '';
    if ($passPlain !== '') {
        $passEnc = oltEncodePassword($passPlain);
    } elseif ($oltId > 0) {
        $st = $pdo->prepare("SELECT password_enc FROM olts WHERE id = ?");
        $st->execute([$oltId]);
        $passEnc = (string)($st->fetchColumn() ?: '');
    }

    $mockOlt = [
        'brand' => $brand,
        'ip_address' => $ip,
        'http_port' => $port,
        'username' => $user,
        'password_enc' => $passEnc,
        'snmp_community' => $snmp,
    ];

    $res = ($brand === 'hsgq') ? fetchHsgqOnus($mockOlt) : fetchHiosoOnus($mockOlt);
    if ($res['ok']) {
        $cnt = count($res['onus']);
        echo json_encode([
            'ok' => true,
            'message' => "Koneksi berhasil! Terhubung ke {$ip} ({$cnt} ONU terbaca)."
        ]);
    } else {
        echo json_encode([
            'ok' => false,
            'message' => "Koneksi gagal: " . ($res['error'] ?? 'Tidak dapat terhubung ke OLT')
        ]);
    }
    exit;
}

$flashMsg = '';
$flashType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_olt' && $canManageOlt) {
        $id = (int)($_POST['olt_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $brand = in_array($_POST['brand'] ?? '', ['hioso', 'hsgq'], true) ? $_POST['brand'] : 'hioso';
        $ip = trim((string)($_POST['ip_address'] ?? ''));
        $port = max(1, (int)($_POST['http_port'] ?? 80));
        $user = trim((string)($_POST['username'] ?? 'admin'));
        $passPlain = (string)($_POST['password'] ?? '');
        $snmp = trim((string)($_POST['snmp_community'] ?? 'public'));

        if ($name !== '' && $ip !== '') {
            if ($id > 0) {
                if ($passPlain !== '') {
                    $stmt = $pdo->prepare("UPDATE olts SET name=?, brand=?, ip_address=?, http_port=?, username=?, password_enc=?, snmp_community=? WHERE id=?");
                    $stmt->execute([$name, $brand, $ip, $port, $user, oltEncodePassword($passPlain), $snmp, $id]);
                } else {
                    $stmt = $pdo->prepare("UPDATE olts SET name=?, brand=?, ip_address=?, http_port=?, username=?, snmp_community=? WHERE id=?");
                    $stmt->execute([$name, $brand, $ip, $port, $user, $snmp, $id]);
                }
                $flashMsg = "Konfigurasi OLT <strong>" . htmlspecialchars($name) . "</strong> berhasil diperbarui.";
            } else {
                $stmt = $pdo->prepare("INSERT INTO olts (name, brand, ip_address, http_port, username, password_enc, snmp_community) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$name, $brand, $ip, $port, $user, oltEncodePassword($passPlain), $snmp]);
                $id = (int)$pdo->lastInsertId();
                $flashMsg = "OLT <strong>" . htmlspecialchars($name) . "</strong> berhasil ditambahkan.";
            }
            syncOltDevices($pdo, $id);
        }
    } elseif ($action === 'delete_olt' && $canManageOlt) {
        $id = (int)($_POST['olt_id'] ?? 0);
        if ($id > 0) {
            $pdo->prepare("DELETE FROM olt_onus WHERE olt_id = ?")->execute([$id]);
            $pdo->prepare("DELETE FROM olts WHERE id = ?")->execute([$id]);
            $flashMsg = "Data OLT berhasil dihapus.";
        }
    } elseif ($action === 'reboot_onu' && $canSyncOlt) {
        $onuRowId = (int)($_POST['onu_row_id'] ?? 0);
        if ($onuRowId > 0) {
            $rbRes = rebootOnuOnOlt($pdo, $onuRowId);
            $flashMsg = $rbRes['message'];
            $flashType = $rbRes['ok'] ? 'success' : 'danger';
        }
    } elseif ($action === 'delete_onu' && $canSyncOlt) {
        $onuRowId = (int)($_POST['onu_row_id'] ?? 0);
        if ($onuRowId > 0) {
            $delRes = deleteOnuFromOlt($pdo, $onuRowId);
            $flashMsg = $delRes['message'];
            $flashType = $delRes['ok'] ? 'success' : 'danger';
        }
    } elseif ($action === 'save_alias' && $canSyncOlt) {
        $macClean = normalizeMacClean($_POST['mac_address'] ?? '');
        $customName = trim((string)($_POST['custom_name'] ?? ''));
        $pelId = (int)($_POST['pelanggan_id'] ?? 0);
        if ($macClean !== '') {
            if ($pelId > 0) {
                $stP = $pdo->prepare("SELECT id, id_pelanggan, nama_lengkap FROM pelanggan WHERE id = ?");
                $stP->execute([$pelId]);
                $pelRow = $stP->fetch(PDO::FETCH_ASSOC);
                if ($pelRow) {
                    $up = $pdo->prepare("INSERT INTO olt_onu_aliases (mac_clean, pelanggan_id, id_pelanggan, custom_name, match_source, updated_at) VALUES (?, ?, ?, ?, 'manual', NOW()) ON DUPLICATE KEY UPDATE pelanggan_id=VALUES(pelanggan_id), id_pelanggan=VALUES(id_pelanggan), custom_name=VALUES(custom_name), match_source='manual', updated_at=NOW()");
                    $up->execute([$macClean, $pelRow['id'], $pelRow['id_pelanggan'], $pelRow['nama_lengkap']]);
                    $flashMsg = "ONU berhasil dihubungkan ke <strong>" . htmlspecialchars($pelRow['nama_lengkap']) . "</strong>.";
                }
            } elseif ($customName !== '') {
                $up = $pdo->prepare("INSERT INTO olt_onu_aliases (mac_clean, pelanggan_id, id_pelanggan, custom_name, match_source, updated_at) VALUES (?, NULL, NULL, ?, 'manual', NOW()) ON DUPLICATE KEY UPDATE pelanggan_id=NULL, id_pelanggan=NULL, custom_name=VALUES(custom_name), match_source='manual', updated_at=NOW()");
                $up->execute([$macClean, $customName]);
                $flashMsg = "Nama ONU berhasil disimpan menjadi <strong>" . htmlspecialchars($customName) . "</strong>.";
            } else {
                $pdo->prepare("DELETE FROM olt_onu_aliases WHERE mac_clean = ?")->execute([$macClean]);
                $flashMsg = "Nama alias dihapus.";
            }
        }
    } elseif ($action === 'auto_match' && $canSyncOlt) {
        $mRes = autoMatchOnuCustomers($pdo);
        $flashMsg = "Auto-Match selesai: <strong>{$mRes['matched_tanpa_nama_na']}</strong> ONU tanpa nama berhasil terhubung ke data Pelanggan.";
    } elseif ($action === 'sync_all' && $canSyncOlt) {
        $targetOlt = !empty($_POST['olt_id']) ? (int)$_POST['olt_id'] : null;
        $res = syncOltDevices($pdo, $targetOlt);
        $mRes = autoMatchOnuCustomers($pdo);
        $flashMsg = "Sinkronisasi selesai: " . implode(' | ', array_map('htmlspecialchars', $res['details'])) . " | Auto-Match: <strong>{$mRes['matched']}</strong> ONU";
        $flashType = $res['failed'] > 0 && $res['success'] === 0 ? 'danger' : ($res['failed'] > 0 ? 'warning' : 'success');
    }
}

$olts = $pdo->query("SELECT * FROM olts ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);

if (!empty($olts) && $canSyncOlt) {
    $neverSynced = array_filter($olts, fn($o) => empty($o['last_sync_at']));
    if (!empty($neverSynced)) {
        syncOltDevices($pdo);
        $olts = $pdo->query("SELECT * FROM olts ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
}

$filterOlt = (int)($_GET['olt_id'] ?? 0);
$filterCat = trim((string)($_GET['cat'] ?? 'all'));
$filterPon = trim((string)($_GET['pon'] ?? ''));

$where = ["1=1"];
$params = [];
if ($filterOlt > 0) {
    $where[] = "u.olt_id = ?";
    $params[] = $filterOlt;
}
if ($filterPon !== '') {
    $where[] = "u.pon_port = ?";
    $params[] = $filterPon;
}
if ($filterCat === 'online') {
    $where[] = "u.status = 'Online'";
} elseif ($filterCat === 'offline') {
    $where[] = "u.status != 'Online'";
} elseif (in_array($filterCat, ['power_down', 'los', 'weak_rx'], true)) {
    $where[] = "u.loss_category = ?";
    $params[] = $filterCat;
}

$sqlOnus = "
    SELECT u.*, o.name AS olt_name, o.brand AS olt_brand, a.custom_name AS alias_name, a.id_pelanggan AS alias_id_pel
    FROM olt_onus u
    JOIN olts o ON u.olt_id = o.id
    LEFT JOIN olt_onu_aliases a ON REPLACE(UPPER(u.mac_address), ':', '') = a.mac_clean
    WHERE " . implode(' AND ', $where) . "
    ORDER BY u.olt_id ASC, u.pon_port ASC, u.onu_id ASC
";
$stmtOnus = $pdo->prepare($sqlOnus);
$stmtOnus->execute($params);
$onus = $stmtOnus->fetchAll(PDO::FETCH_ASSOC);

$statWhere = $filterOlt > 0 ? "WHERE olt_id = " . (int)$filterOlt : "";
$stats = $pdo->query("
    SELECT
        COUNT(*) AS total_onu,
        SUM(CASE WHEN status = 'Online' THEN 1 ELSE 0 END) AS online_onu,
        SUM(CASE WHEN loss_category = 'power_down' THEN 1 ELSE 0 END) AS power_down_onu,
        SUM(CASE WHEN loss_category = 'los' THEN 1 ELSE 0 END) AS los_onu,
        SUM(CASE WHEN loss_category = 'weak_rx' THEN 1 ELSE 0 END) AS weak_rx_onu
    FROM olt_onus {$statWhere}
")->fetch(PDO::FETCH_ASSOC);

$ponList = $pdo->query("SELECT DISTINCT pon_port FROM olt_onus {$statWhere} ORDER BY pon_port ASC")->fetchAll(PDO::FETCH_COLUMN);

$allCustomers = $canSyncOlt ? $pdo->query("SELECT id, id_pelanggan, nama_lengkap FROM pelanggan ORDER BY nama_lengkap ASC")->fetchAll(PDO::FETCH_ASSOC) : [];
$pageTitle = 'Monitoring OLT (HSGQ & Hioso)';
include __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h4 class="mb-0 fw-bold"><i class="fas fa-network-wired text-primary me-2"></i>Monitoring OLT EPON</h4>
            <small class="text-muted">Pantau status ONU, redaman optik (RX dBm), dan penyebab loss (Power Down / Dying Gasp / LOS).</small>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($canSyncOlt): ?>
                <form method="POST" class="d-inline"><input type="hidden" name="action" value="auto_match"><button type="submit" class="btn btn-outline-primary btn-sm fw-semibold"><i class="fas fa-user-check me-1"></i> Auto-Match Pelanggan</button></form>
                <form method="POST" class="d-inline">
                    <input type="hidden" name="action" value="sync_all">
                    <?php if ($filterOlt > 0): ?>
                        <input type="hidden" name="olt_id" value="<?= $filterOlt ?>">
                    <?php endif; ?>
                    <button type="submit" class="btn btn-success btn-sm fw-semibold">
                        <i class="fas fa-sync-alt me-1"></i> Sync Data OLT
                    </button>
                </form>
            <?php endif; ?>
            <?php if ($canManageOlt): ?>
                <button type="button" class="btn btn-primary btn-sm fw-semibold" data-bs-toggle="modal" data-bs-target="#oltModal" onclick="resetOltForm()">
                    <i class="fas fa-plus me-1"></i> Tambah OLT
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flashMsg !== ''): ?>
        <div class="alert alert-<?= $flashType ?> alert-dismissible fade show py-2" role="alert">
            <?= $flashMsg ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Status Koneksi Masing-Masing OLT -->
    <div class="row g-2 mb-3">
        <?php foreach ($olts as $o): ?>
            <div class="col-md-3 col-sm-6">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body p-2 px-3">
                        <div class="d-flex justify-content-between align-items-start">
                            <div>
                                <div class="fw-bold text-dark" style="font-size:0.9rem;"><?= htmlspecialchars($o['name']) ?></div>
                                <div class="text-muted" style="font-size:0.75rem;">
                                    <span class="badge bg-secondary text-uppercase"><?= htmlspecialchars($o['brand']) ?></span>
                                    <?= htmlspecialchars($o['ip_address']) ?>
                                </div>
                            </div>
                            <div class="text-end">
                                <?php if ($o['last_status'] === 'ok'): ?>
                                    <span class="badge bg-success">Terhubung</span>
                                <?php else: ?>
                                    <span class="badge bg-danger" title="<?= htmlspecialchars($o['last_error'] ?? '') ?>">Error</span>
                                <?php endif; ?>
                                <?php if ($canManageOlt): ?>
                                    <button type="button" class="btn btn-link btn-sm p-0 ms-1 text-primary"
                                            data-bs-toggle="modal" data-bs-target="#oltModal"
                                            onclick='editOltForm(<?= json_encode([
                                                "id" => $o["id"],
                                                "name" => $o["name"],
                                                "brand" => $o["brand"],
                                                "ip_address" => $o["ip_address"],
                                                "http_port" => $o["http_port"],
                                                "username" => $o["username"],
                                                "snmp_community" => $o["snmp_community"],
                                            ]) ?>)' title="Edit OLT">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="mt-1 text-muted" style="font-size:0.7rem;">
                            Sync: <?= $o['last_sync_at'] ? date('d/m H:i:s', strtotime($o['last_sync_at'])) : 'Belum pernah' ?>
                            <?php if ($o['last_status'] !== 'ok' && !empty($o['last_error'])): ?>
                                <div class="text-danger text-truncate" title="<?= htmlspecialchars($o['last_error']) ?>">
                                    <?= htmlspecialchars($o['last_error']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- 5 Kartu Statistik ONU -->
    <div class="row g-2 mb-3">
        <div class="col">
            <a href="?olt_id=<?= $filterOlt ?>&cat=all" class="text-decoration-none">
                <div class="card border-0 shadow-sm text-white" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);">
                    <div class="card-body p-3">
                        <div class="small opacity-75">Total ONU</div>
                        <div class="fs-4 fw-bold"><?= (int)($stats['total_onu'] ?? 0) ?></div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="?olt_id=<?= $filterOlt ?>&cat=online" class="text-decoration-none">
                <div class="card border-0 shadow-sm text-white" style="background:linear-gradient(135deg,#10b981,#047857);">
                    <div class="card-body p-3">
                        <div class="small opacity-75">Online (Up)</div>
                        <div class="fs-4 fw-bold"><?= (int)($stats['online_onu'] ?? 0) ?></div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="?olt_id=<?= $filterOlt ?>&cat=power_down" class="text-decoration-none">
                <div class="card border-0 shadow-sm text-white" style="background:linear-gradient(135deg,#f59e0b,#b45309);">
                    <div class="card-body p-3">
                        <div class="small opacity-75">Power Down (Dying Gasp)</div>
                        <div class="fs-4 fw-bold"><?= (int)($stats['power_down_onu'] ?? 0) ?></div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="?olt_id=<?= $filterOlt ?>&cat=los" class="text-decoration-none">
                <div class="card border-0 shadow-sm text-white" style="background:linear-gradient(135deg,#f43f5e,#be123c);">
                    <div class="card-body p-3">
                        <div class="small opacity-75">LOS / Offline</div>
                        <div class="fs-4 fw-bold"><?= (int)($stats['los_onu'] ?? 0) ?></div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col">
            <a href="?olt_id=<?= $filterOlt ?>&cat=weak_rx" class="text-decoration-none">
                <div class="card border-0 shadow-sm text-white" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);">
                    <div class="card-body p-3">
                        <div class="small opacity-75">Redaman Lemah (&lt;-26)</div>
                        <div class="fs-4 fw-bold"><?= (int)($stats['weak_rx_onu'] ?? 0) ?></div>
                    </div>
                </div>
            </a>
        </div>
    </div>

    <!-- Filter & Pencarian Real-Time -->
    <div class="card border-0 shadow-sm mb-3">
        <div class="card-body py-2 px-3">
            <form method="GET" class="row g-2 align-items-center">
                <div class="col-md-3">
                    <select name="olt_id" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="0">-- Semua OLT --</option>
                        <?php foreach ($olts as $o): ?>
                            <option value="<?= $o['id'] ?>" <?= $filterOlt == $o['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($o['name']) ?> (<?= strtoupper($o['brand']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select name="pon" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="">-- Semua PON --</option>
                        <?php foreach ($ponList as $p): ?>
                            <option value="<?= htmlspecialchars($p) ?>" <?= $filterPon === $p ? 'selected' : '' ?>>PON <?= htmlspecialchars($p) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select name="cat" class="form-select form-select-sm" onchange="this.form.submit()">
                        <option value="all" <?= $filterCat === 'all' ? 'selected' : '' ?>>Semua Status</option>
                        <option value="online" <?= $filterCat === 'online' ? 'selected' : '' ?>>Online Saja</option>
                        <option value="offline" <?= $filterCat === 'offline' ? 'selected' : '' ?>>Semua Offline (Down)</option>
                        <option value="power_down" <?= $filterCat === 'power_down' ? 'selected' : '' ?>>Power Down / Dying Gasp</option>
                        <option value="los" <?= $filterCat === 'los' ? 'selected' : '' ?>>LOS / Putus Kabel</option>
                        <option value="weak_rx" <?= $filterCat === 'weak_rx' ? 'selected' : '' ?>>Redaman Tinggi (&lt; -26 dBm)</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text bg-white"><i class="fas fa-search text-muted"></i></span>
                        <input type="text" id="searchOnuInput" class="form-control" placeholder="Cari Nama ONU, MAC, PON..." autocomplete="off">
                        <button type="button" id="clearSearchBtn" class="btn btn-outline-secondary" style="display:none;" title="Hapus pencarian">&times;</button>
                    </div>
                </div>
                <div class="col-md-2">
                    <select id="pageSizeSelect" class="form-select form-select-sm" title="Jumlah baris per halaman">
                        <option value="25" selected>25 / halaman</option>
                        <option value="50">50 / halaman</option>
                        <option value="100">100 / halaman</option>
                        <option value="0">Tampilkan Semua</option>
                    </select>
                </div>
            </form>
        </div>
    </div>

    <!-- Tabel Daftar ONU + Pagination -->
    <div class="card border-0 shadow-sm">
        <div class="table-responsive">
            <table class="table table-hover table-sm align-middle mb-0" style="font-size:0.84rem;">
                <thead class="table-light">
                    <tr>
                        <th>OLT</th>
                        <th>PON / ID</th>
                        <th>Nama ONU</th>
                        <th>MAC Address</th>
                        <th class="text-center">Status</th>
                        <th class="text-end">RX (dBm)</th>
                        <th class="text-end">TX / Suhu</th>
                        <th class="text-end">Jarak</th>
                        <th>Keterangan / Loss Reason</th>
                        <th>Waktu Offline / Online</th>
                        <?php if ($canSyncOlt): ?><th class="text-center">Aksi</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody id="onuTableBody">
                    <?php if (empty($onus)): ?>
                        <tr id="emptyDbRow">
                            <td colspan="11" class="text-center py-4 text-muted">Belum ada data ONU yang sesuai filter.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($onus as $u): ?>
                            <?php
                            $rxVal = $u['rx_numeric'];
                            $rxBadge = 'bg-secondary';
                            if ($u['status'] === 'Online' && $rxVal !== null) {
                                if ($rxVal < -26.0) $rxBadge = 'bg-danger';
                                elseif ($rxVal < -24.5) $rxBadge = 'bg-warning text-dark';
                                else $rxBadge = 'bg-success';
                            }

                            $lossBadge = 'text-muted';
                            if ($u['loss_category'] === 'power_down') $lossBadge = 'badge bg-warning text-dark';
                            elseif ($u['loss_category'] === 'los') $lossBadge = 'badge bg-danger';
                            elseif ($u['loss_category'] === 'weak_rx') $lossBadge = 'badge bg-info text-dark';
                            elseif ($u['loss_category'] === 'online') $lossBadge = 'text-success fw-semibold';
                            ?>
                            <tr class="onu-row" data-search="<?= strtolower(htmlspecialchars($u['olt_name'] . ' ' . $u['pon_onu_key'] . ' ' . $u['onu_name'] . ' ' . ($u['alias_name'] ?? '') . ' ' . ($u['alias_id_pel'] ?? '') . ' ' . $u['mac_address'] . ' ' . $u['loss_reason'])) ?>">
                                <td class="text-nowrap fw-semibold"><?= htmlspecialchars($u['olt_name']) ?></td>
                                <td class="text-nowrap"><code><?= htmlspecialchars($u['pon_onu_key']) ?></code></td>
                                <td>
    <?php
    $isUnnamed = (str_starts_with($u['onu_name'], 'ONU-') || strtoupper($u['onu_name']) === 'NA');
    $shownName = (!empty($u['alias_name'])) ? $u['alias_name'] : $u['onu_name'];
    ?>
    <div class="d-flex align-items-center justify-content-between gap-1">
        <div>
            <span class="fw-bold <?= ($isUnnamed && empty($u['alias_name'])) ? 'text-muted' : 'text-dark' ?>"><?= htmlspecialchars($shownName) ?></span>
            <?php if (!empty($u['alias_id_pel'])): ?>
                <small class="text-primary ms-1">(<?= htmlspecialchars($u['alias_id_pel']) ?>)</small>
            <?php endif; ?>
        </div>
        <?php if ($canSyncOlt && !empty($u['mac_address'])): ?>
            <button type="button" class="btn btn-link btn-sm p-0 text-muted" data-bs-toggle="modal" data-bs-target="#aliasModal"
                    onclick='openAliasModal(<?= json_encode(["mac" => $u["mac_address"], "pon_onu" => $u["pon_onu_key"], "olt_name" => $u["onu_name"], "alias_name" => $u["alias_name"] ?? ""]) ?>)'
                    title="Ubah / Hubungkan Nama Pelanggan"><i class="fas fa-pen" style="font-size:0.72rem;"></i></button>
        <?php endif; ?>
    </div>
</td>
                                <td class="text-nowrap font-monospace" style="font-size:0.78rem;"><?= htmlspecialchars($u['mac_address']) ?></td>
                                <td class="text-center text-nowrap">
                                    <?php if ($u['status'] === 'Online'): ?>
                                        <span class="badge bg-success">Online</span>
                                    <?php else: ?>
                                        <span class="badge bg-danger"><?= htmlspecialchars($u['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end text-nowrap">
                                    <span class="badge <?= $rxBadge ?>"><?= htmlspecialchars($u['rx_power']) ?> dBm</span>
                                </td>
                                <td class="text-end text-nowrap text-muted" style="font-size:0.78rem;">
                                    <?= htmlspecialchars($u['tx_power']) ?> dBm / <?= htmlspecialchars($u['temperature']) ?>°C
                                </td>
                                <td class="text-end text-nowrap text-muted"><?= (int)$u['distance_m'] ?> m</td>
                                <td class="text-nowrap"><span class="<?= $lossBadge ?>"><?= htmlspecialchars($u['loss_reason']) ?></span></td>
                                <td class="text-nowrap text-muted" style="font-size:0.75rem;">
                                    <?php if ($u['status'] === 'Online'): ?>
                                        <?php $upDisp = ($u['last_online_time'] && stripos($u['last_online_time'], 'Not Register') === false) ? $u['last_online_time'] : (!empty($u['online_since']) ? date('Y-m-d H:i', strtotime($u['online_since'])) : '-'); ?>Up: <?= htmlspecialchars($upDisp) ?>
                                    <?php else: ?>
                                        <?php $downDisp = $u['last_offline_time'] ?: (!empty($u['offline_since']) ? date('Y-m-d H:i', strtotime($u['offline_since'])) : '-'); ?>Down: <?= htmlspecialchars($downDisp) ?>
                                    <?php endif; ?>
                                </td>
                                <?php if ($canSyncOlt): ?>
                                    <td class="text-center text-nowrap">
                                        <?php if ($u['status'] !== 'Online'): ?>
                                            <button type="button" class="btn btn-outline-danger btn-sm py-0 px-2"
                                                    onclick='confirmDeleteOnu(<?= json_encode([
                                                        "id" => $u["id"],
                                                        "olt" => $u["olt_name"],
                                                        "pon" => $u["pon_onu_key"],
                                                        "name" => $shownName,
                                                        "mac" => $u["mac_address"],
                                                    ]) ?>)' title="Hapus ONT dari OLT & Save Config">
                                                <i class="fas fa-trash-alt" style="font-size:0.75rem;"></i>
                                            </button>
                                        <?php else: ?>
                                            <button type="button" class="btn btn-outline-warning btn-sm py-0 px-2 text-dark"
                                                    onclick='confirmRebootOnu(<?= json_encode([
                                                        "id" => $u["id"],
                                                        "olt" => $u["olt_name"],
                                                        "pon" => $u["pon_onu_key"],
                                                        "name" => $shownName,
                                                        "mac" => $u["mac_address"],
                                                    ]) ?>)' title="Reboot ONT ini">
                                                <i class="fas fa-redo-alt" style="font-size:0.75rem;"></i>
                                            </button>
                                        <?php endif; ?>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        <tr id="noSearchMatchRow" style="display:none;">
                            <td colspan="11" class="text-center py-4 text-muted">Tidak ditemukan ONU yang cocok dengan kata kunci pencarian.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Bar Navigasi Pagination -->
        <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 px-3">
            <div id="paginationInfo" class="small text-muted">Menampilkan 0 data</div>
            <nav aria-label="Navigasi halaman ONU">
                <ul id="paginationControls" class="pagination pagination-sm mb-0"></ul>
            </nav>
        </div>
    </div>
</div>

<?php if ($canManageOlt): ?>
<div class="modal fade" id="oltModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" id="oltForm" class="modal-content">
            <input type="hidden" name="action" value="save_olt">
            <input type="hidden" name="olt_id" id="olt_id" value="0">
            <div class="modal-header">
                <h5 class="modal-title" id="oltModalTitle">Tambah OLT Baru</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div id="testOltAlert" class="alert py-2 px-3 small mb-2" style="display:none;"></div>

                <div class="mb-2">
                    <label class="form-label small fw-semibold">Nama OLT *</label>
                    <input type="text" name="name" id="olt_name" class="form-control form-control-sm" placeholder="Contoh: OLT Hioso Timur" required>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Merk / Tipe EPON *</label>
                        <select name="brand" id="olt_brand" class="form-select form-select-sm">
                            <option value="hioso">Hioso EPON</option>
                            <option value="hsgq">HSGQ EPON</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Port Web HTTP</label>
                        <input type="number" name="http_port" id="olt_port" class="form-control form-control-sm" value="80">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">IP Address OLT *</label>
                    <input type="text" name="ip_address" id="olt_ip" class="form-control form-control-sm" placeholder="Contoh: 192.168.61.2" required>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Username Web OLT</label>
                        <input type="text" name="username" id="olt_user" class="form-control form-control-sm" value="admin">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Password Web OLT</label>
                        <input type="password" name="password" id="olt_pass" class="form-control form-control-sm" placeholder="Kosongkan jika tidak diubah">
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">SNMP Community (Opsional)</label>
                    <input type="text" name="snmp_community" id="olt_snmp" class="form-control form-control-sm" value="public">
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="d-flex gap-1">
                    <button type="button" id="btnTestOlt" class="btn btn-outline-info btn-sm fw-semibold" onclick="testOltConnection()">
                        <i class="fas fa-plug me-1"></i> Tes Koneksi
                    </button>
                    <div id="deleteOltWrap" style="display:none;">
                        <button type="button" class="btn btn-outline-danger btn-sm" onclick="submitDeleteOlt()">Hapus</button>
                    </div>
                </div>
                <div>
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm">Simpan & Sync</button>
                </div>
            </div>
        </form>
    </div>
</div>
<form method="POST" id="deleteOltForm" style="display:none;">
    <input type="hidden" name="action" value="delete_olt">
    <input type="hidden" name="olt_id" id="delete_olt_id" value="0">
</form>
<?php endif; ?>

<script>
(function () {
    const searchInput = document.getElementById('searchOnuInput');
    const clearBtn = document.getElementById('clearSearchBtn');
    const pageSizeSelect = document.getElementById('pageSizeSelect');
    const allRows = Array.from(document.querySelectorAll('#onuTableBody tr.onu-row'));
    const noMatchRow = document.getElementById('noSearchMatchRow');
    const infoEl = document.getElementById('paginationInfo');
    const controlsEl = document.getElementById('paginationControls');

    let currentPage = 1;

    function renderTable() {
        const q = (searchInput ? searchInput.value : '').trim().toLowerCase();
        if (clearBtn) clearBtn.style.display = q ? 'inline-block' : 'none';

        const pageSize = parseInt(pageSizeSelect ? pageSizeSelect.value : '25', 10);
        const matched = allRows.filter(tr => {
            const hay = tr.getAttribute('data-search') || '';
            return !q || hay.includes(q);
        });

        const totalMatched = matched.length;
        const totalPages = (pageSize > 0 && totalMatched > 0) ? Math.ceil(totalMatched / pageSize) : 1;
        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        const startIdx = pageSize > 0 ? (currentPage - 1) * pageSize : 0;
        const endIdx = pageSize > 0 ? startIdx + pageSize : totalMatched;

        allRows.forEach(tr => tr.style.display = 'none');
        matched.slice(startIdx, endIdx).forEach(tr => tr.style.display = '');

        if (noMatchRow) {
            noMatchRow.style.display = (allRows.length > 0 && totalMatched === 0) ? '' : 'none';
        }

        if (infoEl) {
            if (totalMatched === 0) {
                infoEl.textContent = 'Menampilkan 0 dari ' + allRows.length + ' ONU';
            } else {
                const showFrom = startIdx + 1;
                const showTo = Math.min(endIdx, totalMatched);
                infoEl.textContent = 'Menampilkan ' + showFrom + '–' + showTo + ' dari ' + totalMatched + ' ONU' + (q ? ' (hasil pencarian)' : '');
            }
        }

        renderPaginationControls(totalPages);
    }

    function renderPaginationControls(totalPages) {
        if (!controlsEl) return;
        controlsEl.innerHTML = '';
        if (totalPages <= 1) return;

        const addItem = (label, page, disabled, active) => {
            const li = document.createElement('li');
            li.className = 'page-item' + (disabled ? ' disabled' : '') + (active ? ' active' : '');
            const a = document.createElement('a');
            a.className = 'page-link';
            a.href = '#';
            a.innerHTML = label;
            a.addEventListener('click', (e) => {
                e.preventDefault();
                if (!disabled && !active) {
                    currentPage = page;
                    renderTable();
                }
            });
            li.appendChild(a);
            controlsEl.appendChild(li);
        };

        addItem('&laquo;', currentPage - 1, currentPage === 1, false);

        const maxVisible = 5;
        let startPage = Math.max(1, currentPage - Math.floor(maxVisible / 2));
        let endPage = Math.min(totalPages, startPage + maxVisible - 1);
        if (endPage - startPage + 1 < maxVisible) {
            startPage = Math.max(1, endPage - maxVisible + 1);
        }

        if (startPage > 1) {
            addItem('1', 1, false, false);
            if (startPage > 2) addItem('...', startPage - 1, true, false);
        }

        for (let p = startPage; p <= endPage; p++) {
            addItem(String(p), p, false, p === currentPage);
        }

        if (endPage < totalPages) {
            if (endPage < totalPages - 1) addItem('...', endPage + 1, true, false);
            addItem(String(totalPages), totalPages, false, false);
        }

        addItem('&raquo;', currentPage + 1, currentPage === totalPages, false);
    }

    searchInput?.addEventListener('input', () => {
        currentPage = 1;
        renderTable();
    });

    clearBtn?.addEventListener('click', () => {
        if (searchInput) {
            searchInput.value = '';
            searchInput.focus();
        }
        currentPage = 1;
        renderTable();
    });

    pageSizeSelect?.addEventListener('change', () => {
        currentPage = 1;
        renderTable();
    });

    renderTable();
})();

function hideTestAlert() {
    const el = document.getElementById('testOltAlert');
    if (el) el.style.display = 'none';
}

function resetOltForm() {
    hideTestAlert();
    document.getElementById('oltModalTitle').textContent = 'Tambah OLT Baru';
    document.getElementById('olt_id').value = '0';
    document.getElementById('olt_name').value = '';
    document.getElementById('olt_brand').value = 'hioso';
    document.getElementById('olt_ip').value = '';
    document.getElementById('olt_port').value = '80';
    document.getElementById('olt_user').value = 'admin';
    document.getElementById('olt_pass').value = '';
    document.getElementById('olt_snmp').value = 'public';
    document.getElementById('deleteOltWrap').style.display = 'none';
}

function editOltForm(o) {
    hideTestAlert();
    document.getElementById('oltModalTitle').textContent = 'Edit OLT: ' + o.name;
    document.getElementById('olt_id').value = o.id;
    document.getElementById('olt_name').value = o.name;
    document.getElementById('olt_brand').value = o.brand;
    document.getElementById('olt_ip').value = o.ip_address;
    document.getElementById('olt_port').value = o.http_port || 80;
    document.getElementById('olt_user').value = o.username || 'admin';
    document.getElementById('olt_pass').value = '';
    document.getElementById('olt_snmp').value = o.snmp_community || 'public';
    document.getElementById('delete_olt_id').value = o.id;
    document.getElementById('deleteOltWrap').style.display = 'block';
}

async function testOltConnection() {
    const btn = document.getElementById('btnTestOlt');
    const alertBox = document.getElementById('testOltAlert');
    const form = document.getElementById('oltForm');
    if (!btn || !alertBox || !form) return;

    const origHtml = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Menguji...';

    alertBox.className = 'alert alert-info py-2 px-3 small mb-2';
    alertBox.textContent = 'Menghubungkan ke OLT...';
    alertBox.style.display = 'block';

    try {
        const fd = new FormData(form);
        const resp = await fetch('?ajax=test_olt', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        });
        const data = await resp.json();
        if (data.ok) {
            alertBox.className = 'alert alert-success py-2 px-3 small mb-2 fw-semibold';
            alertBox.innerHTML = '<i class="fas fa-check-circle me-1"></i> ' + data.message;
        } else {
            alertBox.className = 'alert alert-danger py-2 px-3 small mb-2';
            alertBox.innerHTML = '<i class="fas fa-times-circle me-1"></i> ' + data.message;
        }
    } catch (err) {
        alertBox.className = 'alert alert-danger py-2 px-3 small mb-2';
        alertBox.textContent = 'Gagal memproses tes koneksi: ' + err.message;
    } finally {
        btn.disabled = false;
        btn.innerHTML = origHtml;
    }
}

function submitDeleteOlt() {
    if (confirm('Hapus OLT ini beserta seluruh data ONU-nya?')) {
        document.getElementById('deleteOltForm').submit();
    }
}
</script>

<?php if ($canSyncOlt): ?>
<div class="modal fade" id="aliasModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="POST" class="modal-content">
            <input type="hidden" name="action" value="save_alias">
            <input type="hidden" name="mac_address" id="alias_mac" value="">
            <div class="modal-header">
                <h5 class="modal-title">Set Nama Pelanggan ONU</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="small text-muted mb-2">PON/ONU: <strong id="alias_pon_info">-</strong> | MAC: <code id="alias_mac_info">-</code></div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Pilih dari Pelanggan Billing</label>
                    <select name="pelanggan_id" id="alias_pel_id" class="form-select form-select-sm">
                        <option value="0">-- Pilih Pelanggan (atau isi manual di bawah) --</option>
                        <?php foreach ($allCustomers as $cust): ?>
                            <option value="<?= $cust['id'] ?>"><?= htmlspecialchars($cust['nama_lengkap']) ?> (<?= htmlspecialchars($cust['id_pelanggan']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Atau Ketik Nama Manual</label>
                    <input type="text" name="custom_name" id="alias_custom_name" class="form-control form-control-sm" placeholder="Kosongkan semua untuk reset ke nama OLT">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary btn-sm">Simpan</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
<script>
function openAliasModal(d) {
    document.getElementById('alias_mac').value = d.mac || '';
    document.getElementById('alias_pon_info').textContent = d.pon_onu || '-';
    document.getElementById('alias_mac_info').textContent = d.mac || '-';
    document.getElementById('alias_pel_id').value = '0';
    document.getElementById('alias_custom_name').value = d.alias_name || '';
}
</script>
<?php if ($canSyncOlt): ?>
<form method="POST" id="rebootOnuForm" style="display:none;">
    <input type="hidden" name="action" value="reboot_onu">
    <input type="hidden" name="onu_row_id" id="reboot_onu_row_id" value="0">
</form>
<script>
function confirmRebootOnu(d) {
    const msg = "REBOOT ONT PELANGGAN SEKARANG?\n\n"
        + "OLT : " + d.olt + "\n"
        + "PON : " + d.pon + "\n"
        + "Nama: " + d.name + "\n"
        + "MAC : " + d.mac + "\n\n"
        + "Koneksi internet pelanggan akan terputus ~30-60 detik selama ONT restart.";
    if (confirm(msg)) {
        document.getElementById('reboot_onu_row_id').value = d.id;
        document.getElementById('rebootOnuForm').submit();
    }
}
</script>
<form method="POST" id="deleteOnuForm" style="display:none;">
    <input type="hidden" name="action" value="delete_onu">
    <input type="hidden" name="onu_row_id" id="delete_onu_row_id" value="0">
</form>
<script>
function confirmDeleteOnu(d) {
    const msg = "HAPUS ONT DARI OLT & SAVE CONFIG?\n\n"
        + "OLT : " + d.olt + "\n"
        + "PON : " + d.pon + "\n"
        + "Nama: " + d.name + "\n"
        + "MAC : " + d.mac + "\n\n"
        + "ONT akan dihapus permanen dari port PON OLT agar kuota PON kembali lega.";
    if (confirm(msg)) {
        document.getElementById('delete_onu_row_id').value = d.id;
        document.getElementById('deleteOnuForm').submit();
    }
}
</script>
<?php endif; ?>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
