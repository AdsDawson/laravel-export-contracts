<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Tests;

use DawsonyWeb\ExportContracts\ExportContract;
use DawsonyWeb\ExportContracts\InvalidExport;
use PHPUnit\Framework\TestCase;

final class ApprovalTest extends TestCase
{
    private string $dir;

    private string $baseline;

    private string|false $ci;

    private ExportContract $contract;

    protected function setUp(): void
    {
        $this->ci = getenv('CI');
        $this->dir = __DIR__.'/../examples/shopping/';
        $this->baseline = tempnam(sys_get_temp_dir(), 'approval-');
        $this->contract = ExportContract::fromFile($this->dir.'contract.json');
        copy($this->dir.'approved.csv', $this->baseline);
    }

    protected function tearDown(): void
    {
        putenv($this->ci === false ? 'CI' : 'CI='.$this->ci);
        unlink($this->baseline);
    }

    public function test_approval_is_explicit_and_preserves_exact_candidate_bytes(): void
    {
        putenv('CI');
        $candidate = $this->dir.'changed.csv';
        self::assertFalse($this->contract->compare($this->baseline, $candidate)->passed());
        self::assertFileEquals($this->dir.'approved.csv', $this->baseline);
        $this->contract->approveLocally($candidate, $this->baseline);
        self::assertFileEquals($candidate, $this->baseline);
        self::assertTrue($this->contract->compare($this->baseline, $candidate)->passed());
    }

    public function test_duplicate_identity_cannot_replace_approved_file(): void
    {
        putenv('CI');
        $this->expectException(InvalidExport::class);
        try {
            $this->contract->approveLocally($this->dir.'duplicate.csv', $this->baseline);
        } finally {
            self::assertFileEquals($this->dir.'approved.csv', $this->baseline);
        }
    }

    public function test_ci_guard_leaves_file_untouched(): void
    {
        putenv('CI=true');
        $this->expectException(InvalidExport::class);
        try {
            $this->contract->approveLocally($this->dir.'changed.csv', $this->baseline);
        } finally {
            self::assertFileEquals($this->dir.'approved.csv', $this->baseline);
        }
    }
}
