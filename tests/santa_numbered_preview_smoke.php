<?php
require_once __DIR__ . '/../admin/santa_composite.php';

if ($argc < 4) {
    fwrite(STDERR, "Usage: php santa_numbered_preview_smoke.php <numbered.jpg> <background.png> <output.jpg>\n");
    exit(2);
}

$input = $argv[1];
$backgroundPath = $argv[2];
$output = $argv[3];
$preview = @imagecreatefromjpeg($input);
$background = @imagecreatefrompng($backgroundPath);
if (!$preview || !$background) {
    fwrite(STDERR, "Unable to read numbered preview or Santa background.\n");
    exit(1);
}

acp_composite_santa_green_screen($preview, $background);
$ok = imagejpeg($preview, $output, 55);
echo json_encode([
    'success' => $ok,
    'width' => imagesx($preview),
    'height' => imagesy($preview),
    'output' => $output
], JSON_PRETTY_PRINT) . PHP_EOL;
imagedestroy($preview);
imagedestroy($background);
exit($ok ? 0 : 1);
