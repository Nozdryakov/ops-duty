<?php

namespace App\Telegram;

use App\Support\RuDate;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Инлайн-календарь на месяц.
 */
class Calendar
{
    public const BLANK = "\u{2800}";

    /**
     * @param  Closure(CarbonImmutable): array  $dayButton  кнопка для дня месяца
     * @param  string  $navPrefix  префикс callback для перехода по месяцам (добавляется Y-m)
     * @return array<int, array<int, array>>
     */
    public static function rows(CarbonImmutable $month, Closure $dayButton, string $navPrefix): array
    {
        $month = $month->startOfMonth();
        $current = RuDate::today()->startOfMonth();
        $prev = $month->subMonth();
        $next = $month->addMonth();

        $rows = [[
            $prev->lt($current) ? Keyboard::noop(self::BLANK) : Keyboard::button('◀️', $navPrefix.$prev->format('Y-m')),
            Keyboard::noop(RuDate::monthTitle($month)),
            Keyboard::button('▶️', $navPrefix.$next->format('Y-m')),
        ]];

        $rows[] = array_map(fn ($d) => Keyboard::noop($d), ['Пн', 'Вт', 'Ср', 'Чт', 'Пт', 'Сб', 'Вс']);

        $day = $month->startOfWeek(CarbonImmutable::MONDAY);
        $end = $month->endOfMonth()->endOfWeek(CarbonImmutable::SUNDAY);

        while ($day->lte($end)) {
            $row = [];
            for ($i = 0; $i < 7; $i++) {
                $row[] = $day->month === $month->month ? $dayButton($day) : Keyboard::noop(self::BLANK);
                $day = $day->addDay();
            }
            $rows[] = $row;
        }

        return $rows;
    }

    public static function parseMonth(?string $value): CarbonImmutable
    {
        if ($value && preg_match('/^\d{4}-\d{2}$/', $value)) {
            return RuDate::parse($value.'-01');
        }

        return RuDate::today()->startOfMonth();
    }
}
