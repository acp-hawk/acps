<?php
/**
 * Shared print naming rules for Darkroom.
 * The cart keeps normal product keys (5x7/8x10); Santa metadata changes only
 * the basename written to the printer spool.
 */
function acp_darkroom_product_code(string $productCode, string $orientation, string $variant = 'normal'): string
{
    $productCode = trim($productCode);
    $orientation = strtoupper($orientation) === 'H' ? 'H' : 'V';
    $variant = strtolower(trim($variant));

    if ($variant === 'santa_email' && $productCode === '5x7') {
        return '5x7VSE';
    }

    if ($variant === 'composite' && $productCode === '8x10') {
        return '8x10VCS';
    }

    if ($variant === 'santa' && in_array($productCode, ['5x7', '8x10'], true)) {
        return $productCode . 'VS';
    }

    return $productCode . $orientation;
}

function acp_exiftool_path(): ?string
{
    $candidates = [
        getenv('EXIFTOOL_PATH') ?: null,
        'C:\\CPS\\ExifTool\\ExifTool.exe',
        'C:\\CPS\\ExifTool\\exiftool(-k).exe',
        'C:\\CPS\\ExifTool\\exiftool.exe',
        'C:\\CPS\\exiftool.exe',
        __DIR__ . '\\..\\..\\ExifTool.exe',
    ];

    foreach ($candidates as $candidate) {
        if ($candidate && is_file($candidate)) {
            return realpath($candidate) ?: $candidate;
        }
    }

    return null;
}

function acp_set_user_comment(string $photoPath, string $email): bool
{
    $tool = acp_exiftool_path();
    if (!$tool || !is_file($photoPath) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $output = [];
    $exitCode = 1;

    if (PHP_OS_FAMILY === 'Windows' && function_exists('proc_open')) {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open(
            [$tool, '-overwrite_original_in_place', '-EXIF:UserComment=' . $email, $photoPath],
            $descriptors,
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (is_resource($process)) {
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            $combined = trim($stdout . ($stderr !== '' ? ' | ' . $stderr : ''));
            if ($combined !== '') $output[] = $combined;
        }
    } elseif (function_exists('exec')) {
        $quote = static fn(string $value): string => escapeshellarg($value);
        $command = $quote($tool) . ' -overwrite_original_in_place '
            . $quote('-EXIF:UserComment=' . $email) . ' ' . $quote($photoPath) . ' 2>&1';
        exec($command, $output, $exitCode);
    }

    if ($exitCode !== 0) {
        error_log('ExifTool UserComment failed (exit=' . $exitCode . ', tool=' . $tool . ', file=' . $photoPath . '): ' . implode(' | ', $output));
        return false;
    }

    return true;
}
