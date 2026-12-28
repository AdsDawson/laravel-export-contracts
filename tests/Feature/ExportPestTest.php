<?php

declare(strict_types=1);

use DawsonyWeb\ExportContracts\ExportAssert;
use DawsonyWeb\ExportContracts\ExportContract;

it('compares a rendered feed using its approved rows', function (): void {
    $dir = dirname(__DIR__, 2).'/vendor/dawsonyweb/laravel-export-contracts/examples/shopping';
    $contract = ExportContract::fromFile($dir.'/contract.json');

    ExportAssert::matches($contract, $dir.'/approved.csv', $dir.'/reordered.csv');
    expect($contract->compare($dir.'/approved.csv', $dir.'/changed.csv')->passed())->toBeFalse();
});
