<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExportAssert
{
    public static function matches(ExportContract $contract, string $baseline, string $actual): void
    {
        self::assertReport($contract->compare($baseline, $actual));
    }

    public static function matchesContent(ExportContract $contract, string $baseline, #[\SensitiveParameter] string $actualBytes): void
    {
        self::assertReport($contract->compareContent($baseline, $actualBytes));
    }

    /** Laravel buffers streamedContent() in memory. Use matches() for large exports. */
    public static function matchesResponse(ExportContract $contract, string $baseline, #[\SensitiveParameter] TestResponse $response): void
    {
        $base = $response->baseResponse;
        Assert::assertSame(200, $base->getStatusCode(), 'Expected an HTTP 200 export response.');

        if ($base instanceof BinaryFileResponse) {
            self::matches($contract, $baseline, $base->getFile()->getPathname());

            return;
        }

        $bytes = $base instanceof StreamedResponse ? $response->streamedContent() : $base->getContent();
        Assert::assertIsString($bytes, 'The export response has no readable body.');
        self::matchesContent($contract, $baseline, $bytes);
    }

    private static function assertReport(Report $report): void
    {
        Assert::assertTrue($report->passed(), $report->summary());
    }
}
