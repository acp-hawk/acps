<?php
require_once __DIR__ . '/config/env.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/shopping_cart.class.php';
$Cart = new Shopping_Cart('shopping_cart');

$cartPhotoIds = [];
foreach ($Cart->getItems() as $orderCode => $quantity) {
    if ((int)$quantity <= 0) continue;
    $parts = explode('-', (string)$orderCode, 2);
    if (count($parts) === 2) {
        $cartPhotoIds[trim($parts[1])] = true;
    }
}
session_write_close();

$photoId = preg_replace('/[^0-9]/', '', (string)($_GET['photo_id'] ?? ''));
$p = (string)($_GET['p'] ?? '');
$limit = max(1, min(5, (int)($_GET['limit'] ?? 5)));

$datePath = date('Y/m/d');
if (preg_match('#(?:^|/)(\d{4}/\d{2}/\d{2})(?:/|$)#', str_replace('\\', '/', $p), $dateMatch)) {
    $datePath = $dateMatch[1];
}

if ($photoId === '') {
    echo json_encode(['status' => 'empty', 'matches' => []]);
    exit;
}

$requestBody = json_encode([
    'referenceImageId' => $photoId,
    'datePath' => $datePath,
    'threshold' => 0.54,
    'limit' => 10,
], JSON_UNESCAPED_SLASHES);

$response = '';
if (function_exists('curl_init')) {
    $workerHost = acps_env('FACE_WORKER_HOST', acps_env('MASTER_HOST', '127.0.0.1'));
    $workerPort = (int)acps_env('FACE_WORKER_PORT', 3100);
    $ch = curl_init('http://' . $workerHost . ':' . $workerPort . '/search');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $requestBody);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 250);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 900);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200 || $response === false) $response = '';
}

$data = $response !== '' ? json_decode($response, true) : null;
if (!is_array($data) || !is_array($data['matches'] ?? null)) {
    echo json_encode(['status' => 'empty', 'matches' => []]);
    exit;
}

function acps_thumbnail_url(string $p, array $match, string $fallbackDatePath): string {
    $matchId = preg_replace('/[^0-9]/', '', (string)($match['imageId'] ?? ''));
    if ($matchId === '') return '';

    $datePath = $fallbackDatePath;
    $numberedPath = str_replace('\\', '/', (string)($match['numberedPath'] ?? ''));
    if (preg_match('#(\d{4}/\d{2}/\d{2})/numbered/#i', $numberedPath, $dateMatch)) {
        $datePath = $dateMatch[1];
    } elseif (preg_match('#(?:^|/)(\d{4}/\d{2}/\d{2})(?:/|$)#', str_replace('\\', '/', $p), $dateMatch)) {
        $datePath = $dateMatch[1];
    }

    $candidate = '/photos/' . $datePath . '/numbered/' . $matchId . '.jpg';
    $diskCandidate = __DIR__ . DIRECTORY_SEPARATOR . 'photos' . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $datePath) . DIRECTORY_SEPARATOR
        . 'numbered' . DIRECTORY_SEPARATOR . $matchId . '.jpg';

    return is_file($diskCandidate) ? $candidate : '';
}

$matches = [];
foreach ($data['matches'] as $match) {
    $matchId = preg_replace('/[^0-9]/', '', (string)($match['imageId'] ?? ''));
    if ($matchId === '' || $matchId === $photoId) continue;

    $thumbUrl = acps_thumbnail_url($p, $match, $datePath);
    if ($thumbUrl === '') continue;

    $category = (string)($match['category'] ?? '');
    $isSanta = stripos($category, 'santa') !== false ? 1 : 0;
    $modalUrl = 'cart_add.php?p=' . rawurlencode($thumbUrl) . '&santa=' . $isSanta;

    $matches[] = [
        'imageId' => $matchId,
        'thumbUrl' => $thumbUrl,
        'modalUrl' => $modalUrl,
        'similarityPct' => (int)($match['similarityPct'] ?? 0),
        'category' => $category,
        'inCart' => isset($cartPhotoIds[$matchId]),
    ];

    if (count($matches) >= $limit) break;
}

echo json_encode([
    'status' => count($matches) ? 'ok' : 'empty',
    'matches' => $matches,
], JSON_UNESCAPED_SLASHES);
