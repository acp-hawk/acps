<?php
require_once __DIR__ . '/config/env.php';

/**
 * ACPS90 Google Auth Setup Tool v9.0
 * Run this from CLI: php auth_setup.php
 * This script generates the permanent token.json for GMailer.
 */

$tokenPath = __DIR__ . '/config/google/token.json';

$credentialsDir = __DIR__ . '/config/google';
$credentialsPath = '';
$configuredPath = acps_env('GC_CLIENT_SECRETS_PATH', '');
if ($configuredPath !== '') {
    $normalizedPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $configuredPath);
    $isAbsolute = str_starts_with($normalizedPath, DIRECTORY_SEPARATOR)
        || preg_match('/^[A-Za-z]:/', $normalizedPath) === 1;
    $configuredCandidate = $isAbsolute
        ? $normalizedPath
        : __DIR__ . DIRECTORY_SEPARATOR . $normalizedPath;
    if (is_file($configuredCandidate)) {
        $credentialsPath = $configuredCandidate;
    } else {
        $credentialsCandidate = $credentialsDir . DIRECTORY_SEPARATOR . basename($normalizedPath);
        if (is_file($credentialsCandidate)) $credentialsPath = $credentialsCandidate;
    }
}

// Keep the setup and mailer on the same client when no configured path exists.
if ($credentialsPath === '' && is_file($credentialsDir . '/credentials.json')) {
    $credentialsPath = $credentialsDir . '/credentials.json';
}
if ($credentialsPath === '') {
    $matches = glob($credentialsDir . '/client_secret_*.json');
    if (!empty($matches)) $credentialsPath = $matches[0];
}

$credentialsDir = __DIR__ . '/config/google';

# Prefer explicit env var if provided
$credentialsPath = getenv('GC_CLIENT_SECRETS_PATH') ?: '';

# Common default
if (empty($credentialsPath)) {
    $credentialsPath = $credentialsDir . '/credentials.json';
}

# If the default doesn't exist, try to find any client_secret_*.json file in the folder
if (!file_exists($credentialsPath)) {
    $matches = glob($credentialsDir . '/client_secret_*.json');
    if (!empty($matches)) {
        $credentialsPath = $matches[0];
    }
}

if (!file_exists($credentialsPath)) {
    $msg = "Error: No client secret file found in config/google/.\n";
    $msg .= "Please set GC_CLIENT_SECRETS_PATH env var or place your OAuth client_secret JSON as one of:\n";
    $msg .= "  - config/google/credentials.json\n";
    $msg .= "  - config/google/client_secret_*.json\n";
    $msg .= "Example: setx GC_CLIENT_SECRETS_PATH \"C:\\UniServerZ\\www\\config\\google\\client_secret_84874139595-1p95fg0qag4gb7u91raqomo3vmb1sa0t.apps.googleusercontent.com.json\"\n";
    die($msg);
}

echo "Using client secrets file: $credentialsPath\n";

$creds = json_decode(file_get_contents($credentialsPath), true);
$config = $creds['installed'] ?? null;

if (!$config) {
    die("Error: Invalid credentials.json format. Ensure you are using the 'Desktop/Installed' credential type.\n");
}

$client_id = $config['client_id'];
$client_secret = $config['client_secret'];
$redirect_uri = 'http://localhost'; // Standard for desktop apps

// Scopes required for Gmail sending and Drive file management
$scopes = [
    'https://www.googleapis.com/auth/gmail.send',
    'https://www.googleapis.com/auth/drive.file',
    'https://www.googleapis.com/auth/userinfo.email'
];

// Step 1: Generate Auth URL
$authUrl = "https://accounts.google.com/o/oauth2/v2/auth?" . http_build_query([
    'client_id' => $client_id,
    'redirect_uri' => $redirect_uri,
    'response_type' => 'code',
    'scope' => implode(' ', $scopes),
    'access_type' => 'offline',
    'prompt' => 'consent'
]);

echo "1. Visit this URL in your browser:\n\n" . $authUrl . "\n\n";
echo "2. Log in as digital@hawk.alleycat.photo
\n";
echo "3. After approving, you will land on a 'This site can’t be reached' localhost page.\n";
echo "4. Copy the 'code' parameter from the URL bar (e.g., localhost/?code=4/0Af...) and paste it here:\n";

echo "\nEnter code: ";
$code = trim(fgets(STDIN));

if (empty($code)) die("Error: No code provided.\n");

// Step 2: Exchange Code for Token
$ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_CAINFO, __DIR__ . '/cacert.pem');
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
    'code' => $code,
    'client_id' => $client_id,
    'client_secret' => $client_secret,
    'redirect_uri' => $redirect_uri,
    'grant_type' => 'authorization_code'
]));

$response = curl_exec($ch);
$tokenData = json_decode($response, true);

if (isset($tokenData['error'])) {
    die("Error exchanging code: " . ($tokenData['error_description'] ?? $tokenData['error']) . "\n");
}

// Step 3: Save Token
$tokenData['created'] = time();
file_put_contents($tokenPath, json_encode($tokenData, JSON_PRETTY_PRINT));

// Step 4: Update .env file
if (isset($tokenData['refresh_token'])) {
    $envPath = __DIR__ . '/.env';
    if (file_exists($envPath)) {
        $envContent = file_get_contents($envPath);
        $tokenLine = "GC_REFRESH_TOKEN='" . $tokenData['refresh_token'] . "'";
        if (strpos($envContent, 'GC_REFRESH_TOKEN') !== false) {
            $envContent = preg_replace("/^GC_REFRESH_TOKEN=.*$/m", $tokenLine, $envContent);
        } else {
            $envContent .= "\n" . $tokenLine;
        }
        file_put_contents($envPath, $envContent);
        echo "\nSUCCESS! .env file updated with the new refresh token.\n";
    }
}


echo "\nSUCCESS! Permanent token saved to: config/google/token.json\n";
echo "Your GMailer script is now ready for autonomous operation.\n";