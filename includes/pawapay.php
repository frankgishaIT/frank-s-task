<?php
/**
 * includes/pawapay.php: talks to PawaPay (API v2). Replaces includes/xentripay.php for Digital Payment.
 */

function pawapay_settings(): array
{
    static $cfg = null;
    if ($cfg === null) {
        $file = __DIR__ . '/../config/pawapay.php';
        $loaded = is_file($file) ? require $file : [];
        $cfg = array_merge([
            'enabled' => true, 'base_url' => '', 'api_token' => '', 'details' => 'Rise Motive',
            'min_amount' => 100, 'max_amount' => 2000000, 'allow_airtel' => false, 'callback_secret' => '',
        ], is_array($loaded) ? $loaded : []);
    }
    return $cfg;
}

function pawapay_configured(): bool
{
    $s = pawapay_settings();
    return !empty($s['enabled']) && $s['base_url'] !== '' && $s['api_token'] !== '';
}

// PawaPay needs the payment id to be a UUIDv4
function pawapay_uuid4(): string
{
    $d = random_bytes(16);
    $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
    $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
}

/** @return array{http:int,data:?array,error:?string} */
function pawapay_call(string $method, string $path, ?array $body = null): array
{
    $s = pawapay_settings();
    $ch = curl_init(rtrim((string) $s['base_url'], '/') . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $s['api_token'], 'Content-Type: application/json'],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = $raw === false ? curl_error($ch) : null;
    curl_close($ch);
    return ['http' => $http, 'data' => $raw ? json_decode($raw, true) : null, 'error' => $err];
}

function pawapay_failure_message(?string $code): string
{
    switch ($code) {
        case 'INSUFFICIENT_BALANCE': return 'Not enough Mobile Money balance.';
        case 'PAYMENT_NOT_APPROVED': return 'The payment was not approved on the phone (wrong PIN, cancelled or timed out).';
        case 'PAYER_NOT_FOUND': return 'This number has no Mobile Money account on that network.';
        case 'PAYER_LIMIT_REACHED':
        case 'WALLET_LIMIT_REACHED': return 'This wallet has reached its transaction limit.';
        case 'PAYMENT_IN_PROGRESS': return 'Another payment is already waiting on this phone.';
        case 'INVALID_PHONE_NUMBER': return 'Enter a valid MTN Rwanda number.';
        case 'AMOUNT_OUT_OF_BOUNDS': return 'This amount is outside the allowed limits.';
        case 'PROVIDER_TEMPORARILY_UNAVAILABLE': return 'This network is temporarily unavailable. Try again shortly.';
        case null: return 'The payment request was refused. Please contact the Admin.';
        default: return 'The payment failed.';
    }
}

/** Same shape the old xentripay_phone_check() returned, plus 'provider'. */
function pawapay_phone_check(string $raw): array
{
    $digits = preg_replace('/\D+/', '', $raw);
    if (!preg_match('/^(?:250)?0?(7[2389]\d{7})$/', $digits, $m)) {
        return ['ok' => false, 'error' => 'Enter a valid MTN Rwanda number, for example 0788123456.'];
    }
    $msisdn = '250' . $m[1];

    // PawaPay works out the network (MTN / Airtel) from the number
    $r = pawapay_call('POST', '/v2/predict-provider', ['phoneNumber' => $msisdn]);
    if ($r['http'] !== 200 || empty($r['data']['provider'])) {
        return ['ok' => false, 'error' => 'This phone number could not be verified. Check it and try again.'];
    }
    $provider = (string) $r['data']['provider'];
    $isMtn = $provider === 'MTN_MOMO_RWA';
    if (!$isMtn && empty(pawapay_settings()['allow_airtel'])) {
        return ['ok' => false, 'error' => 'Only MTN MoMo numbers (078 / 079) are accepted for Digital Payment.'];
    }
    return [
        'ok' => true, 'msisdn' => $msisdn, 'local' => '0' . substr($msisdn, 3),
        'network' => $isMtn ? 'MTN' : 'AIRTEL', 'provider' => $provider,
    ];
}

/** ['ok'=>bool, 'message'=>?, 'refid'=>depositId]. The depositId was already SAVED by dp_start before this call. */
function pawapay_initiate(string $depositId, int $amount, string $msisdn, string $provider, string $clientRef = ''): array
{
    $body = [
        'depositId'       => $depositId,
        'amount'          => (string) $amount, // whole RWF, no decimals
        'currency'        => 'RWF',
        'payer'           => ['type' => 'MMO', 'accountDetails' => ['phoneNumber' => $msisdn, 'provider' => $provider]],
        'customerMessage' => 'Rise Motive',
    ];
    if ($clientRef !== '') {
        $body['clientReferenceId'] = $clientRef;
    }
    $r = pawapay_call('POST', '/v2/deposits', $body);

    $noAnswer = $r['error'] || $r['http'] === 0 || $r['http'] >= 500;
    $status = $r['data']['status'] ?? '';
    if (!$noAnswer && $r['http'] === 200 && in_array($status, ['ACCEPTED', 'DUPLICATE_IGNORED'], true)) {
        return ['ok' => true, 'refid' => $depositId];
    }
    if (!$noAnswer) {
        error_log('[pawapay] deposit refused: HTTP ' . $r['http'] . ' ' . json_encode($r['data']));
        return ['ok' => false, 'message' => pawapay_failure_message($r['data']['failureReason']['failureCode'] ?? null)];
    }

    // No usable answer: ask PawaPay whether it received the request before deciding
    $c = pawapay_check_deposit($depositId);
    if ($c !== null && $c['found']) {
        return ['ok' => true, 'refid' => $depositId];
    }
    if ($c !== null) {
        return ['ok' => false, 'message' => 'The payment provider could not be reached. Nothing was charged. Please try again.'];
    }
    return ['ok' => true, 'refid' => $depositId]; // cannot tell: keep waiting, the scheduled check settles it
}

/** ['found'=>false] | ['found'=>true,'status'=>..,'code'=>..] | null (PawaPay could not be asked) */
function pawapay_check_deposit(string $depositId): ?array
{
    $r = pawapay_call('GET', '/v2/deposits/' . rawurlencode($depositId));
    if ($r['error'] || $r['http'] !== 200 || !is_array($r['data'])) {
        return null;
    }
    if (($r['data']['status'] ?? '') === 'NOT_FOUND') {
        return ['found' => false];
    }
    if (($r['data']['status'] ?? '') !== 'FOUND') {
        return null;
    }
    $d = $r['data']['data'] ?? [];
    return ['found' => true, 'status' => $d['status'] ?? null, 'code' => $d['failureReason']['failureCode'] ?? null];
}

/** Same shape as the old xentripay_status(): status is SUCCESS | FAILED | PENDING. */
function pawapay_status(string $depositId, int $ageSeconds = 0): array
{
    $c = pawapay_check_deposit($depositId);
    if ($c === null) {
        return ['ok' => false];
    }
    if (!$c['found']) {
        // Not found right after starting can be a delay; after 5 minutes it never reached PawaPay
        return $ageSeconds > 300
            ? ['ok' => true, 'status' => 'FAILED', 'reason' => 'The request never reached the payment provider.']
            : ['ok' => true, 'status' => 'PENDING'];
    }
    switch ($c['status']) {
        case 'COMPLETED': return ['ok' => true, 'status' => 'SUCCESS'];
        case 'FAILED':    return ['ok' => true, 'status' => 'FAILED', 'reason' => pawapay_failure_message($c['code'])];
        default:          return ['ok' => true, 'status' => 'PENDING']; // ACCEPTED / PROCESSING / IN_RECONCILIATION
    }
}