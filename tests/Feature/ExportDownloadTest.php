<?php

declare(strict_types=1);

namespace Tests\Feature;

use DawsonyWeb\ExportContracts\ExportAssert;
use DawsonyWeb\ExportContracts\ExportContract;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\TestCase;

/** Run inside a fresh Laravel application with the package installed by Composer. */
final class ExportDownloadTest extends TestCase
{
    private string $contract;

    private string $baseline;

    private string $actual;

    protected function setUp(): void
    {
        parent::setUp();

        $this->contract = tempnam(sys_get_temp_dir(), 'contract-');
        $this->baseline = tempnam(sys_get_temp_dir(), 'approved-');
        $this->actual = tempnam(sys_get_temp_dir(), 'actual-');

        file_put_contents($this->contract, json_encode([
            'version' => 1,
            'format' => 'csv',
            'key' => ['id'],
            'fields' => [
                'id' => ['type' => 'string'],
                'price' => ['type' => 'decimal', 'scale' => 2],
            ],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->baseline, "id,price\n0001,21.45\n0002,15.00\n");
    }

    protected function tearDown(): void
    {
        foreach ([$this->contract, $this->baseline, $this->actual] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_stream_download_compares_the_rendered_csv_in_any_row_order(): void
    {
        Route::get('/test-feed', static fn () => response()->streamDownload(static function (): void {
            $stream = fopen('php://output', 'wb');
            foreach ([['id', 'price'], ['0002', '15.00'], ['0001', '21.45']] as $row) {
                fputcsv($stream, $row, ',', '"', '');
            }
            fclose($stream);
        }, 'feed.csv', ['Content-Type' => 'text/csv']));

        $response = $this->get('/test-feed')->assertOk()->assertDownload('feed.csv');
        ExportAssert::matchesResponse(ExportContract::fromFile($this->contract), $this->baseline, $response);
    }

    public function test_download_compares_the_generated_file(): void
    {
        $path = $this->actual;
        Route::get('/test-feed', static function () use ($path) {
            file_put_contents($path, "id,price\r\n0001,21.45\r\n0002,15.00\r\n");

            return response()->download($path, 'prices.csv');
        });

        $response = $this->get('/test-feed')->assertOk()->assertDownload('prices.csv');
        ExportAssert::matchesResponse(ExportContract::fromFile($this->contract), $this->baseline, $response);
    }

    public function test_changed_response_fails_without_disclosing_values(): void
    {
        Route::get('/test-feed', static fn () => response("id,price\n0001,0.02\n0002,15.00\n"));

        $response = $this->get('/test-feed')->assertOk();
        try {
            ExportAssert::matchesResponse(ExportContract::fromFile($this->contract), $this->baseline, $response);
        } catch (ExpectationFailedException $exception) {
            self::assertStringContainsString('price', $exception->getMessage());
            self::assertRedacted($exception->getMessage());

            return;
        }

        self::fail('The price regression passed the contract.');
    }

    public function test_auto_discovered_command_produces_machine_readable_results(): void
    {
        file_put_contents($this->actual, "id,price\n0002,15.00\n0001,21.45\n");
        self::assertSame('pass', $this->runComparison(0)['status']);

        file_put_contents($this->actual, "id,price\n0002,15.00\n0001,0.02\n");
        $diff = $this->runComparison(1);
        self::assertSame('diff', $diff['status']);
        self::assertSame(1, $diff['counts']['field_changed']);

        file_put_contents($this->actual, "id,price\n0001,0.02,unexpected\n");
        $error = $this->runComparison(2);
        self::assertSame('error', $error['status']);
        self::assertNotEmpty($error['error']);
    }

    public function test_missing_arguments_use_the_error_envelope(): void
    {
        self::assertSame(2, Artisan::call('exports:compare', ['--json' => true]));
        self::assertSame('error', json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    public function test_malformed_contract_fails_without_echoing_its_contents(): void
    {
        file_put_contents($this->contract, '{"invalid":"21.45"');
        self::assertSame('error', $this->runComparison(2)['status']);
    }

    private function runComparison(int $expectedExit): array
    {
        $exit = Artisan::call('exports:compare', [
            'contract' => $this->contract,
            'baseline' => $this->baseline,
            'actual' => $this->actual,
            '--json' => true,
        ]);
        $output = Artisan::output();
        self::assertSame($expectedExit, $exit, $output);
        self::assertRedacted($output);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $report['version']);

        return $report;
    }

    private static function assertRedacted(string $output): void
    {
        foreach (['0001', '0002', '21.45', '0.02', '15.00'] as $value) {
            self::assertStringNotContainsString($value, $output);
        }
    }
}
