<?php

function duitkuGetPaymentMethods(array $pg, int $amount): array
{
    $merchant = $pg['merchant_id'] ?? '';
    $key = $pg['api_key'] ?? '';
    $env = $pg['environment'] ?? '';

    if (!$merchant || !$key || !in_array($env, ['production', 'sandbox'], true)) {
        return ['ok' => false, 'methods' => []];
    }

    $url = $env === 'production'
        ? 'https://passport.duitku.com/webapi/api/merchant/paymentmethod/getpaymentmethod'
        : 'https://sandbox.duitku.com/webapi/api/merchant/paymentmethod/getpaymentmethod';

    $datetime = date('Y-m-d H:i:s');
    $amount = (string)$amount;
    $signature = hash_hmac('sha256', $merchant . $amount . $datetime, $key);

    $payload = [
        'merchantcode' => $merchant,
        'amount' => $amount,
        'datetime' => $datetime,
        'signature' => $signature
    ];

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = is_string($response) ? json_decode($response, true) : null;

    if (
        $httpCode !== 200 ||
        !is_array($data) ||
        ($data['responseCode'] ?? '') !== '00' ||
        !is_array($data['paymentFee'] ?? null)
    ) {
        return ['ok' => false, 'methods' => []];
    }

    return ['ok' => true, 'methods' => $data['paymentFee']];
}
