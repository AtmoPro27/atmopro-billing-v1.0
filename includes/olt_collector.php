<?php
require_once __DIR__ . '/settings_helper.php';

function ensureOltTables(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS olts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL,
            brand ENUM('hioso','hsgq') NOT NULL DEFAULT 'hioso',
            ip_address VARCHAR(64) NOT NULL,
            http_port INT NOT NULL DEFAULT 80,
            username VARCHAR(100) DEFAULT 'admin',
            password_enc TEXT DEFAULT NULL,
            snmp_community VARCHAR(100) DEFAULT 'public',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_sync_at DATETIME DEFAULT NULL,
            last_status VARCHAR(50) DEFAULT 'pending',
            last_error TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS olt_onus (
            id INT AUTO_INCREMENT PRIMARY KEY,
            olt_id INT NOT NULL,
            pon_port VARCHAR(32) NOT NULL,
            onu_id INT NOT NULL,
            pon_onu_key VARCHAR(64) NOT NULL,
            onu_name VARCHAR(150) DEFAULT '',
            mac_address VARCHAR(32) DEFAULT '',
            status VARCHAR(32) DEFAULT 'Down',
            rx_power VARCHAR(20) DEFAULT '--',
            rx_numeric DECIMAL(6,2) DEFAULT NULL,
            tx_power VARCHAR(20) DEFAULT '--',
            temperature VARCHAR(20) DEFAULT '--',
            distance_m INT DEFAULT NULL,
            loss_reason VARCHAR(80) DEFAULT '-',
            loss_category VARCHAR(32) DEFAULT 'online',
            last_online_time VARCHAR(32) DEFAULT '',
            last_offline_time VARCHAR(32) DEFAULT '',
            uptime_seconds BIGINT DEFAULT 0,
            online_since DATETIME DEFAULT NULL,
            offline_since DATETIME DEFAULT NULL,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_olt_onu (olt_id, pon_onu_key),
            KEY idx_olt_status (olt_id, status),
            KEY idx_loss_cat (loss_category)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    try { $pdo->exec("ALTER TABLE olt_onus ADD COLUMN offline_since DATETIME DEFAULT NULL AFTER uptime_seconds"); } catch (Throwable $e) {}
    try { $pdo->exec("ALTER TABLE olt_onus ADD COLUMN online_since DATETIME DEFAULT NULL AFTER uptime_seconds"); } catch (Throwable $e) {}

    $pdo->exec("CREATE TABLE IF NOT EXISTS olt_onu_aliases (id INT AUTO_INCREMENT PRIMARY KEY, mac_clean VARCHAR(20) NOT NULL UNIQUE, pelanggan_id INT DEFAULT NULL, id_pelanggan VARCHAR(64) DEFAULT NULL, custom_name VARCHAR(150) NOT NULL, match_source VARCHAR(50) DEFAULT 'manual', updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

function oltEncodePassword(string $plain): string
{
    if ($plain === '') return '';
    return 'b64:' . base64_encode($plain);
}

function oltDecodePassword(?string $enc): string
{
    if (empty($enc)) return '';
    if (str_starts_with($enc, 'b64:')) {
        return (string)base64_decode(substr($enc, 4));
    }
    if (function_exists('decryptSetting')) {
        $dec = decryptSetting($enc);
        if ($dec !== '' && $dec !== false) return (string)$dec;
    }
    return (string)$enc;
}

function httpGetBasicAuth(string $url, string $user, string $pass, int $timeout = 12): array
{
    $doReq = function () use ($url, $user, $pass, $timeout): array {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => "{$user}:{$pass}",
            CURLOPT_HTTPHEADER => ['Connection: close'],
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);
        return [
            'ok' => ($body !== false && $httpCode === 200),
            'code' => $httpCode,
            'error' => $curlErr,
            'body' => (string)$body,
        ];
    };

    $res = $doReq();
    // Jika Hioso membalas 401 karena single-session lock sesaat, jeda 1.5 detik lalu retry 1x
    if ($res['code'] === 401) {
        usleep(1500000);
        $res = $doReq();
    }
    return $res;
}

function fetchHiosoOnus(array $olt): array
{
    $ip = trim($olt['ip_address']);
    $port = (int)($olt['http_port'] ?: 80);
    $user = (string)($olt['username'] ?? '');
    $pass = oltDecodePassword($olt['password_enc'] ?? '');
    $baseUrl = "http://{$ip}" . ($port !== 80 ? ":{$port}" : "");

    // Mode 1: Firmware dengan halaman gabungan onuAllPonOnuList.asp (onutable 22 kolom)
    $resAll = httpGetBasicAuth("{$baseUrl}/onuAllPonOnuList.asp", $user, $pass);

    if ($resAll['code'] === 401) {
        return ['ok' => false, 'error' => 'Login Web OLT ditolak (401 Unauthorized) - cek username/password', 'onus' => []];
    }

    if ($resAll['ok'] && preg_match('/var\s+onutable\s*=\s*new\s+Array\s*\((.*?)\)\s*;/s', $resAll['body'], $m)) {
        preg_match_all("/'([^']*)'/", $m[1], $tokens);
        $items = $tokens[1] ?? [];
        $totalRows = intdiv(count($items), 22);

        $offReasonMap = [
            0 => 'Other / Unknown',
            1 => 'LOS / Timeout',
            2 => 'ONU-init',
            3 => 'OLT-init',
            4 => 'Reject (BlackList)',
            5 => 'Reject (WhiteList)',
        ];

        $onus = [];
        for ($i = 0; $i < $totalRows; $i++) {
            $base = $i * 22;
            $ponOnu = trim($items[$base] ?? '');
            if ($ponOnu === '') continue;

            $parts = explode(':', $ponOnu);
            $ponPort = $parts[0] ?? '0/1';
            $onuId = (int)($parts[1] ?? ($i + 1));

            $name = trim($items[$base + 1] ?? '');
            if ($name === '' || strtoupper($name) === 'NA') $name = "ONU-{$ponOnu}";
            $mac = strtoupper(trim($items[$base + 2] ?? ''));
            $rawStatus = trim($items[$base + 3] ?? 'Down');
            $rtt = (float)($items[$base + 10] ?? 0);
            $temp = trim($items[$base + 11] ?? '--');
            $txPower = trim($items[$base + 14] ?? '--');
            $rxPower = trim($items[$base + 15] ?? '--');
            $onlineTime = trim($items[$base + 16] ?? '');
            $offlineTime = trim($items[$base + 17] ?? '');
            $offCode = (int)($items[$base + 18] ?? 0);
            $uptimeSec = (int)($items[$base + 19] ?? 0);
            $dyingGasp = (int)($items[$base + 21] ?? 0);

            $dist = ($rtt * 1.6393 - 157);
            $distanceM = $dist > 157 ? (int)round($dist - 157) : 1;
            $rxNum = is_numeric($rxPower) ? (float)$rxPower : null;

            if (strcasecmp($rawStatus, 'Up') === 0) {
                $status = 'Online';
                if ($rxNum !== null && $rxNum < -26.0) {
                    $lossReason = 'Redaman Tinggi (' . number_format($rxNum, 2) . ' dBm)';
                    $lossCategory = 'weak_rx';
                } else {
                    $lossReason = 'Normal';
                    $lossCategory = 'online';
                }
            } elseif (strcasecmp($rawStatus, 'LoopDetected') === 0) {
                $status = 'LoopDetected';
                $lossReason = 'Loop Detected';
                $lossCategory = 'los';
            } else {
                $status = 'Offline';
                if ($dyingGasp === 1) {
                    $lossReason = 'Power Down (Dying Gasp)';
                    $lossCategory = 'power_down';
                } else {
                    $reasonText = $offReasonMap[$offCode] ?? ('Code ' . $offCode);
                    $lossReason = $offCode === 1 ? 'LOS / Wire Down (Timeout)' : $reasonText;
                    $lossCategory = 'los';
                }
            }

            $onus[] = [
                'pon_port' => $ponPort,
                'onu_id' => $onuId,
                'pon_onu_key' => $ponOnu,
                'onu_name' => $name,
                'mac_address' => $mac,
                'status' => $status,
                'rx_power' => $rxPower !== '' ? $rxPower : '--',
                'rx_numeric' => $rxNum,
                'tx_power' => $txPower !== '' ? $txPower : '--',
                'temperature' => $temp !== '' ? $temp : '--',
                'distance_m' => $distanceM,
                'loss_reason' => $lossReason,
                'loss_category' => $lossCategory,
                'last_online_time' => $onlineTime,
                'last_offline_time' => $offlineTime,
                'uptime_seconds' => $uptimeSec,
            ];
        }

        return ['ok' => true, 'error' => null, 'onus' => $onus];
    }

    // Mode 2: Firmware Hioso 2-PON / klasik (onuConfigPonList.asp -> onuConfigOnuList.asp?oltponno=0/1/x)
    $resPonList = httpGetBasicAuth("{$baseUrl}/onuConfigPonList.asp", $user, $pass);
    if (!$resPonList['ok']) {
        $reason = $resPonList['code'] === 401
            ? 'Login Web OLT ditolak (401 Unauthorized)'
            : ($resPonList['error'] ?: "HTTP Error {$resPonList['code']}");
        return ['ok' => false, 'error' => $reason, 'onus' => []];
    }

    if (!preg_match('/var\s+ponListTable\s*=\s*new\s+Array\s*\((.*?)\)\s*;/s', $resPonList['body'], $pm)) {
        return ['ok' => false, 'error' => 'Format ponListTable tidak dikenali pada OLT Hioso', 'onus' => []];
    }

    preg_match_all("/'([^']*)'/", $pm[1], $ponTokens);
    $ponItems = $ponTokens[1] ?? [];
    $ponPorts = [];
    for ($p = 0; $p < count($ponItems); $p += 2) {
        $pName = trim($ponItems[$p] ?? '');
        if ($pName !== '' && str_contains($pName, '/')) {
            $ponPorts[] = $pName;
        }
    }

    $onus = [];
    foreach ($ponPorts as $pName) {
        $resOnuPon = httpGetBasicAuth("{$baseUrl}/onuConfigOnuList.asp?oltponno=" . urlencode($pName), $user, $pass);
        if (!$resOnuPon['ok']) continue;
        if (!preg_match('/var\s+ponOnuTable\s*=\s*new\s+Array\s*\((.*?)\)\s*;/s', $resOnuPon['body'], $om)) continue;

        preg_match_all("/'([^']*)'/", $om[1], $oTokens);
        $oItems = $oTokens[1] ?? [];
        $rowsCount = intdiv(count($oItems), 13);

        for ($i = 0; $i < $rowsCount; $i++) {
            $b = $i * 13;
            $ponOnu = trim($oItems[$b] ?? '');
            if ($ponOnu === '') continue;

            $parts = explode(':', $ponOnu);
            $ponPort = $parts[0] ?? $pName;
            $onuId = (int)($parts[1] ?? ($i + 1));

            $name = trim($oItems[$b + 1] ?? '');
            if ($name === '' || strtoupper($name) === 'NA') $name = "ONU-{$ponOnu}";
            $mac = strtoupper(trim($oItems[$b + 2] ?? ''));
            $rawStatus = trim($oItems[$b + 3] ?? 'Down');
            $temp = trim($oItems[$b + 7] ?? '--');
            $txPower = trim($oItems[$b + 10] ?? '--');
            $rxPower = trim($oItems[$b + 11] ?? '--');
            $rtt = (float)($oItems[$b + 12] ?? 0);

            $dist = ($rtt * 1.6393 - 157);
            $distanceM = $dist > 157 ? (int)round($dist - 157) : 1;
            $rxNum = is_numeric($rxPower) ? (float)$rxPower : null;

            if (strcasecmp($rawStatus, 'Up') === 0) {
                $status = 'Online';
                if ($rxNum !== null && $rxNum < -26.0) {
                    $lossReason = 'Redaman Tinggi (' . number_format($rxNum, 2) . ' dBm)';
                    $lossCategory = 'weak_rx';
                } else {
                    $lossReason = 'Normal';
                    $lossCategory = 'online';
                }
            } else {
                $status = 'Offline';
                $lossReason = 'Offline / Down';
                $lossCategory = 'los';
            }

            $onus[] = [
                'pon_port' => $ponPort,
                'onu_id' => $onuId,
                'pon_onu_key' => $ponOnu,
                'onu_name' => $name,
                'mac_address' => $mac,
                'status' => $status,
                'rx_power' => $rxPower !== '' ? $rxPower : '--',
                'rx_numeric' => $rxNum,
                'tx_power' => $txPower !== '' ? $txPower : '--',
                'temperature' => $temp !== '' ? $temp : '--',
                'distance_m' => $distanceM,
                'loss_reason' => $lossReason,
                'loss_category' => $lossCategory,
                'last_online_time' => '',
                'last_offline_time' => '',
                'uptime_seconds' => 0,
            ];
        }
    }

    return ['ok' => true, 'error' => null, 'onus' => $onus];
}

function fetchHsgqOnus(array $olt): array
{
    $ip = trim($olt['ip_address']);
    $port = (int)($olt['http_port'] ?: 80);
    $user = (string)($olt['username'] ?? 'admin');
    $pass = oltDecodePassword($olt['password_enc'] ?? '');
    $baseUrl = "http://{$ip}" . ($port !== 80 ? ":{$port}" : "");

    $doLogin = function (string $keyHash) use ($baseUrl, $user): array {
        $payload = json_encode([
            'method' => 'set',
            'param' => [
                'name' => $user,
                'key' => $keyHash,
                'captcha_v' => '',
                'captcha_f' => '',
            ],
        ]);
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => "{$baseUrl}/userlogin?form=login",
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Connection: close'],
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $httpCode === 0) {
            return ['ok' => false, 'error' => 'Koneksi ke OLT HSGQ gagal: ' . ($curlErr ?: 'Timeout / Unreachable')];
        }

        $rawHeaders = substr($resp, 0, $headerSize);
        $rawBody = substr($resp, $headerSize);
        $json = json_decode($rawBody, true);

        $token = '';
        if (preg_match('/X-Token:\s*([^\r\n]+)/i', $rawHeaders, $tm)) {
            $token = trim($tm[1]);
        }

        if (($json['code'] ?? 0) == 1 && $token !== '') {
            return ['ok' => true, 'token' => $token];
        }

        return [
            'ok' => false,
            'code' => (int)($json['code'] ?? 0),
            'error' => trim((string)($json['message'] ?? 'Login HSGQ ditolak')),
        ];
    };

    // Firmware HSGQ memakai md5(user:pass), dengan fallback md5(pass) untuk seri lain
    $loginRes = $doLogin(md5("{$user}:{$pass}"));
    if (!$loginRes['ok'] && ($loginRes['code'] ?? 0) === 4027) {
        $loginRes = $doLogin(md5($pass));
    }

    if (!$loginRes['ok']) {
        return ['ok' => false, 'error' => $loginRes['error'], 'onus' => []];
    }

    $token = $loginRes['token'];
    $headers = ['Content-Type: application/json', 'X-Token: ' . $token, 'Connection: close'];

    $httpGetHsgq = function (string $path) use ($baseUrl, $headers): ?array {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => "{$baseUrl}{$path}",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $dec = json_decode((string)$raw, true);
        return is_array($dec) ? $dec : null;
    };

    // 1. Cek daftar port PON dari /board?info=pon (fallback ke port 1..4)
    $boardJson = $httpGetHsgq('/board?info=pon');
    $portIds = [];
    if (!empty($boardJson['data']) && is_array($boardJson['data'])) {
        foreach ($boardJson['data'] as $pInfo) {
            if (!empty($pInfo['port_id'])) {
                $portIds[] = (int)$pInfo['port_id'];
            }
        }
    }
    if (empty($portIds)) {
        $portIds = [1, 2, 3, 4];
    }

    // 2. Tarik daftar ONU per port PON dari /onu_allow_list?port_id=X
    $onus = [];
    foreach ($portIds as $portId) {
        $listJson = $httpGetHsgq("/onu_allow_list?port_id={$portId}");
        $rows = $listJson['data'] ?? [];
        if (!is_array($rows)) continue;

        foreach ($rows as $idx => $r) {
            if (!is_array($r)) continue;
            $pId = (int)($r['port_id'] ?? $portId);
            $onuId = (int)($r['onu_id'] ?? ($idx + 1));
            $ponPort = "0/{$pId}";
            $ponOnu = "{$ponPort}:{$onuId}";

            $name = trim((string)($r['onu_name'] ?? ''));
            if ($name === '' || strtoupper($name) === 'NA' || strtoupper($name) === 'NULL') {
                $name = "ONU-{$ponOnu}";
            }

            $mac = strtoupper(trim((string)($r['macaddr'] ?? '')));
            $rawState = strtolower(trim((string)($r['status'] ?? 'offline')));
            $isUp = in_array($rawState, ['1', 'up', 'online', 'working'], true);

            $rxRaw = trim((string)($r['receive_power'] ?? ''));
            $rxNum = is_numeric($rxRaw) ? round((float)$rxRaw, 2) : null;
            if ($rxNum !== null && $rxNum < -100) {
                $rxNum = round($rxNum / 100, 2);
            }
            $rxFormatted = ($rxNum !== null && $isUp) ? number_format($rxNum, 2, '.', '') : '--';

            $regTime = str_replace('\/', '/', trim((string)($r['register_time'] ?? '')));
            $downTime = str_replace('\/', '/', trim((string)($r['last_down_time'] ?? '')));
            if (stripos($downTime, 'Not Down') !== false) {
                $downTime = '';
            }
            $downCause = trim((string)($r['last_down_reason'] ?? ''));

            if ($isUp) {
                $status = 'Online';
                if ($rxNum !== null && $rxNum < -26.0) {
                    $lossReason = 'Redaman Tinggi (' . $rxFormatted . ' dBm)';
                    $lossCategory = 'weak_rx';
                } else {
                    $lossReason = 'Normal';
                    $lossCategory = 'online';
                }
            } else {
                $status = 'Offline';
                $lc = strtolower($downCause);
                if (str_contains($lc, 'power') || str_contains($lc, 'dying') || str_contains($lc, 'gasp')) {
                    $lossReason = 'Power Down (' . ($downCause ?: 'Dying Gasp') . ')';
                    $lossCategory = 'power_down';
                } else {
                    $lossReason = $downCause !== '' ? "LOS ({$downCause})" : 'LOS / Offline';
                    $lossCategory = 'los';
                }
            }

            $onus[] = [
                'pon_port' => $ponPort,
                'onu_id' => $onuId,
                'pon_onu_key' => $ponOnu,
                'onu_name' => $name,
                'mac_address' => $mac,
                'status' => $status,
                'rx_power' => $rxFormatted,
                'rx_numeric' => $isUp ? $rxNum : null,
                'tx_power' => '--',
                'temperature' => '--',
                'distance_m' => 0,
                'loss_reason' => $lossReason,
                'loss_category' => $lossCategory,
                'last_online_time' => $regTime,
                'last_offline_time' => $downTime,
                'uptime_seconds' => 0,
            ];
        }
    }

    // 3. Logout sesi agar tidak menumpuk di OLT HSGQ
    $httpGetHsgq('/userlogout');

    return ['ok' => true, 'error' => null, 'onus' => $onus];
}

function normalizeMacClean(?string $mac): string
{
    $clean = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string)$mac));
    return strlen($clean) === 12 ? $clean : '';
}

function findBestMacMatch(string $macClean, array $macMap): ?array
{
    if (strlen($macClean) !== 12) return null;
    if (isset($macMap[$macClean])) {
        return $macMap[$macClean];
    }

    // 1. Cek 11 karakter hex pertama identik (hanya digit terakhir yang berbeda)
    $prefix11 = substr($macClean, 0, 11);
    $lastNib = hexdec(substr($macClean, 11, 1));
    $best11 = null;
    $best11Diff = 99;
    foreach ($macMap as $candMac => $info) {
        if (substr($candMac, 0, 11) === $prefix11) {
            $d = abs($lastNib - hexdec(substr($candMac, 11, 1)));
            if ($d < $best11Diff) {
                $best11Diff = $d;
                $best11 = $info;
            }
        }
    }
    if ($best11 !== null) {
        return $best11;
    }

    // 2. Fallback: Cek offset MAC WAN vs MAC PON pada OUI vendor yang sama (selisih -16 s.d. +16)
    $oui = substr($macClean, 0, 6);
    $nic = hexdec(substr($macClean, 6, 6));
    $best = null;
    $bestDiff = 999;

    foreach ($macMap as $candMac => $info) {
        if (substr($candMac, 0, 6) !== $oui) continue;
        $candNic = hexdec(substr($candMac, 6, 6));
        $diff = abs($nic - $candNic);
        if ($diff > 0 && $diff <= 16 && $diff < $bestDiff) {
            $bestDiff = $diff;
            $best = $info;
        }
    }
    return $best;
}

function autoMatchOnuCustomers(PDO $pdo): array
{
    ensureOltTables($pdo);
    $customers = $pdo->query("SELECT id, id_pelanggan, nama_lengkap, ip_address, serial_number, genieacs_device_id FROM pelanggan")->fetchAll(PDO::FETCH_ASSOC);
    $custByIdPel = [];
    $custByIp = [];
    $macMap = [];

    foreach ($customers as $c) {
        $idPel = strtolower(trim((string)($c['id_pelanggan'] ?? '')));
        if ($idPel !== '') $custByIdPel[$idPel] = $c;

        $ip = trim((string)($c['ip_address'] ?? ''));
        if ($ip !== '') $custByIp[$ip] = $c;

        foreach ([$c['serial_number'] ?? '', $c['genieacs_device_id'] ?? ''] as $field) {
            if (preg_match('/([0-9A-Fa-f]{2}[:\-]?){5}[0-9A-Fa-f]{2}/', (string)$field, $mm)) {
                $mc = normalizeMacClean($mm[0]);
                if ($mc !== '') {
                    $macMap[$mc] = ['cust' => $c, 'username' => $idPel, 'source' => 'DB Pelanggan'];
                }
            }
        }
    }

            // 1. Tarik langsung dari GenieACS NBI termasuk WANDevice & SerialNumber
    $custByDevId = [];
    $snTailToCust = [];
    foreach ($customers as $c) {
        $did = trim((string)($c['genieacs_device_id'] ?? ''));
        if ($did !== '') {
            $custByDevId[$did] = $c;
            if (preg_match('/48575443([0-9A-Fa-f]{6})[0-9A-Fa-f]{2}/i', $did, $sm)) {
                $snTailToCust[strtoupper($sm[1])] = ['cust' => $c, 'username' => strtolower((string)$c['id_pelanggan']), 'source' => 'GenieACS SN'];
            }
        }
    }

    try {
        $gBase = rtrim((string)getSetting('genieacs_url', 'http://localhost:7557'), '/');
        if (!preg_match('#^https?://#i', $gBase)) $gBase = 'http://' . $gBase;
        $gProj = urlencode('_id,VirtualParameters,InternetGatewayDevice.DeviceInfo.SerialNumber,InternetGatewayDevice.WANDevice,InternetGatewayDevice.LANDevice.1.LANHostConfigManagement');
        $chG = curl_init("{$gBase}/devices?projection={$gProj}");
        curl_setopt_array($chG, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $gUser = (string)getSetting('genieacs_username', '');
        $gPass = (string)getSetting('genieacs_password', '');
        if ($gUser !== '' && $gPass !== '') {
            curl_setopt($chG, CURLOPT_USERPWD, "{$gUser}:{$gPass}");
        }
        $rawG = curl_exec($chG);
        curl_close($chG);

        $gDevices = json_decode((string)$rawG, true);
        foreach ((array)$gDevices as $dev) {
            if (!is_array($dev)) continue;
            $devId = trim((string)($dev['_id'] ?? ''));
            $flat = json_encode($dev);

            // Ambil semua Username PPPoE di device ini
            $pppoeUser = '';
            if (preg_match_all('/"Username"\s*:\s*\{[^}]*"_value"\s*:\s*"([^"]+)"/', $flat, $um)) {
                foreach ($um[1] as $candU) {
                    $uLow = strtolower(trim($candU));
                    if ($uLow !== '' && !in_array($uLow, ['admin', 'user', 'telecomadmin', 'support'], true)) {
                        $pppoeUser = $uLow;
                        break;
                    }
                }
            }
            if ($pppoeUser === '' && !empty($dev['VirtualParameters']['pppoeUsername']['_value'])) {
                $pppoeUser = strtolower(trim((string)$dev['VirtualParameters']['pppoeUsername']['_value']));
            }

            $matchedCust = null;
            if ($devId !== '' && isset($custByDevId[$devId])) {
                $matchedCust = $custByDevId[$devId];
            } elseif ($pppoeUser !== '' && isset($custByIdPel[$pppoeUser])) {
                $matchedCust = $custByIdPel[$pppoeUser];
            }

            // Simpan mapping 6 hex tengah Serial Number Huawei (48575443XXXXXXYY) -> XXXXXX
            if (preg_match('/48575443([0-9A-Fa-f]{6})[0-9A-Fa-f]{2}/i', $devId, $sm)) {
                $snTail = strtoupper($sm[1]);
                if ($matchedCust || $pppoeUser !== '') {
                    $snTailToCust[$snTail] = [
                        'cust' => $matchedCust,
                        'username' => $pppoeUser ?: ($matchedCust['id_pelanggan'] ?? ''),
                        'source' => 'GenieACS SN',
                    ];
                }
            }

            // Ambil semua WAN/LAN MACAddress dari GenieACS
            if (preg_match_all('/"MACAddress"\s*:\s*\{[^}]*"_value"\s*:\s*"(([0-9A-Fa-f]{2}:){5}[0-9A-Fa-f]{2})"/', $flat, $mm)) {
                foreach (array_unique($mm[1]) as $rawMac) {
                    $mc = normalizeMacClean($rawMac);
                    if ($mc !== '' && ($matchedCust || $pppoeUser !== '')) {
                        $macMap[$mc] = [
                            'cust' => $matchedCust,
                            'username' => $pppoeUser ?: ($matchedCust['id_pelanggan'] ?? ''),
                            'source' => 'GenieACS',
                        ];
                    }
                }
            }
        }
    } catch (Throwable $e) {}

    // 2. Tarik dari Mikrotik Active PPPoE (caller-id = MAC ONT) & IP ARP
    $apiFile = file_exists(__DIR__ . '/routeros_api_new.php') ? __DIR__ . '/routeros_api_new.php' : __DIR__ . '/routeros_api.class.php';
    if (file_exists($apiFile)) {
        try {
            require_once $apiFile;
            $routers = $pdo->query("SELECT * FROM routers WHERE status = 'active'")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($routers as $rt) {
                $api = new RouterosAPI();
                $api->debug = false;
                $api->timeout = 4;
                $api->attempts = 1;
                $port = (int)($rt['port_api'] ?? 8728);
                if ($api->connect($rt['ip_address'], $rt['username'], $rt['password'], $port)) {
                    $actives = $api->comm('/ppp/active/print');
                    foreach ((array)$actives as $act) {
                        $uName = strtolower(trim((string)($act['name'] ?? '')));
                        $caller = normalizeMacClean($act['caller-id'] ?? '');
                        if ($uName !== '' && $caller !== '') {
                            $macMap[$caller] = [
                                'cust' => $custByIdPel[$uName] ?? null,
                                'username' => $uName,
                                'source' => 'Mikrotik PPPoE',
                            ];
                        }
                    }
                    $arps = $api->comm('/ip/arp/print');
                    foreach ((array)$arps as $arp) {
                        $arpIp = trim((string)($arp['address'] ?? ''));
                        $arpMac = normalizeMacClean($arp['mac-address'] ?? '');
                        if ($arpIp !== '' && $arpMac !== '' && isset($custByIp[$arpIp]) && !isset($macMap[$arpMac])) {
                            $c = $custByIp[$arpIp];
                            $macMap[$arpMac] = [
                                'cust' => $c,
                                'username' => strtolower((string)$c['id_pelanggan']),
                                'source' => 'Mikrotik ARP',
                            ];
                        }
                    }
                    $api->disconnect();
                }
            }
        } catch (Throwable $e) {}
    }

    $onus = $pdo->query("SELECT mac_address, onu_name FROM olt_onus WHERE mac_address != ''")->fetchAll(PDO::FETCH_ASSOC);
    $manualSet = array_flip($pdo->query("SELECT mac_clean FROM olt_onu_aliases WHERE match_source = 'manual'")->fetchAll(PDO::FETCH_COLUMN));
    $upsert = $pdo->prepare("
        INSERT INTO olt_onu_aliases (mac_clean, pelanggan_id, id_pelanggan, custom_name, match_source, updated_at)
        VALUES (?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
            pelanggan_id = VALUES(pelanggan_id),
            id_pelanggan = VALUES(id_pelanggan),
            custom_name = VALUES(custom_name),
            match_source = VALUES(match_source),
            updated_at = NOW()
    ");

    $matched = 0;
    $matchedNa = 0;
    foreach ($onus as $row) {
        $mc = normalizeMacClean($row['mac_address']);
        if ($mc === '' || isset($manualSet[$mc])) continue;

        $hit = findBestMacMatch($mc, $macMap);
        if (!$hit && isset($snTailToCust[substr($mc, 6, 6)])) {
            $hit = $snTailToCust[substr($mc, 6, 6)];
        }
        if (!$hit) continue;

        $isNa = (strtoupper(trim($row['onu_name'])) === 'NA' || str_starts_with($row['onu_name'], 'ONU-'));
        if (!empty($hit['cust'])) {
            $c = $hit['cust'];
            $upsert->execute([$mc, $c['id'], $c['id_pelanggan'], $c['nama_lengkap'], $hit['source']]);
            $matched++;
            if ($isNa) $matchedNa++;
        } elseif (!empty($hit['username'])) {
            $upsert->execute([$mc, null, $hit['username'], strtoupper($hit['username']), $hit['source']]);
            $matched++;
            if ($isNa) $matchedNa++;
        }
    }

    return [
        'total_onus' => count($onus),
        'mac_sources_loaded' => count($macMap),
        'matched_total' => $matched,
        'matched_tanpa_nama_na' => $matchedNa,
    ];
}


function cleanupStaleOnus(PDO $pdo, int $daysThreshold = 15): array
{
    ensureOltTables($pdo);
    $cutoffSeconds = $daysThreshold * 86400;

    // Ambil waktu referensi terbaru per OLT (mengantisipasi jam internal OLT yang tidak sinkron NTP)
    $oltRefTimes = [];
    $refRows = $pdo->query("
        SELECT olt_id, MAX(STR_TO_DATE(last_online_time, '%Y-%m-%d %H:%i:%s')) AS max_olt_time
        FROM olt_onus
        WHERE last_online_time != '' AND last_online_time != '0000-00-00 00:00:00'
        GROUP BY olt_id
    ")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($refRows as $rr) {
        if (!empty($rr['max_olt_time'])) {
            $oltRefTimes[(int)$rr['olt_id']] = strtotime($rr['max_olt_time']);
        }
    }

    $offlineOnus = $pdo->query("
        SELECT u.*, o.name AS olt_name
        FROM olt_onus u
        JOIN olts o ON u.olt_id = o.id
        WHERE u.status != 'Online' AND o.is_active = 1
    ")->fetchAll(PDO::FETCH_ASSOC);

    $deleted = [];
    $errors = [];

    foreach ($offlineOnus as $u) {
        $isStale = false;
        $ageDays = 0;
        $oltId = (int)$u['olt_id'];
        $offStr = trim((string)($u['last_offline_time'] ?? ''));

        if ($offStr !== '' && $offStr !== '0000-00-00 00:00:00') {
            $offTs = strtotime($offStr);
            $refTs = $oltRefTimes[$oltId] ?? time();
            if ($offTs && $refTs > $offTs && ($refTs - $offTs) >= $cutoffSeconds) {
                $isStale = true;
                $ageDays = (int)floor(($refTs - $offTs) / 86400);
            }
        } elseif (!empty($u['offline_since'])) {
            $sinceTs = strtotime((string)$u['offline_since']);
            if ($sinceTs && (time() - $sinceTs) >= $cutoffSeconds) {
                $isStale = true;
                $ageDays = (int)floor((time() - $sinceTs) / 86400);
            }
        }

        if ($isStale) {
            $res = deleteOnuFromOlt($pdo, (int)$u['id']);
            if ($res['ok']) {
                $deleted[] = "{$u['olt_name']} {$u['pon_onu_key']} ({$u['onu_name']} / {$u['mac_address']}, offline {$ageDays} hari)";
            } else {
                $errors[] = "{$u['olt_name']} {$u['pon_onu_key']}: {$res['message']}";
            }
        }
    }

    return [
        'deleted_count' => count($deleted),
        'deleted' => $deleted,
        'errors' => $errors,
    ];
}


function deleteOnuFromOlt(PDO $pdo, int $oltOnuRowId): array
{
    ensureOltTables($pdo);
    $stmt = $pdo->prepare("
        SELECT u.*, o.name AS olt_name, o.brand, o.ip_address, o.http_port, o.username, o.password_enc
        FROM olt_onus u
        JOIN olts o ON u.olt_id = o.id
        WHERE u.id = ?
    ");
    $stmt->execute([$oltOnuRowId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return ['ok' => false, 'message' => 'Data ONU tidak ditemukan di database.'];
    }
    if (strcasecmp((string)$row['status'], 'Online') === 0) {
        return ['ok' => false, 'message' => 'ONU masih berstatus Online! Matikan/cabut ONT lama terlebih dahulu.'];
    }

    $ip = trim((string)$row['ip_address']);
    $port = (int)($row['http_port'] ?: 80);
    $user = (string)($row['username'] ?? 'admin');
    $pass = oltDecodePassword($row['password_enc'] ?? '');
    $baseUrl = "http://{$ip}" . ($port !== 80 ? ":{$port}" : "");
    $ponPort = (string)$row['pon_port'];
    $ponOnuKey = (string)$row['pon_onu_key'];

    if ($row['brand'] === 'hioso') {
        httpGetBasicAuth("{$baseUrl}/onuDeleteOnuList.asp?oltponno=" . urlencode($ponPort), $user, $pass, 10);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => "{$baseUrl}/goform/deleteOnu",
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query(['onuId' => $ponOnuKey]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => "{$user}:{$pass}",
            CURLOPT_HTTPHEADER => ['Connection: close'],
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $delResp = curl_exec($ch);
        $delCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $delErr = curl_error($ch);
        curl_close($ch);

        if ($delResp === false || ($delCode !== 200 && $delCode !== 302)) {
            return ['ok' => false, 'message' => 'Gagal menghapus ONU di OLT Hioso: ' . ($delErr ?: "HTTP {$delCode}")];
        }

        usleep(500000);
        $saveRes = httpGetBasicAuth("{$baseUrl}/goform/saveConfiguration", $user, $pass, 15);
        $savedNote = $saveRes['ok'] ? ' & Save Config berhasil' : '';

        $pdo->prepare("DELETE FROM olt_onus WHERE id = ?")->execute([$oltOnuRowId]);
        $mc = normalizeMacClean($row['mac_address'] ?? '');
        if ($mc !== '') {
            $pdo->prepare("DELETE FROM olt_onu_aliases WHERE mac_clean = ?")->execute([$mc]);
        }

        return [
            'ok' => true,
            'message' => "ONU {$ponOnuKey} ({$row['mac_address']}) dihapus dari {$row['olt_name']}{$savedNote}."
        ];
    } elseif ($row['brand'] === 'hsgq') {
        $tryHsgqLogin = function (string $keyHash) use ($baseUrl, $user): array {
            $loginPayload = json_encode([
                'method' => 'set',
                'param' => ['name' => $user, 'key' => $keyHash, 'captcha_v' => '', 'captcha_f' => ''],
            ]);
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => "{$baseUrl}/userlogin?form=login",
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $loginPayload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Connection: close'],
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_FRESH_CONNECT => true,
            ]);
            $loginResp = curl_exec($ch);
            $hSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $cErr = curl_error($ch);
            curl_close($ch);

            if ($loginResp === false) {
                return ['ok' => false, 'code' => 0, 'msg' => $cErr ?: 'Timeout'];
            }
            $rawH = substr((string)$loginResp, 0, $hSize);
            $rawB = substr((string)$loginResp, $hSize);
            $j = json_decode($rawB, true);
            $tok = '';
            if (preg_match('/X-Token:\s*([^\r\n]+)/i', $rawH, $tm)) {
                $tok = trim($tm[1]);
            }
            if ((int)($j['code'] ?? 0) === 1 && $tok !== '') {
                return ['ok' => true, 'token' => $tok];
            }
            return [
                'ok' => false,
                'code' => (int)($j['code'] ?? 0),
                'msg' => trim((string)($j['message'] ?? 'Login gagal')),
            ];
        };

        $lRes = $tryHsgqLogin(md5("{$user}:{$pass}"));
        if (!$lRes['ok'] && ($lRes['code'] ?? 0) === 4027) {
            $lRes = $tryHsgqLogin(md5($pass));
        }
        if (!$lRes['ok'] && ($lRes['code'] ?? 0) === 4028) {
            sleep(3);
            $lRes = $tryHsgqLogin(md5("{$user}:{$pass}"));
        }
        if (!$lRes['ok']) {
            return ['ok' => false, 'message' => 'Login ke OLT HSGQ gagal: ' . ($lRes['msg'] ?? 'Unknown') . ' (code ' . ($lRes['code'] ?? 0) . ')'];
        }
        $token = $lRes['token'];

        $headers = ['Content-Type: application/json', 'X-Token: ' . $token, 'Connection: close'];
        $portNum = (int)preg_replace('/^0\//', '', $ponPort);
        $delPayload = json_encode([
            'method' => 'delete',
            'param' => [
                'port_id' => $portNum,
                'onu_id' => (int)$row['onu_id'],
                'macaddr' => strtolower((string)$row['mac_address']),
            ],
        ]);

        // Endpoint resmi asli dari bundel JS HSGQ: POST /onu_allow_list?form=onucfg
        $macLower = strtolower((string)$row['mac_address']);
        $onuNum = (int)$row['onu_id'];
        $payloadArr = [
            'method' => 'delete',
            'param' => [
                'port_id' => (int)$portNum,
                'onu_id' => $onuNum,
                'macaddr' => $macLower,
            ],
        ];

        $ch2 = curl_init();
        curl_setopt_array($ch2, [
            CURLOPT_URL => "{$baseUrl}/onu_allow_list?form=onucfg",
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payloadArr),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $dResp = curl_exec($ch2);
        curl_close($ch2);

        $tmp = json_decode((string)$dResp, true);
        $deletedOk = (is_array($tmp) && (int)($tmp['code'] ?? 0) === 1);
        $lastErrMsg = (is_array($tmp) && !empty($tmp['message']))
            ? trim((string)$tmp['message']) . ' (code ' . ($tmp['code'] ?? '?') . ')'
            : 'Respon tidak valid dari OLT HSGQ';

        if ($deletedOk) {
            // Save config resmi HSGQ: GET /system_save
            $ch3 = curl_init();
            curl_setopt_array($ch3, [
                CURLOPT_URL => "{$baseUrl}/system_save",
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_FRESH_CONNECT => true,
            ]);
            curl_exec($ch3);
            curl_close($ch3);
        }

        // Selalu logout sesi HSGQ
        $ch4 = curl_init();
        curl_setopt_array($ch4, [
            CURLOPT_URL => "{$baseUrl}/userlogout",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        curl_exec($ch4);
        curl_close($ch4);

        if (!$deletedOk) {
            return ['ok' => false, 'message' => 'Gagal menghapus ONU di OLT HSGQ: ' . $lastErrMsg];
        }

        $pdo->prepare("DELETE FROM olt_onus WHERE id = ?")->execute([$oltOnuRowId]);
        $mc = normalizeMacClean($row['mac_address'] ?? '');
        if ($mc !== '') {
            $pdo->prepare("DELETE FROM olt_onu_aliases WHERE mac_clean = ?")->execute([$mc]);
        }

        return [
            'ok' => true,
            'message' => "ONU {$ponOnuKey} ({$row['mac_address']}) dihapus dari {$row['olt_name']} & Save Config berhasil."
        ];
    }

    return ['ok' => false, 'message' => 'Tipe OLT tidak didukung.'];
}


function syncOltDevices(PDO $pdo, ?int $oltId = null): array
{
    ensureOltTables($pdo);

    if ($oltId !== null) {
        $stmt = $pdo->prepare("SELECT * FROM olts WHERE id = ? AND is_active = 1");
        $stmt->execute([$oltId]);
        $olts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $olts = $pdo->query("SELECT * FROM olts WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    $summary = ['total_olts' => count($olts), 'success' => 0, 'failed' => 0, 'details' => []];

    foreach ($olts as $olt) {
        $res = $olt['brand'] === 'hsgq' ? fetchHsgqOnus($olt) : fetchHiosoOnus($olt);

        if (!$res['ok']) {
            $upd = $pdo->prepare("UPDATE olts SET last_sync_at = NOW(), last_status = 'error', last_error = ? WHERE id = ?");
            $upd->execute([$res['error'], $olt['id']]);
            $summary['failed']++;
            $summary['details'][] = "{$olt['name']}: Gagal ({$res['error']})";
            continue;
        }

        $pdo->beginTransaction();
        try {
            $seenKeys = [];
            $upsert = $pdo->prepare("
                INSERT INTO olt_onus (
                    olt_id, pon_port, onu_id, pon_onu_key, onu_name, mac_address, status,
                    rx_power, rx_numeric, tx_power, temperature, distance_m,
                    loss_reason, loss_category, last_online_time, last_offline_time, uptime_seconds, online_since, offline_since, updated_at
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, IF(? = 'Online', NOW(), NULL), IF(? = 'Online', NULL, NOW()), NOW()
                )
                ON DUPLICATE KEY UPDATE
                    pon_port = VALUES(pon_port),
                    onu_id = VALUES(onu_id),
                    onu_name = VALUES(onu_name),
                    mac_address = VALUES(mac_address),
                    status = VALUES(status),
                    rx_power = VALUES(rx_power),
                    rx_numeric = VALUES(rx_numeric),
                    tx_power = VALUES(tx_power),
                    temperature = VALUES(temperature),
                    distance_m = VALUES(distance_m),
                    loss_reason = VALUES(loss_reason),
                    loss_category = VALUES(loss_category),
                    last_online_time = VALUES(last_online_time),
                    last_offline_time = VALUES(last_offline_time),
                    uptime_seconds = VALUES(uptime_seconds),
                    online_since = IF(VALUES(status) = 'Online', COALESCE(online_since, NOW()), NULL),
                    offline_since = IF(VALUES(status) = 'Online', NULL, COALESCE(offline_since, NOW())),
                    updated_at = NOW()
            ");

            foreach ($res['onus'] as $onu) {
                $seenKeys[] = $onu['pon_onu_key'];
                $upsert->execute([
                    $olt['id'],
                    $onu['pon_port'],
                    $onu['onu_id'],
                    $onu['pon_onu_key'],
                    $onu['onu_name'],
                    $onu['mac_address'],
                    $onu['status'],
                    $onu['rx_power'],
                    $onu['rx_numeric'],
                    $onu['tx_power'],
                    $onu['temperature'],
                    $onu['distance_m'],
                    $onu['loss_reason'],
                    $onu['loss_category'],
                    $onu['last_online_time'],
                    $onu['last_offline_time'],
                    $onu['uptime_seconds'],
                    $onu['status'],
                    $onu['status'],
                ]);
            }

            if (!empty($seenKeys)) {
                $placeholders = implode(',', array_fill(0, count($seenKeys), '?'));
                $delStmt = $pdo->prepare("DELETE FROM olt_onus WHERE olt_id = ? AND pon_onu_key NOT IN ({$placeholders})");
                $delStmt->execute(array_merge([$olt['id']], $seenKeys));
            }

            $upd = $pdo->prepare("UPDATE olts SET last_sync_at = NOW(), last_status = 'ok', last_error = NULL WHERE id = ?");
            $upd->execute([$olt['id']]);
            $pdo->commit();

            $summary['success']++;
            $summary['details'][] = "{$olt['name']}: " . count($res['onus']) . " ONU tersinkron";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $upd = $pdo->prepare("UPDATE olts SET last_sync_at = NOW(), last_status = 'error', last_error = ? WHERE id = ?");
            $upd->execute([$e->getMessage(), $olt['id']]);
            $summary['failed']++;
            $summary['details'][] = "{$olt['name']}: DB Error ({$e->getMessage()})";
        }
    }

    return $summary;
}


function rebootOnuOnOlt(PDO $pdo, int $oltOnuRowId): array
{
    ensureOltTables($pdo);
    $stmt = $pdo->prepare("
        SELECT u.*, o.name AS olt_name, o.brand, o.ip_address, o.http_port, o.username, o.password_enc
        FROM olt_onus u
        JOIN olts o ON u.olt_id = o.id
        WHERE u.id = ?
    ");
    $stmt->execute([$oltOnuRowId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        return ['ok' => false, 'message' => 'Data ONU tidak ditemukan di database.'];
    }
    if (strcasecmp((string)$row['status'], 'Online') !== 0) {
        return ['ok' => false, 'message' => 'ONT sedang Offline, tidak dapat di-reboot dari OLT.'];
    }

    $ip = trim((string)$row['ip_address']);
    $port = (int)($row['http_port'] ?: 80);
    $user = (string)($row['username'] ?? 'admin');
    $pass = oltDecodePassword($row['password_enc'] ?? '');
    $baseUrl = "http://{$ip}" . ($port !== 80 ? ":{$port}" : "");
    $ponPort = (string)$row['pon_port'];
    $ponOnuKey = (string)$row['pon_onu_key'];

    if ($row['brand'] === 'hioso') {
        // 1. Inisialisasi konteks halaman onuConfig.asp di OLT Hioso
        httpGetBasicAuth(
            "{$baseUrl}/onuConfig.asp?oltponno=" . urlencode($ponPort) . "&onuno=" . urlencode($ponOnuKey),
            $user,
            $pass,
            10
        );

        // 2. Kirim POST /goform/setOnu dengan onuOperation=rebootOp
        $origName = (string)$row['onu_name'];
        if (str_starts_with($origName, 'ONU-')) {
            $origName = 'NA';
        }
        $postFields = http_build_query([
            'onuId' => $ponOnuKey,
            'onuName' => $origName,
            'onuOperation' => 'rebootOp',
        ]);

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => "{$baseUrl}/goform/setOnu",
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => "{$user}:{$pass}",
            CURLOPT_HTTPHEADER => ['Connection: close'],
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($resp === false || ($httpCode !== 200 && $httpCode !== 302)) {
            return ['ok' => false, 'message' => 'Gagal mengirim perintah reboot ke OLT Hioso: ' . ($err ?: "HTTP {$httpCode}")];
        }

        return [
            'ok' => true,
            'message' => "Perintah <strong>Reboot ONT</strong> berhasil dikirim ke <strong>" . htmlspecialchars($ponOnuKey) . "</strong> di <strong>" . htmlspecialchars($row['olt_name']) . "</strong>. ONT akan restart dalam beberapa detik."
        ];
    } elseif ($row['brand'] === 'hsgq') {
        $tryLogin = function (string $keyHash) use ($baseUrl, $user): array {
            $payload = json_encode([
                'method' => 'set',
                'param' => ['name' => $user, 'key' => $keyHash, 'captcha_v' => '', 'captcha_f' => ''],
            ]);
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => "{$baseUrl}/userlogin?form=login",
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Connection: close'],
                CURLOPT_FORBID_REUSE => true,
                CURLOPT_FRESH_CONNECT => true,
            ]);
            $resp = curl_exec($ch);
            $hSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
            $cErr = curl_error($ch);
            curl_close($ch);

            if ($resp === false) return ['ok' => false, 'code' => 0, 'msg' => $cErr ?: 'Timeout'];
            $rawH = substr((string)$resp, 0, $hSize);
            $rawB = substr((string)$resp, $hSize);
            $j = json_decode($rawB, true);
            $tok = '';
            if (preg_match('/X-Token:\s*([^\r\n]+)/i', $rawH, $tm)) $tok = trim($tm[1]);
            if ((int)($j['code'] ?? 0) === 1 && $tok !== '') return ['ok' => true, 'token' => $tok];
            return ['ok' => false, 'code' => (int)($j['code'] ?? 0), 'msg' => trim((string)($j['message'] ?? 'Login gagal'))];
        };

        $lRes = $tryLogin(md5("{$user}:{$pass}"));
        if (!$lRes['ok'] && ($lRes['code'] ?? 0) === 4027) $lRes = $tryLogin(md5($pass));
        if (!$lRes['ok'] && ($lRes['code'] ?? 0) === 4028) {
            sleep(3);
            $lRes = $tryLogin(md5("{$user}:{$pass}"));
        }
        if (!$lRes['ok']) {
            return ['ok' => false, 'message' => 'Login ke OLT HSGQ gagal: ' . ($lRes['msg'] ?? 'Unknown')];
        }

        $token = $lRes['token'];
        $headers = ['Content-Type: application/json', 'X-Token: ' . $token, 'Connection: close'];
        $portNum = (int)preg_replace('/^0\//', '', $ponPort);
        $onuNum = (int)$row['onu_id'];

        $rebootPayload = json_encode([
            'method' => 'reboot',
            'param' => [
                'port_id' => $portNum,
                'onu_id' => [$onuNum],
            ],
        ]);

        $ch2 = curl_init();
        curl_setopt_array($ch2, [
            CURLOPT_URL => "{$baseUrl}/onu_allow_list?form=batch",
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $rebootPayload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        $rResp = curl_exec($ch2);
        curl_close($ch2);

        $ch3 = curl_init();
        curl_setopt_array($ch3, [
            CURLOPT_URL => "{$baseUrl}/userlogout",
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_FRESH_CONNECT => true,
        ]);
        curl_exec($ch3);
        curl_close($ch3);

        $rJson = json_decode((string)$rResp, true);
        if (!is_array($rJson) || (int)($rJson['code'] ?? 0) !== 1) {
            $errMsg = is_array($rJson) ? trim((string)($rJson['message'] ?? 'Error')) : 'Respon tidak valid';
            return ['ok' => false, 'message' => 'Gagal reboot ONT di OLT HSGQ: ' . $errMsg];
        }

        return [
            'ok' => true,
            'message' => "Perintah <strong>Reboot ONT</strong> berhasil dikirim ke <strong>" . htmlspecialchars($ponOnuKey) . "</strong> di <strong>" . htmlspecialchars($row['olt_name']) . "</strong>."
        ];
    }

    return ['ok' => false, 'message' => 'Tipe OLT tidak didukung untuk reboot ONT.'];
}
