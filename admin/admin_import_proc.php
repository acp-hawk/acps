<?php
//*********************************************************************//
//       _____  .__  .__                 _________         __          //
//      /  _  \ |  | |  |   ____ ___.__. \_   ___ \_____ _/  |_        //
//     /  /_\  \|  | |  | _/ __ <   |  | /    \  \/\__  \\   __\       //
//    /    |    \  |_|  |_\  ___/\___  | \     \____/ __ \|  |         //
//    \____|__  /____/____/\___  > ____|  \______  (____  /__|         //
//            \/               \/\/              \/     \/             //
// *********************** INFORMATION ********************************//
// AlleyCat PhotoStation v2.0.4                                        //
// Author: Paul K. Smith (photos@alleycatphoto.net)                    //
// Date: 12/09/2024                                                    //
// Last Revision 12/21/2024 (PKS)                                      //
// Administration: Manual Importer Processor                           //
// ------------------------------------------------------------------- //
//*********************************************************************//

// Detached CLI workers may inherit Apache's working directory, not this folder.
// The importer and config use paths relative to admin/, so normalize it first.
chdir(__DIR__);

// Record CLI bootstrap before loading config so early failures are visible even
// when config.php or another required file exits before the worker loop begins.
$workerToken = php_sapi_name() === 'cli'
    ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($argv[1] ?? ''))
    : '';
if ($workerToken !== '') {
    $workerProgressPath = __DIR__ . '/incoming/progress_' . $workerToken . '.json';
    $workerProgress = is_file($workerProgressPath)
        ? json_decode((string)@file_get_contents($workerProgressPath), true)
        : [];
    if (is_array($workerProgress)) {
        $workerProgress['status'] = 'booting';
        $workerProgress['timestamp'] = date('Y-m-d H:i:s');
        @file_put_contents($workerProgressPath, json_encode($workerProgress, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    register_shutdown_function(static function () use ($workerToken, $workerProgressPath): void {
        $progress = is_file($workerProgressPath)
            ? json_decode((string)@file_get_contents($workerProgressPath), true)
            : [];
        if (!is_array($progress) || in_array($progress['status'] ?? '', ['complete', 'error'], true)) return;

        $lastError = error_get_last();
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if ($lastError && in_array($lastError['type'], $fatalTypes, true)) {
            $message = 'Import worker fatal error: ' . $lastError['message'] . ' in ' . $lastError['file'] . ':' . $lastError['line'];
        } else {
            $message = 'Import worker exited before completing the batch.';
        }

        $progress['status'] = 'error';
        $progress['error'] = $message;
        $progress['timestamp'] = date('Y-m-d H:i:s');
        @file_put_contents($workerProgressPath, json_encode($progress, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
        error_log($message . ' Batch: ' . $workerToken);
    });
}

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/santa_composite.php';

ini_set('memory_limit', '-1');
set_time_limit(0);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');
ignore_user_abort();

$timestamp = time();
$dirname = __DIR__ . "/incoming/";
$date_path = date('Y/m/d');
$images = glob($dirname . "*.[jJ][pP]*");
$dir_base = getenv('PHOTOS_BASE_DIR') ?: __DIR__ . '/../photos';
$date_path = date('Y/m/d');
$thiscount = 0;

$photostock_base = getenv('PHOTOSTOCK_BASE_DIR') ?: __DIR__ . "/../photostock";
$photostock = $photostock_base . "/" . date('Y') . " " . getenv('PHOTOSTOCK_SLUG')  . "/" . date('F') . " " . date('Y') . "/" . date('F d, Y');

// Load categories
$cat_raw = @file_get_contents(__DIR__ . '/categories.txt');
if ($cat_raw === false) {
    error_log('Failed to load categories.txt');
    echo json_encode(['success' => false, 'message' => 'Failed to load categories']);
    exit;
}
$cat = unserialize($cat_raw);

function acp_atomic_json($path, array $data): bool {
    $json = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $tmp = $path . '.' . getmypid() . '.tmp';
    if (file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function acp_mark_import_error(string $token, string $message): void {
    if ($token === '') return;
    $path = __DIR__ . '/incoming/progress_' . $token . '.json';
    $progress = is_file($path) ? json_decode((string)@file_get_contents($path), true) : [];
    if (!is_array($progress)) $progress = [];
    $progress['status'] = 'error';
    $progress['error'] = $message;
    $progress['timestamp'] = date('Y-m-d H:i:s');
    acp_atomic_json($path, $progress);
}

function acp_remove_directory($path): void {
    if (!is_dir($path)) return;
    $items = scandir($path);
    foreach ($items ?: [] as $item) {
        if ($item === '.' || $item === '..') continue;
        $child = $path . DIRECTORY_SEPARATOR . $item;
        if (is_dir($child) && !is_link($child)) acp_remove_directory($child);
        else @unlink($child);
    }
    @rmdir($path);
}

function claimNextPhotoNumber(string $countFile, string $importType): int {
    $fp = fopen($countFile, 'c+');
    if ($fp === false) {
        throw new RuntimeException('Unable to open photo counter: ' . $countFile);
    }

    try {
        if (!flock($fp, LOCK_EX)) {
            throw new RuntimeException('Unable to lock photo counter: ' . $countFile);
        }

        rewind($fp);
        $stored = trim((string)stream_get_contents($fp));
        if ($stored === '') {
            $stored = ltrim($importType, '0') . '0000';
        }

        $next = (int)$stored + 1;
        rewind($fp);
        if (!ftruncate($fp, 0) || fwrite($fp, (string)$next) === false || !fflush($fp)) {
            throw new RuntimeException('Unable to persist photo counter: ' . $countFile);
        }
        flock($fp, LOCK_UN);
        return $next;
    } finally {
        fclose($fp);
    }
}

function acp_enqueue_face_job(array $job): void {
    $queueDir = __DIR__ . '/../photos/face_queue';
    @mkdir($queueDir, 0777, true);
    $docKey = $job['doc_key'];
    acp_atomic_json($queueDir . '/' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $docKey) . '.json', $job);

    $ch = curl_init('http://127.0.0.1:3100/wake');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, '{}');
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 300);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 200);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    @curl_exec($ch);
    curl_close($ch);
}

function acp_write_santa_photostock_composite(string $sourcePath, string $backgroundPath, string $outputPath): bool {
    if (!function_exists('curl_init')) return false;
    $payload = json_encode([
        'source_path' => realpath($sourcePath) ?: $sourcePath,
        'background_path' => realpath($backgroundPath) ?: $backgroundPath,
        'output_path' => $outputPath
    ], JSON_UNESCAPED_SLASHES);
    $ch = curl_init('http://127.0.0.1:3100/composite-santa');
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 250);
    curl_setopt($ch, CURLOPT_TIMEOUT_MS, 90000);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $result = is_string($response) ? json_decode($response, true) : null;
    return $httpCode === 200 && is_array($result) && ($result['ok'] ?? false) === true;
}

if (php_sapi_name() === 'cli') {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $token = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($argv[1] ?? ''));
    $paramsPath = __DIR__ . '/incoming/params_' . $token . '.json';
    $params = is_file($paramsPath) ? json_decode(file_get_contents($paramsPath), true) : [];
    $params = is_array($params) ? $params : [];
    $importType = $params['custom_target'] ?? '';
    $importTime = $params['selTime'] ?? '';
    $importSource = $params['source'] ?? 'manual';
    $rangeLabel = timeToRange($importTime);
    $catName = $cat[$importType] ?? 'Unknown';
    $importDateTime = DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d') . ' ' . $importTime);
    if ($token === '' || $importType === '' || !$importDateTime || $rangeLabel === 'Invalid time format') {
        error_log('Invalid CLI import parameters for batch ' . $token);
        acp_mark_import_error($token, 'Import parameters are invalid. Please start the import again.');
        exit(1);
    }
} else {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $token = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['token'] ?? ''));
    $importType = preg_replace('/[^0-9]/', '', (string)($_POST['custom_target'] ?? ''));
    $importTime = preg_replace('/[^0-9:]/', '', (string)($_POST['selTime'] ?? ''));
    $rangeLabel = timeToRange($importTime);
    $importSource = 'manual';
    $catName = $cat[$importType] ?? 'Unknown';
    $importDateTime = DateTime::createFromFormat('Y-m-d H:i:s', date('Y-m-d') . ' ' . $importTime);

    if ($token === '' || $importType === '' || $importTime === '' || !$importDateTime) {
        echo json_encode(['success' => false, 'message' => 'Invalid input.']);
        exit;
    }

    $incomingDir = __DIR__ . '/incoming/' . $token;
    $images = glob($incomingDir . '/*.[jJ][pP]*') ?: [];
    if (empty($images)) {
        acp_mark_import_error($token, 'No staged images were found for this import.');
        echo json_encode(['success' => false, 'message' => 'No images found to process.']);
        exit;
    }

    $params = ['token' => $token, 'custom_target' => $importType, 'selTime' => $importTime, 'source' => $importSource];
    acp_atomic_json(__DIR__ . '/incoming/params_' . $token . '.json', $params);
    acp_atomic_json(__DIR__ . '/incoming/progress_' . $token . '.json', ['processed' => 0, 'total' => count($images), 'percent' => 0, 'status' => 'starting', 'timestamp' => date('Y-m-d H:i:s')]);
    if ($importSource !== 'santa_hotfolder') {
        acp_atomic_json(__DIR__ . '/progress.json', ['processed' => 0, 'total' => count($images), 'percent' => 0, 'status' => 'starting', 'timestamp' => date('Y-m-d H:i:s')]);
    }

    if (strtoupper(substr(PHP_OS, 0, 3)) !== 'WIN') {
        $phpCli = PHP_BINARY;
        exec(escapeshellarg($phpCli) . ' -d register_argc_argv=1 ' . escapeshellarg(__DIR__ . '/admin_import_proc.php') . ' ' . escapeshellarg($token) . ' > /dev/null 2>&1 &');
        echo json_encode(['success' => true, 'token' => $token, 'message' => "Processing started for $catName (" . $importDateTime->format('Y-m-d h:iA') . ')']);
        exit;
    }

    // On Windows, continue into the shared processing loop in this request.
    // The browser polls this batch's progress while the AJAX request runs, so
    // no detached `start`/PHP CLI process is required under Apache.
}
function timeToRange($time) {
    if (preg_match('/^(\d{1,2}):\d{2}:\d{2}$/', $time, $matches)) {
        $start24 = (int)$matches[1];
        
        // Determine start hour in 12-hour format
        $start12 = $start24 % 12 === 0 ? 12 : $start24 % 12;
        $startPeriod = $start24 < 12 ? 'AM' : 'PM';
        
        // Special case: if it's 12, we force end to be 2PM
        if ($start12 === 12) {
            $end12 = 2;
            $endPeriod = 'PM';
        } else {
            $end24 = $start24 + 2;
            $end12 = $end24 % 12 === 0 ? 12 : $end24 % 12;
            $endPeriod = $end24 < 12 || $end24 === 24 ? 'AM' : 'PM';
        }

        return "{$start12}{$startPeriod}-{$end12}{$endPeriod}";
    }

    return "Invalid time format";
}
// Define paths

$dir_incoming = __DIR__ . '/incoming/' . $token . '/';
$date_path = date('Y/m/d');
$images = glob($dir_incoming . "*.[jJ][pP]*") ?: [];

if (empty($images)) {
    acp_mark_import_error($token, 'No staged images were found for this import.');
    echo json_encode(['success' => false, 'message' => 'No images found to process.']);
    exit;
}

// Reset progress.json
$initialProgress = ['processed' => 0, 'total' => count($images), 'percent' => 0, 'status' => 'processing', 'timestamp' => date('Y-m-d H:i:s')];
acp_atomic_json(__DIR__ . '/incoming/progress_' . $token . '.json', $initialProgress);
if ($importSource !== 'santa_hotfolder') {
    acp_atomic_json(__DIR__ . '/progress.json', $initialProgress);
}

if (!file_exists("$dir_base/$date_path")) {
    mkdir("$dir_base/$date_path/raw", 0777, true);
    mkdir("$dir_base/$date_path/numbered", 0777, true);
    mkdir("$dir_base/$date_path/web", 0777, true);
}
// Create necessary directories
if (!file_exists($photostock)) {
    if (!mkdir($photostock, 0777, true) && !is_dir($photostock)) {
        error_log('Failed to create Photostock directory');
        echo json_encode(['success' => false, 'message' => 'Failed to create Photostock directory']);
        exit;
    }
}

// Ensure photos directories exist
$photos_raw_dir = "$dir_base/$date_path/raw";
$photos_numbered_dir = "$dir_base/$date_path/numbered";
$photos_receipts_dir = "$dir_base/$date_path/receipts";

if (!file_exists($photos_raw_dir)) {
    mkdir($photos_raw_dir, 0777, true);
}
if (!file_exists($photos_numbered_dir)) {
    mkdir($photos_numbered_dir, 0777, true);
}
if (!file_exists($photos_receipts_dir)) {
    mkdir($photos_receipts_dir, 0777, true);
}



if (!file_exists($photostock. '/' . $catName)) {
    mkdir($photostock . '/' . $catName, 0777, true);
}

if (!file_exists($photostock . '/' . $catName . '/' . $rangeLabel )) {
    mkdir($photostock . '/' . $catName . '/' . $rangeLabel , 0777, true);
}


// Load and update count file
$countFile = "$dir_base/$date_path/$importType.txt";
$count = null;

$progressFile = __DIR__ . '/incoming/progress_' . $token . '.json';
$totalFiles = count($images);
$processed = 0;

acp_atomic_json($progressFile, ['processed' => 0, 'total' => $totalFiles, 'percent' => 0, 'status' => 'processing', 'timestamp' => date('Y-m-d H:i:s')]);
if ($importSource !== 'santa_hotfolder') {
    acp_atomic_json(__DIR__ . '/progress.json', ['processed' => 0, 'total' => $totalFiles, 'percent' => 0, 'status' => 'processing', 'timestamp' => date('Y-m-d H:i:s')]);
}

$landscapeLogoPath = __DIR__ . '/../public/assets/images/alley_logo_watermark.png';
$portraitLogoPath = __DIR__ . '/../public/assets/images/alley_logo_watermark_P.png';
$landscapeStamp = is_file($landscapeLogoPath) ? @imagecreatefrompng($landscapeLogoPath) : false;
$portraitStamp = is_file($portraitLogoPath) ? @imagecreatefrompng($portraitLogoPath) : false;

// Process imagesd
// Function for stroking text
function imagettfstroketext(&$image, $size, $angle, $x, $y, &$textcolor, &$strokecolor, $fontfile, $text, $px)
{
    for ($c1 = ($x - abs($px)); $c1 <= ($x + abs($px)); $c1++) {
        for ($c2 = ($y - abs($px)); $c2 <= ($y + abs($px)); $c2++) {
            imagettftext($image, $size, $angle, $c1, $c2, $strokecolor, $fontfile, $text);
        }
    }
    return imagettftext($image, $size, $angle, $x, $y, $textcolor, $fontfile, $text);
}

$santaBackground = false;
$santaBackgroundPath = '';
if ($importType === '005') {
    $santaBackgroundPath = realpath(__DIR__ . '/../photos/santa_bg.png');
    if ($santaBackgroundPath && is_file($santaBackgroundPath)) {
        $santaBackground = @imagecreatefrompng($santaBackgroundPath);
    }
    if (!$santaBackground) {
        error_log('Santa numbered preview background unavailable at ' . __DIR__ . '/../photos/santa_bg.png');
    }
}

foreach ($images as $image) {
    $mtime = filemtime($image);
    $ctime = filectime($image);
    $difftime = time() - $ctime;

    if ($difftime >= 0) {
        $count = claimNextPhotoNumber($countFile, $importType);
        $rawPath = "$dir_base/$date_path/raw/$count.jpg";
        $numberedPath = "$dir_base/$date_path/numbered/$count.jpg";
        $webPath = "$photostock/$catName/$rangeLabel/$count.jpg";

        $firePath_base = getenv('FIRE_PATH_BASE') ?: "../photos/fire";
        $firePath = "$firePath_base/$count.jpg";

        $firePath2_base = getenv('FIRE_PATH2_BASE') ?: "../photos/fire2";
        if (!is_dir($firePath2_base) && !@mkdir($firePath2_base, 0777, true) && !is_dir($firePath2_base)) {
            error_log("Configured fire2 destination unavailable: $firePath2_base; using local photos fallback");
            $firePath2_base = "$dir_base/$date_path/fire2";
            @mkdir($firePath2_base, 0777, true);
        }
        $firePath2 = "$firePath2_base/$count.jpg";

        // Ensure fire paths exist
        if (!is_dir($firePath_base)) @mkdir($firePath_base, 0777, true);

        // Process image
        if (rename($image, $rawPath)) {
            $im = imagecreatefromjpeg($rawPath);
            $exif = exif_read_data($rawPath);

            if ($exif && isset($exif['Orientation'])) {
                switch ($exif['Orientation']) {
                    case 8:
                        $im = imagerotate($im, 90, 0);
                        break;
                    case 3:
                        $im = imagerotate($im, 180, 0);
                        break;
                    case 6:
                        $im = imagerotate($im, -90, 0);
                        break;
                }
            }

            // Create resized images with numbering on smaller images
            $width = imagesx($im);
            $height = imagesy($im);
            $font_path = '../public/assets/fonts/rockeb.ttf';
            $text = $count;

            if ($width >= $height) {
                $thisOrient = "L";
                $virtualImage = imagecreatetruecolor(900, 600);
                imagecopyresampled($virtualImage, $im, 0, 0, 0, 0, 900, 600, $width, $height);
                $font_color = imagecolorallocate($virtualImage, 255, 241, 212);
                $stroke_color = imagecolorallocate($virtualImage, 0, 0, 0);
                imagettfstroketext($virtualImage, 60, 0, (900 / 2) - (strlen($text) * 18), 600 - 30, $font_color, $stroke_color, $font_path, $text, 2);
            } else {
                $thisOrient = "P";
                $virtualImage = imagecreatetruecolor(600, 900);
                imagecopyresampled($virtualImage, $im, 0, 0, 0, 0, 600, 900, $width, $height);
                $font_color = imagecolorallocate($virtualImage, 255, 241, 212);
                $stroke_color = imagecolorallocate($virtualImage, 0, 0, 0);
                imagettfstroketext($virtualImage, 60, 0, (600 / 2) - (strlen($text) * 18), 900 - 30, $font_color, $stroke_color, $font_path, $text, 3);
            }

            // Santa chroma-key is deliberately applied only to the numbered,
            // copyrighted preview. The raw and photostock/web images remain
            // the original green-screen capture for Darkroom processing.
            if ($importType === '005' && $santaBackground) {
                acp_composite_santa_green_screen($virtualImage, $santaBackground);
            }

            // Add watermark
            $stamp = ($width >= $height) ? $landscapeStamp : $portraitStamp;
            if ($stamp) {
                imagecopy($virtualImage, $stamp, imagesx($virtualImage) - imagesx($stamp), imagesy($virtualImage) - imagesy($stamp), 0, 0, imagesx($stamp), imagesy($stamp));
            }

            // Save the numbered copyrighted preview after its Santa background
            // composite; the high-resolution raw and fire2 files stay green-screen.
            if (!imagejpeg($virtualImage, $numberedPath, 55)) {
                error_log("Failed to save numbered image: $numberedPath");
            } // Smaller image with numbering

            // Keep the high-resolution raw capture unmodified for Darkroom.
            imagejpeg($im, $rawPath, 90);

            $fire2Saved = false;
            if ($locationSlug === "Hawksnest") {
                $fire2Saved = @imagejpeg($im, $firePath2, 100); // Larger image without numbering
                if (!$fire2Saved) {
                    $firePath2_base = "$dir_base/$date_path/fire2";
                    if (!is_dir($firePath2_base)) @mkdir($firePath2_base, 0777, true);
                    $firePath2 = "$firePath2_base/$count.jpg";
                    $fire2Saved = @imagejpeg($im, $firePath2, 100);
                    if (!$fire2Saved) error_log("Failed to save Hawksnest fire2 image: $firePath2");
                }
            }

            // PhotoStock is also a high-resolution copyrighted delivery image.
            // Composite a separate in-memory copy, leaving raw/fire2 green-screen.
            if ($importType === '005' && $santaBackground) {
                $webCompositeSaved = acp_write_santa_photostock_composite($rawPath, $santaBackgroundPath, $webPath);
                if (!$webCompositeSaved) {
                    error_log('Sharp Santa PhotoStock composite unavailable; using GD fallback for ' . $webPath);
                    $webImage = imagecreatetruecolor($width, $height);
                    imagecopy($webImage, $im, 0, 0, 0, 0, $width, $height);
                    acp_composite_santa_green_screen($webImage, $santaBackground);
                    $webCompositeSaved = imagejpeg($webImage, $webPath, 100);
                    imagedestroy($webImage);
                }
                if (!$webCompositeSaved) error_log('Failed to save Santa PhotoStock composite: ' . $webPath);
            } else {
                imagejpeg($im, $webPath, 100);
            }
            //Change permissions to read write
            chmod($rawPath, 0777);
            chmod($numberedPath, 0777);
            chmod($webPath, 0777);
            if ($locationSlug === "Hawksnest" && $fire2Saved && is_file($firePath2)) {
                chmod($firePath2, 0777);
            }
            // Update timestamps
            touch($rawPath, date_timestamp_get($importDateTime));
            touch($numberedPath, date_timestamp_get($importDateTime));
            touch($webPath, date_timestamp_get($importDateTime));
            if ($locationSlug === "Hawksnest" && $fire2Saved && is_file($firePath2)) {
                touch($firePath2, date_timestamp_get($importDateTime));
            }
			unset($exif);

            $exifDate = '';
            $exif = @exif_read_data($rawPath);
            if ($exif) {
                $exifDate = $exif['DateTimeOriginal'] ?? ($exif['DateTime'] ?? '');
            }

            acp_enqueue_face_job([
                'doc_key' => $locationSlug . '_' . date('Y-m-d') . '__' . $count,
                'date_path' => $date_path,
                'image_id' => (string)$count,
                'category_code' => $importType,
                'category_name' => $catName,
                'time_range' => $rangeLabel,
                'raw_path' => (realpath($rawPath) ?: $rawPath),
                'numbered_path' => (realpath($numberedPath) ?: $numberedPath),
                'web_path' => (realpath($webPath) ?: $webPath),
                'exif_date' => $exifDate
            ]);

            if (isset($stamp) && $stamp && $stamp !== $landscapeStamp && $stamp !== $portraitStamp) imagedestroy($stamp);
            if (isset($virtualImage) && $virtualImage) imagedestroy($virtualImage);
            if (isset($im) && $im) imagedestroy($im);


            // Increment processed counter
            $processed++;

            $progressData = [
                'processed' => $processed,
                'total' => $totalFiles,
                'percent' => round(($processed / $totalFiles) * 100, 2),
                'status' => 'processing',
                'timestamp' => date('Y-m-d H:i:s')
            ];
            acp_atomic_json($progressFile, $progressData);
            if ($importSource !== 'santa_hotfolder') {
                acp_atomic_json(__DIR__ . '/progress.json', $progressData);
            }
        }
    }
}

if ($landscapeStamp) imagedestroy($landscapeStamp);
if ($portraitStamp) imagedestroy($portraitStamp);
if ($santaBackground) imagedestroy($santaBackground);

$endtime = time();

$finalProgress = ['processed' => $processed, 'total' => $totalFiles, 'percent' => 100, 'status' => 'complete', 'timestamp' => date('Y-m-d H:i:s')];
acp_atomic_json($progressFile, $finalProgress);
if ($importSource !== 'santa_hotfolder') {
    acp_atomic_json(__DIR__ . '/progress.json', $finalProgress);
}

// Clean up only this batch.
acp_remove_directory($dir_incoming);
@unlink(__DIR__ . '/incoming/params_' . $token . '.json');

// Respond with success
echo json_encode([
    'success' => true,
    'processed' => $processed,
    'last_image_id' => $count,
    'source' => $importSource,
    'message' => "$processed files processed successfully $catName at " . $importDateTime->format('Y-m-d h:iA') . "."
]);
