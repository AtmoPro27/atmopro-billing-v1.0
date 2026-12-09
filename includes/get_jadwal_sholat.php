<?php
// Mengambil jadwal sholat & tanggal Hijriah untuk Sragen menggunakan API Aladhan
// Koordinat Sragen: Latitude -7.4264, Longitude 111.0222

function formatBulanHijriahId($monthNumber) {
    $bulan = [
        1 => 'Muharram',
        2 => 'Safar',
        3 => 'Rabiul Awal',
        4 => 'Rabiul Akhir',
        5 => 'Jumadil Awal',
        6 => 'Jumadil Akhir',
        7 => 'Rajab',
        8 => 'Syaban',
        9 => 'Ramadhan',
        10 => 'Syawal',
        11 => 'Dzulqaidah',
        12 => 'Dzulhijjah',
    ];
    return $bulan[(int)$monthNumber] ?? 'Hijriah';
}

function fallbackHijriahId() {
    $y = (int)date('Y');
    $m = (int)date('n');
    $d = (int)date('j');
    if ($m < 3) { $y -= 1; $m += 12; }
    $a = floor($y / 100);
    $b = 2 - $a + floor($a / 4);
    $jd = floor(365.25 * ($y + 4716)) + floor(30.6001 * ($m + 1)) + $d + $b - 1524;
    $l = $jd - 1948440 + 10632;
    $n = floor(($l - 1) / 10631);
    $l = $l - 10631 * $n + 354;
    $j = (floor((10985 - $l) / 5316)) * (floor((50 * $l) / 17719)) + (floor($l / 5670)) * (floor((43 * $l) / 15238));
    $l = $l - (floor((30 - $j) / 15)) * (floor((17719 * $j) / 50)) - (floor($j / 16)) * (floor((15238 * $j) / 43)) + 29;
    $hm = (int)floor((24 * $l) / 709);
    $hd = (int)($l - floor((709 * $hm) / 24));
    $hy = (int)(30 * $n + $j - 30);
    return $hd . ' ' . formatBulanHijriahId($hm) . ' ' . $hy . ' H';
}

function getJadwalSholatSragen() {
    $date = date('d-m-Y');
    $url = "https://aladhan.com{$date}?latitude=-7.4264&longitude=111.0222&method=20";

    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http_code == 200 && $response) {
        $data = json_decode($response, true);
        if (isset($data['data']['timings'])) {
            $t = $data['data']['timings'];
            $h = $data['data']['date']['hijri'] ?? null;
            $hijriText = $h
                ? ((int)$h['day'] . ' ' . formatBulanHijriahId($h['month']['number'] ?? 0) . ' ' . $h['year'] . ' H')
                : fallbackHijriahId();

            return [
                'imsak' => substr($t['Imsak'], 0, 5),
                'subuh' => substr($t['Fajr'], 0, 5),
                'dzuhur' => substr($t['Dhuhr'], 0, 5),
                'ashar' => substr($t['Asr'], 0, 5),
                'maghrib' => substr($t['Maghrib'], 0, 5),
                'isya' => substr($t['Isha'], 0, 5),
                'terbit' => substr($t['Sunrise'], 0, 5),
                'hijriah' => $hijriText
            ];
        }
    }

    return [
        'imsak' => '04:11',
        'subuh' => '04:21',
        'dzuhur' => '11:38',
        'ashar' => '14:57',
        'maghrib' => '17:28',
        'isya' => '18:41',
        'hijriah' => fallbackHijriahId()
    ];
}

// Cache harian (refresh otomatis saat ganti hari atau > 1 jam)
$cache_file = __DIR__ . '/../cache/jadwal_sholat_cache.json';
$cache_time = 3600;

if (file_exists($cache_file) && date('Y-m-d', filemtime($cache_file)) === date('Y-m-d') && (time() - filemtime($cache_file)) < $cache_time) {
    $sholat_today = json_decode(file_get_contents($cache_file), true);
    if (empty($sholat_today['hijriah'])) {
        $sholat_today['hijriah'] = fallbackHijriahId();
    }
} else {
    $sholat_today = getJadwalSholatSragen();
    @file_put_contents($cache_file, json_encode($sholat_today));
}
?>