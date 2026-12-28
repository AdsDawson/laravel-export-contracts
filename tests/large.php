<?php

declare(strict_types=1);

use DawsonyWeb\ExportContracts\ExportContract;

require dirname(__DIR__).'/vendor/autoload.php';

$approved = tempnam(sys_get_temp_dir(), 'approved-');
$candidate = tempnam(sys_get_temp_dir(), 'candidate-');
$count = 100000;
try {
    foreach ([$approved, $candidate] as $file) {
        $handle = fopen($file, 'wb');
        fwrite($handle, "sku,price\n");
        for ($i = 0; $i < $count; $i++) {
            $key = $file === $approved ? $i : $count - 1 - $i;
            fprintf($handle, "%08d,21.45\n", $key);
        }
        fclose($handle);
    }
    $contract = ExportContract::fromArray([
        'version' => 1, 'format' => 'csv', 'key' => ['sku'],
        'fields' => ['sku' => [], 'price' => ['type' => 'decimal', 'scale' => 2]],
    ]);
    $report = $contract->compare($approved, $candidate);
    if (! $report->passed()) {
        throw new RuntimeException($report->summary());
    }
    printf("%d reversed rows matched, PHP peak %d bytes\n", $count, memory_get_peak_usage(true));
} finally {
    unlink($approved);
    unlink($candidate);
}
