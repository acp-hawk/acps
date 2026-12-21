<?php

if (!function_exists('acps_env')) {
    function acps_env(string $key, $default = '') {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        return $value === false || $value === null || $value === '' ? $default : $value;
    }

    function acps_env_bool(string $key, bool $default = false): bool {
        $value = acps_env($key, null);
        if ($value === null) return $default;
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }

    function acps_load_env_file(string $path): void {
        if (!is_file($path)) return;
        $lines = @file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) return;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (!str_contains($line, '=')) continue;
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if ($key === '' || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key)) continue;
            $value = trim($value);
            $first = $value[0] ?? '';
            if ($first === '"' || $first === "'") {
                $escaped = false;
                $closingQuote = null;
                for ($i = 1, $length = strlen($value); $i < $length; $i++) {
                    if ($value[$i] === $first && !$escaped) {
                        $closingQuote = $i;
                        break;
                    }
                    if ($value[$i] === '\\' && !$escaped) {
                        $escaped = true;
                    } else {
                        $escaped = false;
                    }
                }
                if ($closingQuote === null) {
                    error_log('Invalid .env syntax for ' . $key . ' in ' . basename($path) . ': unmatched quote.');
                    continue;
                }
                $trailing = trim(substr($value, $closingQuote + 1));
                if ($trailing !== '' && $trailing[0] !== '#') {
                    error_log('Invalid .env syntax for ' . $key . ' in ' . basename($path) . ': unexpected text after quoted value.');
                    continue;
                }
                $value = substr($value, 1, $closingQuote - 1);
                if ($first === '"') {
                    $value = str_replace(['\\"', '\\\\'], ['"', '\\'], $value);
                }
            } else {
                $value = preg_replace('/\s+#.*$/', '', $value) ?? $value;
                if (preg_match('/\s/', trim($value))) {
                    error_log('Invalid .env syntax for ' . $key . ' in ' . basename($path) . ': quote values containing whitespace.');
                    continue;
                }
            }
            if (!array_key_exists($key, $_ENV) && getenv($key) === false) {
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
    }

    function acps_update_env_file(array $updates, ?string $envPath = null): bool {
        $root = dirname(__DIR__);
        $path = $envPath ? $envPath : $root . '/.env';
        $text = is_file($path) ? (string)@file_get_contents($path) : '';
        $lines = $text === '' ? [] : preg_split('/\r\n|\n|\r/', $text);
        $seen = [];
        foreach ($updates as $key => $value) {
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string)$key)) continue;
            $key = (string)$key;
            $string = (string)$value;
            $quote = str_contains($string, ' ') || str_contains($string, '#') || str_contains($string, '"');
            $encoded = $quote ? '"' . str_replace(['\\', '"'], ['\\\\', '\\\"'], $string) . '"' : $string;
            $found = false;
            foreach ($lines as $i => $line) {
                if (preg_match('/^\s*' . preg_quote($key, '/') . '\s*=/', $line)) {
                    $comment = '';
                    if (preg_match('/(\s+#.*)$/', $line, $commentMatch)) $comment = $commentMatch[1];
                    $lines[$i] = $key . '=' . $encoded . $comment;
                    $found = true;
                    break;
                }
            }
            if (!$found) $lines[] = $key . '=' . $encoded;
            $seen[$key] = true;
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true)) return false;
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, implode(PHP_EOL, $lines) . (count($lines) ? PHP_EOL : ''), LOCK_EX) === false) return false;
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }
        foreach ($seen as $key => $_) {
            $value = (string)($updates[$key] ?? '');
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv($key . '=' . $value);
        }
        return true;
    }

    $acpsRoot = dirname(__DIR__);
    acps_load_env_file($acpsRoot . '/.env');
    acps_load_env_file($acpsRoot . '/.env.local');

    $squares = acps_env('SQUARE_ENVIRONMENT', acps_env('ENVIRONMENT', 'production'));
    $_ENV['SQUARE_ENVIRONMENT'] = $squares;
    $_ENV['ENVIRONMENT'] = $squares;
    putenv('SQUARE_ENVIRONMENT=' . $squares);
    putenv('ENVIRONMENT=' . $squares);

    if (acps_env('BRAND_LOGO_PATH') === '' && acps_env('LOCATION_LOGO') !== '') {
        $_ENV['BRAND_LOGO_PATH'] = acps_env('LOCATION_LOGO');
    }
    if (acps_env('LOCATION_LOGO') === '' && acps_env('BRAND_LOGO_PATH') !== '') {
        $_ENV['LOCATION_LOGO'] = acps_env('BRAND_LOGO_PATH');
    }
    if (acps_env('IP_FIRE') === '' && acps_env('PRINTER_IP_FIRE') !== '') {
        $_ENV['IP_FIRE'] = acps_env('PRINTER_IP_FIRE');
    }
    if (acps_env('PRINTER_IP_FIRE') === '' && acps_env('IP_FIRE') !== '') {
        $_ENV['PRINTER_IP_FIRE'] = acps_env('IP_FIRE');
    }
    if (acps_env('GOOGLE_SERVICE_ACCOUNT_JSON') === '') {
        $sa = acps_env('GOOGLE_APPLICATION_CREDENTIALS', 'config/google/service-account.json');
        $_ENV['GOOGLE_SERVICE_ACCOUNT_JSON'] = $sa;
    }
    if (acps_env('GOOGLE_APPLICATION_CREDENTIALS') === '') {
        $_ENV['GOOGLE_APPLICATION_CREDENTIALS'] = acps_env('GOOGLE_SERVICE_ACCOUNT_JSON');
    }
}
