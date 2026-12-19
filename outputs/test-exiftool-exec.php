<?php
/**
 * Diagnose ExifTool execution from the PHP runtime used by the web server.
 *
 * Usage:
 *   php test-exiftool-exec.php <photo> <email> [exiftool.exe]
 *
 * Example:
 *   php test-exiftool-exec.php `
 *     "C:\\UniServerZ\\www\\photos\\firespool\\Archive\\20261119\\1003-50011-5x7VSE-1.jpg" `
 *     "admin@conventionphoto.com"
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this script from the command line.\n");
    exit(1);
}

$photo = $argv[1] ?? '';
$email = $argv[2] ?? '';
$explicitTool = $argv[3] ?? '';

if ($photo === '' || $email === '' || !is_file($photo) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "Usage: php test-exiftool-exec.php <photo> <email> [exiftool.exe]\n");
    exit(1);
}

if (!function_exists('exec')) {
    fwrite(STDERR, "PHP exec() is unavailable. disable_functions=" . (ini_get('disable_functions') ?: 'unknown') . "\n");
    exit(2);
}

$candidates = array_filter([
    $explicitTool,
    getenv('EXIFTOOL_PATH') ?: null,
    'C:\\CPS\\ExifTool\\ExifTool.exe',
    'C:\\CPS\\ExifTool\\exiftool(-k).exe',
    'C:\\CPS\\ExifTool\\exiftool.exe',
]);

$tool = null;
foreach ($candidates as $candidate) {
    if (is_file($candidate)) {
        $tool = realpath($candidate) ?: $candidate;
        break;
    }
}

if ($tool === null) {
    fwrite(STDERR, "ExifTool executable was not found.\n");
    exit(3);
}

$quote = static function (string $value): string {
    if (PHP_OS_FAMILY === 'Windows') {
        return '"' . str_replace('"', '\\"', $value) . '"';
    }
    return escapeshellarg($value);
};

$command = $quote($tool)
    . ' -overwrite_original_in_place '
    . $quote('-EXIF:UserComment=' . $email)
    . ' ' . $quote(realpath($photo) ?: $photo)
    . ' 2>&1';

$output = [];
$returnCode = 0;
exec($command, $output, $returnCode);

$storedComment = '';
if (function_exists('exif_read_data')) {
    $metadata = @exif_read_data($photo, null, true);
    if (is_array($metadata)) {
        $storedComment = (string)($metadata['EXIF']['UserComment'] ?? $metadata['UserComment'] ?? '');
    }
}

echo "PHP_SAPI: " . PHP_SAPI . PHP_EOL;
echo "PHP_VERSION: " . PHP_VERSION . PHP_EOL;
echo "PHP_FILE_OWNER: " . (function_exists('get_current_user') ? get_current_user() : 'unknown') . PHP_EOL;
echo "DISABLE_FUNCTIONS: " . (ini_get('disable_functions') ?: 'none') . PHP_EOL;
echo "PHOTO_EXISTS: yes" . PHP_EOL;
echo "PHOTO_READABLE: " . (is_readable($photo) ? 'yes' : 'no') . PHP_EOL;
echo "PHOTO_WRITABLE: " . (is_writable($photo) ? 'yes' : 'no') . PHP_EOL;
echo "EXIFTOOL: {$tool}" . PHP_EOL;
echo "COMMAND_EXIT_CODE: {$returnCode}" . PHP_EOL;
echo "EXIFTOOL_OUTPUT: " . (empty($output) ? '(none)' : implode(' | ', $output)) . PHP_EOL;
echo "PHP_EXIF_USERCOMMENT: " . ($storedComment !== '' ? $storedComment : '(unavailable or empty)') . PHP_EOL;

exit($returnCode === 0 ? 0 : 4);
