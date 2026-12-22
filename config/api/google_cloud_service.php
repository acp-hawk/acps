<?php
require_once __DIR__ . '/../env.php';

function acps_google_root(): string
{
    return dirname(__DIR__, 2);
}

function acps_google_service_account(): array
{
    $relative = acps_env('GOOGLE_SERVICE_ACCOUNT_JSON', acps_env('GOOGLE_APPLICATION_CREDENTIALS', 'config/google/service-account.json'));
    $path = acps_google_root() . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, ltrim($relative, '/\\'));
    if (!is_file($path)) {
        throw new RuntimeException('Service account JSON not found at ' . $relative);
    }
    $json = json_decode((string)@file_get_contents($path), true);
    if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
        throw new RuntimeException('Service account JSON is missing client_email or private_key.');
    }
    $json['_path'] = $path;
    return $json;
}

function acps_google_service_account_token(array $scopes, ?string $impersonate = null): string
{
    $account = acps_google_service_account();
    $now = time();
    $payload = [
        'iss' => $account['client_email'],
        'aud' => 'https://oauth2.googleapis.com/token',
        'iat' => $now,
        'exp' => $now + 3600,
        'scope' => implode(' ', $scopes),
    ];
    if ($impersonate) $payload['sub'] = $impersonate;

    $jwtHeader = rtrim(strtr(base64_encode(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
    $jwtPayload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
    $signed = $jwtHeader . '.' . $jwtPayload;
    if (!openssl_sign($signed, $signature, $account['private_key'], 'sha256')) {
        throw new RuntimeException('OpenSSL failed to sign the Google JWT.');
    }
    $assertion = $signed . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

    $response = acps_google_http('POST', 'https://oauth2.googleapis.com/token', [
        'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
        'assertion' => $assertion,
    ], true);
    if (($response['status'] ?? 0) !== 200) {
        throw new RuntimeException('Google token exchange failed: ' . acps_google_error_detail($response));
    }
    $token = json_decode((string)$response['body'], true);
    if (empty($token['access_token'])) throw new RuntimeException('Google token exchange returned no access_token.');
    return (string)$token['access_token'];
}

function acps_google_http(string $method, string $url, $payload = null, bool $form = false, array $headers = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $ca = acps_google_root() . '/cacert.pem';
    if (is_file($ca)) curl_setopt($ch, CURLOPT_CAINFO, $ca);
    if ($payload !== null) {
        if ($form) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query(is_array($payload) ? $payload : []));
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($payload) ? $payload : json_encode($payload));
            if (!in_array('Content-Type: application/json', $headers, true)) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge($headers, ['Content-Type: application/json']));
            }
        }
    }
    $body = curl_exec($ch);
    $curlError = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => $body === false ? '' : (string)$body, 'curl_error' => $curlError];
}

function acps_google_error_detail(array $response): string
{
    if (!empty($response['curl_error'])) return $response['curl_error'];
    $decoded = json_decode((string)$response['body'], true);
    if (is_array($decoded)) {
        $error = $decoded['error'] ?? null;
        if (is_array($error)) return (string)($error['message'] ?? json_encode($error));
        if (is_string($error)) return $error;
    }
    return trim((string)$response['body']) !== '' ? trim((string)$response['body']) : 'HTTP ' . ($response['status'] ?? 0);
}

function acps_google_extract_folder_id(string $value): string
{
    $value = trim($value);
    if (preg_match('~/folders/([A-Za-z0-9_-]+)~', $value, $match)) return $match[1];
    return preg_replace('/[^A-Za-z0-9_-]/', '', $value) ?: '';
}

function acps_google_drive_request(string $method, string $path, $payload = null, array $query = []): array
{
    $token = acps_google_service_account_token(['https://www.googleapis.com/auth/drive']);
    $query = array_merge(['supportsAllDrives' => 'true', 'includeItemsFromAllDrives' => 'true'], $query);
    $separator = str_contains($path, '?') ? '&' : '?';
    $url = 'https://www.googleapis.com' . $path . (count($query) ? $separator . http_build_query($query) : '');
    $response = acps_google_http($method, $url, $payload, false, [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ]);
    $decoded = json_decode((string)$response['body'], true);
    if (($response['status'] ?? 0) < 200 || ($response['status'] ?? 0) >= 300) {
        $detail = acps_google_error_detail($response);
        if (stripos($detail, 'storageQuotaExceeded') !== false) {
            throw new RuntimeException('Google Drive reported storageQuotaExceeded. The service account has 0-byte personal-Drive quota; share an Editor folder owned by digital@hawk.alleycat.photo
 or use a Workspace Shared Drive.');
        }
        throw new RuntimeException('Drive API HTTP ' . ($response['status'] ?? 0) . ': ' . $detail);
    }
    return is_array($decoded) ? $decoded : [];
}

function acps_google_verify_drive(string $folderId): array
{
    $folderId = acps_google_extract_folder_id($folderId);
    if ($folderId === '') throw new InvalidArgumentException('A Google Drive folder ID or URL is required.');
    $folder = acps_google_drive_request('GET', '/drive/v3/files/' . rawurlencode($folderId), null, ['fields' => 'id,name,mimeType,owners(displayName,emailAddress),capabilities(canAddChildren,canEdit),driveId']);
    $probeName = '.acps_probe_' . time() . '_' . getmypid() . '.txt';
    $metadata = json_encode(['name' => $probeName, 'parents' => [$folderId]]);
    $create = acps_google_http(
        'POST',
        'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true',
        null,
        false,
        []
    );
    // Perform a standards-compliant multipart upload in one request.
    $boundary = 'acps_' . bin2hex(random_bytes(8));
    $token = acps_google_service_account_token(['https://www.googleapis.com/auth/drive']);
    $body = "--{$boundary}\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n" . $metadata
        . "\r\n--{$boundary}\r\nContent-Type: text/plain\r\n\r\n"
        . "ACPS Drive verification probe\r\n"
        . "--{$boundary}--\r\n";
    $response = acps_google_http('POST',
        'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&supportsAllDrives=true',
        $body,
        false,
        [
            'Authorization: Bearer ' . $token,
            'Content-Type: multipart/related; boundary=' . $boundary,
        ]
    );
    $probe = json_decode((string)$response['body'], true);
    if (($response['status'] ?? 0) < 200 || ($response['status'] ?? 0) >= 300 || empty($probe['id'])) {
        throw new RuntimeException('Drive probe create failed: ' . acps_google_error_detail($response));
    }
    acps_google_drive_request('DELETE', '/drive/v3/files/' . rawurlencode((string)$probe['id']));
    return [
        'folder_id' => $folderId,
        'folder_name' => $folder['name'] ?? '',
        'owners' => $folder['owners'] ?? [],
        'can_add_children' => (bool)($folder['capabilities']['canAddChildren'] ?? false),
        'can_edit' => (bool)($folder['capabilities']['canEdit'] ?? false),
        'verified_at' => gmdate('Y-m-d H:i:s') . 'Z',
    ];
}

