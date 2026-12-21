<?php
/**
 * Set an email address in EXIF:UserComment for a photo.
 *
 * PHP's native EXIF extension is read-only, so ExifTool performs the write.
 * exif_read_data() verifies the written value afterward.
 *
 * Usage:
 *   php set-photo-user-comment.php "C:\\path\\photo.jpg" "customer@example.com" --overwrite
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

if (!function_exists('exif_read_data')) {
    fwrite(STDERR, "PHP EXIF extension is not enabled. Enable extension=exif in php.ini.\n");
    exit(1);
}

$photo = $argv[1] ?? '';
$email = $argv[2] ?? '';
$overwrite = in_array('--overwrite', array_slice($argv, 3), true);
$exifTool = null;

foreach (array_filter([
    getenv('EXIFTOOL_PATH') ?: null,
    'C:\\CPS\\ExifTool\\ExifTool.exe',
    __DIR__ . DIRECTORY_SEPARATOR . 'ExifTool.exe',
]) as $candidate) {
    if (is_file($candidate)) {
        $exifTool = realpath($candidate) ?: $candidate;
        break;
    }
}

if ($exifTool === null) {
    fwrite(STDERR, "ExifTool was not found. Set EXIFTOOL_PATH or install it at C:\\CPS\\ExifTool\\ExifTool.exe.\n");
    exit(1);
}

if ($photo === '' || !is_file($photo)) {
    fwrite(STDERR, "Usage: php set-photo-user-comment.php <photo> <email> [--overwrite]\n");
    exit(1);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Invalid email address: {$email}\n");
    exit(1);
}

$photo = realpath($photo) ?: $photo;

$arguments = [
    escapeshellarg($exifTool),
    escapeshellarg('-EXIF:UserComment=' . $email),
];

if ($overwrite) {
    $arguments[] = '-overwrite_original';
}

$arguments[] = escapeshellarg($photo);
$command = implode(' ', $arguments) . ' 2>&1';
$output = [];
$returnCode = 0;
exec($command, $output, $returnCode);

if ($returnCode !== 0) {
    fwrite(STDERR, implode(PHP_EOL, $output) . PHP_EOL);
    exit($returnCode ?: 1);
}

// Verify with PHP's native EXIF extension.
$metadata = @exif_read_data($photo, null, true);
$storedComment = '';
if (is_array($metadata)) {
    $storedComment = (string)($metadata['EXIF']['UserComment'] ?? $metadata['UserComment'] ?? '');
}

if ($storedComment === '' || stripos($storedComment, $email) === false) {
    fwrite(STDERR, "ExifTool completed, but PHP EXIF verification did not find the expected UserComment.\n");
    exit(2);
}

echo "Set EXIF:UserComment to {$email}\n";
echo "Verified with PHP exif_read_data()\n";
echo "Darkroom field: %Photo.User Comment%\n";
