<?php

namespace Tests\Unit;

use App\Exceptions\ApiException;
use App\Support\Exports\TabularExport;
use PHPUnit\Framework\TestCase;

/**
 * Phase 7 (2026-11-30): an export never hands over a silently cut file; above the cap it refuses with a clear message.
 *
 * Run:  php artisan test --filter=ExportCapTest
 */
class ExportCapTest extends TestCase
{
    public function test_up_to_the_cap_is_fine(): void
    {
        TabularExport::assertFits(TabularExport::MAX_ROWS);
        $this->addToAssertionCount(1);
    }

    public function test_above_the_cap_is_refused_with_the_count(): void
    {
        try {
            TabularExport::assertFits(12345, 'entries');
            $this->fail('Expected EXPORT_TOO_LARGE');
        } catch (ApiException $e) {
            $this->assertSame('EXPORT_TOO_LARGE', $e->errorCode);
            $this->assertSame(422, $e->status);
            $this->assertStringContainsString('12,345 entries', $e->getMessage());
        }
    }
}
