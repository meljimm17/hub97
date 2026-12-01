<?php

namespace Tests\Unit;

use App\Support\Shift;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShiftTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function timestamps(): array
    {
        return [
            'opening 3:00 PM' => ['2026-12-02 15:00:00', '2026-12-02'],
            'evening 10:15 PM' => ['2026-12-02 22:15:00', '2026-12-02'],
            'midnight slot 12:30 AM' => ['2026-12-03 00:30:00', '2026-12-02'],
            'closing 1:00 AM' => ['2026-12-03 01:00:00', '2026-12-02'],
            'early 5:59 AM' => ['2026-12-03 05:59:00', '2026-12-02'],
            'morning 6:00 AM' => ['2026-12-03 06:00:00', '2026-12-03'],
        ];
    }

    #[DataProvider('timestamps')]
    public function test_shift_date_for_timestamp(string $at, string $expected): void
    {
        $this->assertSame($expected, Shift::dateFor(CarbonImmutable::parse($at, 'Asia/Manila'))->toDateString());
    }

    public function test_slot_hours_and_labels(): void
    {
        $this->assertSame([15, 16, 17, 18, 19, 20, 21, 22, 23, 24], Shift::slotHours());
        $this->assertSame('3:00 PM - 4:00 PM', Shift::slotLabel(15));
        $this->assertSame('11:00 PM - 12:00 AM', Shift::slotLabel(23));
        $this->assertSame('12:00 AM - 1:00 AM', Shift::slotLabel(24));
    }

    public function test_slot_24_starts_after_midnight_of_next_calendar_day(): void
    {
        $this->assertSame('2026-12-03 00:00', Shift::slotStart('2026-12-02', 24)->format('Y-m-d H:i'));
        $this->assertSame('2026-12-03 01:00', Shift::closesAt('2026-12-02')->format('Y-m-d H:i'));
    }
}
