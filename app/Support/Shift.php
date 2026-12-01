<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Hub 97 business day: 3:00 PM – 1:00 AM (AGENTS.md §7.1–7.2).
 *
 * Timestamps from 00:00 to 05:59 belong to the previous calendar day's shift.
 * Slots are stored as slot_hour 15..24 (24 = 12:00 AM – 1:00 AM).
 */
final class Shift
{
    public const OPEN_HOUR = 15;

    public const CLOSE_HOUR = 25; // 1:00 AM of the next calendar day

    public const ROLLOVER_HOUR = 6;

    /**
     * @return list<int>
     */
    public static function slotHours(): array
    {
        return range(self::OPEN_HOUR, self::CLOSE_HOUR - 1);
    }

    public static function dateFor(?DateTimeInterface $at = null): CarbonImmutable
    {
        $at = CarbonImmutable::instance($at ?? Carbon::now())->setTimezone(config('app.timezone'));

        if ($at->hour < self::ROLLOVER_HOUR) {
            $at = $at->subDay();
        }

        return $at->startOfDay();
    }

    public static function today(): CarbonImmutable
    {
        return self::dateFor();
    }

    /**
     * Absolute start time of a slot on a given shift date.
     */
    public static function slotStart(DateTimeInterface|string $shiftDate, int $slotHour): CarbonImmutable
    {
        return CarbonImmutable::parse($shiftDate, config('app.timezone'))->startOfDay()->addHours($slotHour);
    }

    public static function slotLabel(int $slotHour): string
    {
        return self::hourLabel($slotHour).' - '.self::hourLabel($slotHour + 1);
    }

    public static function hourLabel(int $hour): string
    {
        $h = $hour % 24;
        $suffix = $h < 12 ? 'AM' : 'PM';
        $display = $h % 12 === 0 ? 12 : $h % 12;

        return $display.':00 '.$suffix;
    }

    public static function opensAt(DateTimeInterface|string $shiftDate): CarbonImmutable
    {
        return self::slotStart($shiftDate, self::OPEN_HOUR);
    }

    public static function closesAt(DateTimeInterface|string $shiftDate): CarbonImmutable
    {
        return self::slotStart($shiftDate, self::CLOSE_HOUR);
    }
}
