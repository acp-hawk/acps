<?php
require_once __DIR__ . '/../admin/santa_composite.php';

$photoPath = $argv[1] ?? '';
$backgroundPath = $argv[2] ?? '';
if (!is_file($photoPath) || !is_file($backgroundPath)) {
    fwrite(STDERR, "Usage: php santa_composite_smoke.php <photo.jpg> <background.png>\n");
    exit(2);
}

$beforeHash = hash_file('sha256', $photoPath);
$foreground = imagecreatefromjpeg($photoPath);
$original = imagecreatetruecolor(imagesx($foreground), imagesy($foreground));
imagecopy($original, $foreground, 0, 0, 0, 0, imagesx($foreground), imagesy($foreground));
$background = imagecreatefrompng($backgroundPath);
$started = microtime(true);
acp_composite_santa_green_screen($foreground, $background);
$duration = microtime(true) - $started;

$changedSamples = 0;
for ($y = 0; $y < imagesy($foreground); $y += 24) {
    for ($x = 0; $x < imagesx($foreground); $x += 24) {
        if ((imagecolorat($foreground, $x, $y) & 0xFFFFFF) !== (imagecolorat($original, $x, $y) & 0xFFFFFF)) {
            $changedSamples++;
        }
    }
}

ob_start();
$encoded = imagejpeg($foreground, null, 95);
$jpegBytes = strlen((string)ob_get_clean());
$afterHash = hash_file('sha256', $photoPath);

echo json_encode([
    'width' => imagesx($foreground),
    'height' => imagesy($foreground),
    'sampled_pixels_changed' => $changedSamples,
    'encoded_jpeg_bytes' => $jpegBytes,
    'source_unchanged' => $beforeHash === $afterHash,
    'seconds' => round($duration, 3)
], JSON_PRETTY_PRINT) . PHP_EOL;

imagedestroy($foreground);
imagedestroy($original);
imagedestroy($background);
