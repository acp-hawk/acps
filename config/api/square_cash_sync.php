<?php
require_once __DIR__ . '/../env.php';

function acp_square_cash_load_environment(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;

    $root = dirname(__DIR__, 2);
    $autoload = $root . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }

    if (!class_exists('Dotenv\\Dotenv')) {
        return;
    }

    try {
        if (method_exists('Dotenv\\Dotenv', 'createUnsafeImmutable')) {
            $dotenv = Dotenv\Dotenv::createUnsafeImmutable($root);
        } else {
            $dotenv = Dotenv\Dotenv::createImmutable($root);
        }

        if (method_exists($dotenv, 'safeLoad')) {
            $dotenv->safeLoad();
        } else {
            $dotenv->load();
        }
    } catch (Throwable $e) {
        // A missing .env is valid for deployments that inject environment variables.
    }
}

function acp_square_cash_env(string $key): string
{
    acp_square_cash_load_environment();
    if (function_exists('acps_env')) {
        return (string)acps_env($key, '');
    }
    return (string)($_ENV[$key] ?? (getenv($key) ?: ''));
}

function acp_square_cash_project_root(): string
{
    return dirname(__DIR__, 2);
}

function acp_square_cash_api_base_url(): string
{
    return strtolower(trim(acp_square_cash_env('ENVIRONMENT'))) === 'sandbox'
        ? 'https://connect.squareupsandbox.com'
        : 'https://connect.squareup.com';
}

function acp_square_cash_api_request(string $method, string $path, ?array $payload = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL is unavailable.');
    }

    $token = trim(acp_square_cash_env('SQUARE_ACCESS_TOKEN'));
    if ($token === '') {
        throw new RuntimeException('SQUARE_ACCESS_TOKEN is not configured.');
    }

    $url = acp_square_cash_api_base_url() . $path;
    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
        'Content-Type: application/json',
        'Square-Version: 2025-05-21',
    ];

    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Could not initialize Square request.');
    }

    curl_setopt_array($handle, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);

    if ($payload !== null) {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            curl_close($handle);
            throw new RuntimeException('Could not encode Square request payload.');
        }
        curl_setopt($handle, CURLOPT_POSTFIELDS, $json);
    }

    $caFile = realpath(acp_square_cash_project_root() . '/cacert.pem');
    if ($caFile !== false && is_file($caFile)) {
        curl_setopt($handle, CURLOPT_CAINFO, $caFile);
    }

    $body = curl_exec($handle);
    $curlError = curl_error($handle);
    $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if ($body === false) {
        throw new RuntimeException('Square request failed: ' . ($curlError ?: 'network error'));
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Square returned an invalid JSON response (HTTP ' . $status . ').');
    }

    if ($status < 200 || $status >= 300) {
        $messages = [];
        foreach (($decoded['errors'] ?? []) as $error) {
            $message = trim((string)($error['detail'] ?? $error['code'] ?? ''));
            if ($message !== '') {
                $messages[] = $message;
            }
        }
        $detail = $messages ? ': ' . implode('; ', $messages) : '';
        throw new RuntimeException('Square request returned HTTP ' . $status . $detail);
    }

    return $decoded;
}

function acp_square_cash_get_location_id(): string
{
    static $cachedLocationId = null;

    $configured = trim(acp_square_cash_env('SQUARE_LOCATION_ID'));
    if ($configured !== '') {
        return $configured;
    }
    if ($cachedLocationId !== null) {
        return $cachedLocationId;
    }

    $response = acp_square_cash_api_request('GET', '/v2/locations');
    $active = array_values(array_filter(
        $response['locations'] ?? [],
        static fn($location): bool => strtoupper((string)($location['status'] ?? '')) === 'ACTIVE'
            && !empty($location['id'])
    ));

    foreach ($active as $location) {
        if (!empty($location['is_primary']) || !empty($location['main_location'])) {
            $cachedLocationId = (string)$location['id'];
            return $cachedLocationId;
        }
    }

    if (!$active) {
        throw new RuntimeException('Square did not return an active location.');
    }

    $cachedLocationId = (string)$active[0]['id'];
    return $cachedLocationId;
}

function acp_square_cash_normalize_date(string $dateText): ?string
{
    $dateText = trim($dateText);
    if ($dateText === '') {
        return null;
    }

    if (preg_match('/^(\d{4})[-\/](\d{1,2})[-\/](\d{1,2})$/', $dateText, $matches)) {
        $iso = sprintf('%04d-%02d-%02d', (int)$matches[1], (int)$matches[2], (int)$matches[3]);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $iso, new DateTimeZone('UTC'));
        return $date && $date->format('Y-m-d') === $iso ? $iso : null;
    }

    $timestamp = strtotime($dateText);
    return $timestamp === false ? null : date('Y-m-d', $timestamp);
}

function acp_inspect_receipt_for_square_cash(string $receiptPath, ?string $filenameFallback = null): array
{
    $raw = is_file($receiptPath) ? @file_get_contents($receiptPath) : $receiptPath;
    if (!is_string($raw)) {
        $raw = '';
    }

    $status = 'other';
    $amount = 0.0;
    $statusPatterns = [
        'cash_paid' => '/^CASH ORDER:\s*\$([0-9]+(?:\.[0-9]{2})?)\s+PAID\s*$/mi',
        'cash_due' => '/^CASH ORDER:\s*\$([0-9]+(?:\.[0-9]{2})?)\s+DUE\s*$/mi',
        'cash_void' => '/^CASH ORDER:\s*\$([0-9]+(?:\.[0-9]{2})?)\s+VOID\s*$/mi',
    ];
    foreach ($statusPatterns as $candidate => $pattern) {
        if (preg_match($pattern, $raw, $matches)) {
            $status = $candidate;
            $amount = (float)$matches[1];
            break;
        }
    }
    if ($status === 'other' && preg_match('/^(?:SQUARE|QR) ORDER:/mi', $raw)) {
        $status = 'non_cash';
    }

    $orderId = '';
    if (preg_match('/^Order\s*(?:#|Number):\s*(\d+)/mi', $raw, $matches)) {
        $orderId = $matches[1];
    }
    $fallback = $filenameFallback ?? (is_file($receiptPath) ? basename($receiptPath) : '');
    if ($orderId === '' && $fallback !== '') {
        $orderId = pathinfo($fallback, PATHINFO_FILENAME);
    }

    $station = 'MS';
    if (preg_match('/^Order\s*(?:#|Number):[^\r\n]*?\b(FS|MS)\b/im', $raw, $matches)) {
        $station = strtoupper($matches[1]);
    } elseif (stripos($raw, 'Fire Station') !== false) {
        $station = 'FS';
    }

    $orderDate = '';
    if (preg_match('/^Order Date:\s*(.+?)\s*$/mi', $raw, $matches)) {
        $orderDate = trim($matches[1]);
    }

    $customerEmail = '';
    if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $raw, $matches)) {
        $customerEmail = $matches[0];
    }

    $items = [];
    if (preg_match_all('/^\s*\[(\d+)\]\s*(.*?)\s*\(([^()]*)\)\s*$/m', $raw, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $items[] = [
                'quantity' => (int)$match[1],
                'name' => trim($match[2]),
                'photo_id' => trim($match[3]),
            ];
        }
    }

    $confirmationType = '';
    $confirmationId = '';
    if (preg_match('/^(SQUARE CASH CONFIRMATION|SQUARE CONFIRMATION|QR CONFIRMATION):\s*(\S.*?)\s*$/mi', $raw, $matches)) {
        $confirmationType = strtoupper($matches[1]);
        $confirmationId = trim($matches[2]);
    }

    return [
        'status' => $status,
        'order_id' => (string)$orderId,
        'station' => $station,
        'order_date' => $orderDate,
        'date_iso' => acp_square_cash_normalize_date($orderDate) ?? null,
        'customer_email' => $customerEmail,
        'amount' => $amount,
        'items' => $items,
        'confirmation_type' => $confirmationType,
        'confirmation_id' => $confirmationId,
        'receipt_content' => $raw,
    ];
}

function acp_square_cash_receipts_match(array $left, array $right): bool
{
    return $left['order_id'] !== ''
        && $right['order_id'] !== ''
        && (string)$left['order_id'] === (string)$right['order_id']
        && $left['order_date'] !== ''
        && $right['order_date'] !== ''
        && trim((string)$left['order_date']) === trim((string)$right['order_date']);
}

function acp_square_cash_update_receipt_mirrors(string $receiptPath, string $receiptContent): array
{
    $receipt = acp_inspect_receipt_for_square_cash($receiptContent, basename($receiptPath));
    if ($receipt['order_id'] === '' || $receipt['order_date'] === '') {
        return [];
    }

    $mirrorDirectory = acp_square_cash_project_root() . '/photos/receipts';
    if ($receipt['station'] === 'FS') {
        $mirrorDirectory .= '/fire';
    }
    $mirrorPath = $mirrorDirectory . '/' . $receipt['order_id'] . '.txt';
    if (realpath($mirrorPath) === realpath($receiptPath) || !is_file($mirrorPath)) {
        return [];
    }

    $mirrorContent = @file_get_contents($mirrorPath);
    if (!is_string($mirrorContent)) {
        return [];
    }
    $mirror = acp_inspect_receipt_for_square_cash($mirrorContent, basename($mirrorPath));
    if (!acp_square_cash_receipts_match($receipt, $mirror)) {
        return [];
    }

    return @file_put_contents($mirrorPath, $receiptContent, LOCK_EX) !== false ? [$mirrorPath] : [];
}

function acp_stamp_square_cash_confirmation(string $receiptPath, string $paymentId): array
{
    $content = @file_get_contents($receiptPath);
    if (!is_string($content)) {
        throw new RuntimeException('Could not read receipt to stamp Square confirmation.');
    }

    $receipt = acp_inspect_receipt_for_square_cash($content, basename($receiptPath));
    if ($receipt['confirmation_id'] !== '') {
        return [
            'stamped' => false,
            'already_stamped' => true,
            'payment_id' => $receipt['confirmation_id'],
            'receipt_content' => $content,
            'mirror_paths' => [],
        ];
    }

    $updated = rtrim($content, "\r\n") . "\r\nSQUARE CASH CONFIRMATION: " . trim($paymentId) . "\r\n";
    if (@file_put_contents($receiptPath, $updated, LOCK_EX) === false) {
        throw new RuntimeException('Could not write Square confirmation to receipt.');
    }

    return [
        'stamped' => true,
        'already_stamped' => false,
        'payment_id' => trim($paymentId),
        'receipt_content' => $updated,
        'mirror_paths' => acp_square_cash_update_receipt_mirrors($receiptPath, $updated),
    ];
}

function acp_square_cash_fetch_payment_index(string $dateISO): array
{
    $locationId = acp_square_cash_get_location_id();
    $dateISO = acp_square_cash_normalize_date($dateISO) ?? '';
    if ($dateISO === '') {
        throw new InvalidArgumentException('A valid date is required to search Square payments.');
    }

    $beginTime = $dateISO . 'T00:00:00Z';
    $endTime = gmdate('Y-m-d\TH:i:s\Z');
    $cursor = null;
    $paymentsByReference = [];

    do {
        $query = [
            'location_id' => $locationId,
            'begin_time' => $beginTime,
            'end_time' => $endTime,
            'sort_order' => 'ASC',
            'limit' => 100,
        ];
        if ($cursor !== null && $cursor !== '') {
            $query['cursor'] = $cursor;
        }
        $response = acp_square_cash_api_request('GET', '/v2/payments?' . http_build_query($query));

        foreach (($response['payments'] ?? []) as $payment) {
            if (strtoupper((string)($payment['status'] ?? '')) !== 'COMPLETED'
                || strtoupper((string)($payment['source_type'] ?? '')) !== 'CASH') {
                continue;
            }
            $referenceId = (string)($payment['reference_id'] ?? '');
            if ($referenceId !== '') {
                $paymentsByReference[$referenceId][] = $payment;
            }
        }
        $cursor = $response['cursor'] ?? null;
    } while (is_string($cursor) && $cursor !== '');

    return $paymentsByReference;
}

function acp_square_cash_payment_matches_date(array $payment, string $dateISO, string $receiptDate): bool
{
    $note = (string)($payment['note'] ?? '');
    if (!preg_match('/\bDate:\s*([^|\r\n]+)/i', $note, $matches)) {
        return false;
    }

    $noteDate = trim($matches[1]);
    $normalizedNoteDate = acp_square_cash_normalize_date($noteDate);
    if ($normalizedNoteDate === $dateISO) {
        return true;
    }

    return $receiptDate !== ''
        && strcasecmp($noteDate, trim($receiptDate)) === 0
        && acp_square_cash_normalize_date($receiptDate) === $dateISO;
}

function acp_square_cash_idempotency_key(string $dateISO, string $locationSlug, string $orderId): string
{
    $datePart = str_replace('-', '', $dateISO);
    $slug = substr((string)preg_replace('/[^A-Za-z0-9]/', '', $locationSlug), 0, 10);
    if ($slug === '') {
        $slug = 'location';
    }
    $orderPart = (string)preg_replace('/[^A-Za-z0-9]/', '', $orderId);
    $prefix = 'acps-cash-' . $datePart . '-' . $slug . '-';
    $maxOrderLength = 45 - strlen($prefix);
    if (strlen($orderPart) > $maxOrderLength) {
        $hash = substr(hash('sha256', $orderPart), 0, 8);
        $orderPart = substr($orderPart, 0, max(1, $maxOrderLength - 9)) . '-' . $hash;
    }
    return substr($prefix . $orderPart, 0, 45);
}

function acp_square_cash_sync_payment(
    array $receipt,
    string $receiptPath,
    string $dateISO,
    ?array $paymentIndex = null,
    bool $dryRun = false,
    ?string $locationOverride = null
): array {
    if ($receipt['status'] !== 'cash_paid') {
        throw new InvalidArgumentException('Only paid cash receipts can be reported to Square.');
    }

    $orderId = (string)$receipt['order_id'];
    if ($orderId === '') {
        throw new InvalidArgumentException('Receipt has no order ID.');
    }

    if ($receipt['confirmation_id'] !== '') {
        return [
            'status' => 'already_stamped',
            'payment_id' => $receipt['confirmation_id'],
            'amount' => (float)$receipt['amount'],
            'stamped' => false,
        ];
    }

    $dateISO = $receipt['date_iso']
        ?? acp_square_cash_normalize_date($dateISO)
        ?? '';
    if ($dateISO === '') {
        throw new InvalidArgumentException('Receipt date is missing or invalid.');
    }

    if ($paymentIndex === null) {
        $paymentIndex = acp_square_cash_fetch_payment_index($dateISO);
    }

    foreach (($paymentIndex[$orderId] ?? []) as $payment) {
        if (strtoupper((string)($payment['status'] ?? '')) !== 'COMPLETED'
            || strtoupper((string)($payment['source_type'] ?? '')) !== 'CASH'
            || (string)($payment['reference_id'] ?? '') !== $orderId
            || !acp_square_cash_payment_matches_date($payment, $dateISO, (string)$receipt['order_date'])) {
            continue;
        }

        $paymentId = (string)($payment['id'] ?? '');
        if ($paymentId !== '' && !$dryRun) {
            acp_stamp_square_cash_confirmation($receiptPath, $paymentId);
        }
        return [
            'status' => 'exists_in_square',
            'payment_id' => $paymentId !== '' ? $paymentId : null,
            'amount' => (float)$receipt['amount'],
            'stamped' => $paymentId !== '' && !$dryRun,
        ];
    }

    if ($dryRun) {
        return [
            'status' => 'dry_run',
            'payment_id' => null,
            'amount' => (float)$receipt['amount'],
            'stamped' => false,
        ];
    }

    $locationId = acp_square_cash_get_location_id();
    $locationName = trim((string)($locationOverride ?: acp_square_cash_env('LOCATION_NAME')));
    if ($locationName === '') {
        $locationName = trim(acp_square_cash_env('LOCATION_SLUG')) ?: 'Unknown';
    }
    $locationSlug = acp_square_cash_env('LOCATION_SLUG') ?: $locationName;
    $datePart = DateTimeImmutable::createFromFormat('!Y-m-d', $dateISO, new DateTimeZone('UTC'));
    if (!$datePart || $datePart->format('Y-m-d') !== $dateISO) {
        throw new InvalidArgumentException('Receipt date is invalid.');
    }

    $amountCents = (int)round(((float)$receipt['amount']) * 100);
    $items = [];
    foreach ($receipt['items'] as $item) {
        $items[] = '[' . (int)$item['quantity'] . '] ' . $item['name'] . ' (' . $item['photo_id'] . ')';
    }
    $note = 'ACPS Cash Order #' . $orderId . '-' . $receipt['station']
        . ' (' . $locationName . ') | Date: ' . $dateISO
        . ' | ' . implode(', ', $items);
    if (function_exists('mb_substr')) {
        $note = mb_substr($note, 0, 500, 'UTF-8');
    } else {
        $note = substr($note, 0, 500);
    }

    $payload = [
        'idempotency_key' => acp_square_cash_idempotency_key($dateISO, $locationSlug, $orderId),
        'source_id' => 'CASH',
        'autocomplete' => true,
        'location_id' => $locationId,
        'amount_money' => ['amount' => $amountCents, 'currency' => 'USD'],
        'cash_details' => [
            'buyer_supplied_money' => ['amount' => $amountCents, 'currency' => 'USD'],
        ],
        'reference_id' => $orderId,
        'note' => $note,
    ];
    if (filter_var($receipt['customer_email'], FILTER_VALIDATE_EMAIL)) {
        $payload['buyer_email_address'] = $receipt['customer_email'];
    }

    $response = acp_square_cash_api_request('POST', '/v2/payments', $payload);
    $payment = $response['payment'] ?? [];
    $paymentId = (string)($payment['id'] ?? '');
    if ($paymentId === '') {
        throw new RuntimeException('Square accepted the request but returned no payment ID.');
    }

    acp_stamp_square_cash_confirmation($receiptPath, $paymentId);
    return [
        'status' => 'created',
        'payment_id' => $paymentId,
        'amount' => (float)$receipt['amount'],
        'stamped' => true,
    ];
}