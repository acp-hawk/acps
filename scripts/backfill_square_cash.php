<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/api/square_cash_sync.php';

function acp_square_cash_backfill_usage(): void
{
    echo "Usage: php scripts/backfill_square_cash.php --date=YYYY-MM-DD [--dry-run] [--order=1074] [--location=Name]\n";
    echo "       php scripts/backfill_square_cash.php --help\n\n";
    echo "Options:\n";
    echo "  --date=DATE       Receipt date (YYYY-MM-DD or YYYY/MM/DD), required\n";
    echo "  --dry-run         Scan and check Square, without creating payments or changing files\n";
    echo "  --order=ID        Process one order only\n";
    echo "  --location=NAME   Override the location name written to Square\n";
    echo "  --help            Show this help\n";
}

$options = getopt('', ['date:', 'dry-run', 'order:', 'location:', 'help']);
if (isset($options['help'])) {
    acp_square_cash_backfill_usage();
    exit(0);
}

$dateInput = (string)($options['date'] ?? '');
$dateISO = acp_square_cash_normalize_date($dateInput);
if ($dateISO === null) {
    fwrite(STDERR, "A valid --date=YYYY-MM-DD (or YYYY/MM/DD) is required.\n\n");
    acp_square_cash_backfill_usage();
    exit(2);
}

$orderFilter = isset($options['order']) ? trim((string)$options['order']) : '';
if ($orderFilter !== '' && !preg_match('/^\d+$/', $orderFilter)) {
    fwrite(STDERR, "--order must contain only digits.\n");
    exit(2);
}
$dryRun = array_key_exists('dry-run', $options);
$locationOverride = isset($options['location']) ? trim((string)$options['location']) : null;

$folderDate = str_replace('-', '/', $dateISO);
$receiptsDir = acp_square_cash_project_root() . '/photos/' . $folderDate . '/receipts';
if (!is_dir($receiptsDir)) {
    fwrite(STDERR, "Receipts directory not found: {$receiptsDir}\n");
    exit(1);
}

$files = glob($receiptsDir . '/*.txt') ?: [];
if ($orderFilter !== '') {
    $files = array_values(array_filter($files, static function (string $file) use ($orderFilter): bool {
        return pathinfo($file, PATHINFO_FILENAME) === $orderFilter;
    }));
}
usort($files, static function (string $left, string $right): int {
    $leftId = pathinfo($left, PATHINFO_FILENAME);
    $rightId = pathinfo($right, PATHINFO_FILENAME);
    if (ctype_digit($leftId) && ctype_digit($rightId)) {
        return (int)$leftId <=> (int)$rightId;
    }
    return strnatcasecmp($leftId, $rightId);
});

$buckets = [
    'synced' => ['label' => 'SYNCED', 'count' => 0, 'amount' => 0.0],
    'dry_run' => ['label' => 'DRY-RUN', 'count' => 0, 'amount' => 0.0],
    'stamped' => ['label' => 'SKIP-STAMPED', 'count' => 0, 'amount' => 0.0],
    'exists' => ['label' => 'SKIP-IN-SQUARE', 'count' => 0, 'amount' => 0.0],
    'due' => ['label' => 'SKIP-DUE', 'count' => 0, 'amount' => 0.0],
    'void' => ['label' => 'SKIP-VOID', 'count' => 0, 'amount' => 0.0],
    'card' => ['label' => 'SKIP-CARD', 'count' => 0, 'amount' => 0.0],
    'other' => ['label' => 'SKIP-OTHER', 'count' => 0, 'amount' => 0.0],
    'errors' => ['label' => 'ERROR', 'count' => 0, 'amount' => 0.0],
];

$paymentIndex = [];
$lookupError = null;
if ($files) {
    try {
        $paymentIndex = acp_square_cash_fetch_payment_index($dateISO);
    } catch (Throwable $e) {
        $lookupError = $e->getMessage();
        fwrite(STDERR, "Square duplicate lookup failed: {$lookupError}\n");
    }
}

$auditPath = acp_square_cash_project_root() . '/logs/square_cash_backfill_' . $dateISO . '.log';
$audit = static function (string $status, array $receipt, ?string $paymentId = null, ?string $detail = null) use ($auditPath, $dateISO): void {
    $directory = dirname($auditPath);
    if (!is_dir($directory)) {
        @mkdir($directory, 0777, true);
    }
    $line = sprintf(
        "[%s] date=%s order=%s status=%s amount=%.2f payment_id=%s%s\n",
        date('Y-m-d H:i:s'),
        $dateISO,
        (string)($receipt['order_id'] ?? ''),
        $status,
        (float)($receipt['amount'] ?? 0),
        $paymentId ?? '-',
        $detail ? ' detail=' . str_replace(["\r", "\n"], ' ', $detail) : ''
    );
    @file_put_contents($auditPath, $line, FILE_APPEND | LOCK_EX);
};

echo sprintf("Square Cash backfill for %s%s\n", $dateISO, $dryRun ? ' (dry run)' : '');
echo sprintf("Receipts: %d\n\n", count($files));

foreach ($files as $file) {
    $receipt = acp_inspect_receipt_for_square_cash($file);
    $orderId = (string)$receipt['order_id'];
    $bucket = null;
    $detail = '';

    if ($receipt['status'] === 'cash_due') {
        $bucket = 'due';
        $detail = 'unpaid cash order';
    } elseif ($receipt['status'] === 'cash_void') {
        $bucket = 'void';
        $detail = 'voided cash order';
    } elseif ($receipt['status'] === 'non_cash') {
        $bucket = 'card';
        $detail = 'Square or QR payment';
    } elseif ($receipt['status'] !== 'cash_paid') {
        $bucket = 'other';
        $detail = 'not a paid cash receipt';
    } elseif ($receipt['confirmation_id'] !== '') {
        $bucket = 'stamped';
        $detail = $receipt['confirmation_type'] . ' ' . $receipt['confirmation_id'];
    } elseif ($lookupError !== null) {
        $bucket = 'errors';
        $detail = 'Square duplicate lookup unavailable: ' . $lookupError;
    } else {
        try {
            $result = acp_square_cash_sync_payment(
                $receipt,
                $file,
                $dateISO,
                $paymentIndex,
                $dryRun,
                $locationOverride
            );

            if ($result['status'] === 'already_stamped') {
                $bucket = 'stamped';
                $detail = 'confirmation ' . ($result['payment_id'] ?? 'present');
            } elseif ($result['status'] === 'exists_in_square') {
                $bucket = 'exists';
                $detail = 'payment ' . ($result['payment_id'] ?? 'matched');
                $audit('exists_in_square', $receipt, $result['payment_id'] ?? null, $detail);
            } elseif ($result['status'] === 'dry_run') {
                $bucket = 'dry_run';
                $detail = 'would create Square cash payment';
            } else {
                $bucket = 'synced';
                $detail = 'payment ' . $result['payment_id'];
                $audit('created', $receipt, $result['payment_id'] ?? null);
            }
        } catch (Throwable $e) {
            $bucket = 'errors';
            $detail = $e->getMessage();
            $audit('error', $receipt, null, $detail);
        }
    }

    $amount = (float)$receipt['amount'];
    $buckets[$bucket]['count']++;
    $buckets[$bucket]['amount'] += $amount;
    printf(
        "[%s] #%s $%0.2f - %s\n",
        $buckets[$bucket]['label'],
        $orderId !== '' ? $orderId : pathinfo($file, PATHINFO_FILENAME),
        $amount,
        $detail
    );
}

echo "\nReconciliation summary\n";
foreach ($buckets as $bucket) {
    printf("%-16s %4d orders  $%0.2f\n", $bucket['label'], $bucket['count'], $bucket['amount']);
}
$totalCount = array_sum(array_column($buckets, 'count'));
$totalAmount = array_sum(array_column($buckets, 'amount'));
printf("%-16s %4d orders  $%0.2f\n", 'TOTAL', $totalCount, $totalAmount);

exit($buckets['errors']['count'] > 0 ? 1 : 0);