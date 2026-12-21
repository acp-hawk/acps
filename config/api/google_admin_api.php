<?php
require_once __DIR__ . '/../env.php';
require_once __DIR__ . '/google_cloud_service.php';
header('Content-Type: application/json');

$action = strtolower(trim((string)($_REQUEST['action'] ?? 'status')));
$root = dirname(__DIR__, 2);
$keyPath = $root . DIRECTORY_SEPARATOR . 'config/google/service-account.json';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['service_account'])) {
    $action = 'upload_service_account';
}

try {
    if ($action === 'upload_service_account') {
        if (!isset($_FILES['service_account']) || ($_FILES['service_account']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('No valid service account JSON upload received.');
        }
        $decoded = json_decode((string)@file_get_contents($_FILES['service_account']['tmp_name']), true);
        if (!is_array($decoded) || empty($decoded['client_email']) || empty($decoded['private_key'])) {
            throw new RuntimeException('Upload is not a valid Google service account JSON.');
        }
        if (!is_dir(dirname($keyPath)) && !mkdir(dirname($keyPath), 0700, true)) {
            throw new RuntimeException('Could not create config/google.');
        }
        if (!move_uploaded_file($_FILES['service_account']['tmp_name'], $keyPath)) {
            throw new RuntimeException('Could not save the service account JSON securely.');
        }
        chmod($keyPath, 0600);
        acps_update_env_file([
            'GOOGLE_AUTH_MODE' => 'service_account',
            'GOOGLE_SERVICE_ACCOUNT_JSON' => 'config/google/service-account.json',
            'GOOGLE_APPLICATION_CREDENTIALS' => 'config/google/service-account.json',
        ]);
        echo json_encode(['success' => true, 'message' => 'Service account JSON saved.', 'client_email' => $decoded['client_email']]);
        exit;
    }

    if ($action === 'save_drive') {
        $folder = acps_google_extract_folder_id((string)($_POST['folder_id'] ?? $_REQUEST['folder_id'] ?? ''));
        $daily = acps_env_bool('GOOGLE_DRIVE_DAILY_SUBFOLDERS', true);
        if (array_key_exists('daily_subfolders', $_POST)) $daily = filter_var($_POST['daily_subfolders'], FILTER_VALIDATE_BOOL);
        acps_update_env_file([
            'GOOGLE_DRIVE_FOLDER_ID' => $folder,
            'GOOGLE_DRIVE_DAILY_SUBFOLDERS' => $daily ? 'true' : 'false',
        ]);
        echo json_encode(['success' => true, 'folder_id' => $folder, 'daily_subfolders' => $daily]);
        exit;
    }

    if ($action === 'verify_drive') {
        $folder = acps_google_extract_folder_id((string)($_POST['folder_id'] ?? $_REQUEST['folder_id'] ?? acps_env('GOOGLE_DRIVE_FOLDER_ID')));
        if ($folder) acps_update_env_file(['GOOGLE_DRIVE_FOLDER_ID' => $folder]);
        $result = acps_google_verify_drive($folder);
        echo json_encode(['success' => true] + $result);
        exit;
    }

    if ($action === 'save_email') {
        $updates = [
            'MAIL_FROM_NAME' => (string)($_POST['mail_from_name'] ?? acps_env('MAIL_FROM_NAME')),
            'MAIL_FROM_ADDRESS' => (string)($_POST['mail_from_address'] ?? acps_env('MAIL_FROM_ADDRESS')),
            'MAIL_REPLY_TO' => (string)($_POST['mail_reply_to'] ?? acps_env('MAIL_REPLY_TO')),
            'MAIL_TRANSPORT_MODE' => (string)($_POST['transport_mode'] ?? acps_env('MAIL_TRANSPORT_MODE')),
            'GOOGLE_IMPERSONATE_USER' => (string)($_POST['impersonate_user'] ?? acps_env('GOOGLE_IMPERSONATE_USER')),
            'MAIL_SMTP_USER' => (string)($_POST['smtp_user'] ?? acps_env('MAIL_SMTP_USER')),
        ];
        $password = (string)($_POST['smtp_app_password'] ?? '');
        if ($password !== '') $updates['MAIL_SMTP_APP_PASSWORD'] = preg_replace('/\s+/', '', $password);
        acps_update_env_file($updates);
        echo json_encode(['success' => true, 'message' => 'Email settings saved.']);
        exit;
    }

    if ($action === 'test_email') {
        $recipient = trim((string)($_POST['recipient'] ?? $_REQUEST['recipient'] ?? ''));
        if (!filter_var($recipient, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('A valid recipient email is required.');
        $mode = acps_env('MAIL_TRANSPORT_MODE', 'gmail_smtp');
        if ($mode === 'service_account_dwd' && (acps_env('GOOGLE_IMPERSONATE_USER') === '' || str_ends_with(strtolower(acps_env('GOOGLE_IMPERSONATE_USER')), '@gmail.com')) && acps_env('MAIL_SMTP_APP_PASSWORD') !== '') {
            $mode = 'gmail_smtp';
        }
        if ($mode === 'gmail_smtp') {
            if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
                $autoload = $root . '/vendor/autoload.php';
                if (is_file($autoload)) require_once $autoload;
            }
            if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) throw new RuntimeException('PHPMailer is not installed. Run composer install.');
            $mail = new PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host = 'smtp.gmail.com';
            $mail->Port = 587;
            $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPAuth = true;
            $mail->Username = acps_env('MAIL_SMTP_USER', acps_env('MAIL_FROM_ADDRESS'));
            $mail->Password = preg_replace('/\s+/', '', acps_env('MAIL_SMTP_APP_PASSWORD'));
            $mail->setFrom(acps_env('MAIL_FROM_ADDRESS'), acps_env('MAIL_FROM_NAME', 'ACPS Photos'));
            $mail->addReplyTo(acps_env('MAIL_REPLY_TO', acps_env('MAIL_FROM_ADDRESS')));
            $mail->addAddress($recipient);
            $mail->isHTML(true);
            $mail->Subject = 'ACPS Cloud & Email Verification';
            $mail->Body = '<h2>ACPS verification successful</h2><p>This test was sent via Gmail SMTP.</p>';
            $started = microtime(true);
            $mail->send();
            echo json_encode(['success' => true, 'mode' => 'gmail_smtp', 'elapsed_ms' => (int)((microtime(true) - $started) * 1000), 'message' => 'Test email sent.']);
            exit;
        }
        throw new RuntimeException('Test send is not implemented for mode ' . $mode . ' yet. Configure Gmail SMTP or OAuth.');
    }

    $account = null;
    if (is_file($keyPath)) {
        $json = json_decode((string)@file_get_contents($keyPath), true);
        if (is_array($json)) {
            $fingerprint = hash('sha256', (string)($json['private_key_id'] ?? ''));
            $account = [
                'path' => 'config/google/service-account.json',
                'client_email' => $json['client_email'] ?? '',
                'project_id' => $json['project_id'] ?? '',
                'private_key_fingerprint' => substr($fingerprint, 0, 12),
                'expected_email' => acps_env('GOOGLE_EXPECTED_SA_EMAIL'),
                'matched' => (($json['client_email'] ?? '') === acps_env('GOOGLE_EXPECTED_SA_EMAIL')),
            ];
        }
    }
    echo json_encode([
        'success' => true,
        'account' => $account,
        'folder_id' => acps_env('GOOGLE_DRIVE_FOLDER_ID'),
        'daily_subfolders' => acps_env_bool('GOOGLE_DRIVE_DAILY_SUBFOLDERS', true),
        'email' => [
            'transport_mode' => acps_env('MAIL_TRANSPORT_MODE'),
            'from_name' => acps_env('MAIL_FROM_NAME'),
            'from_address' => acps_env('MAIL_FROM_ADDRESS'),
            'reply_to' => acps_env('MAIL_REPLY_TO'),
            'impersonate_user' => acps_env('GOOGLE_IMPERSONATE_USER'),
            'smtp_user' => acps_env('MAIL_SMTP_USER'),
        ],
    ]);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
