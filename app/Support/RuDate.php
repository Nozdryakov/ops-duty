<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Форматирование дат на русском без зависимости от системной локали.
 */
class RuDate
{
    private const WEEKDAYS = [1 => 'пн', 'вт', 'ср', 'чт', 'пт', 'сб', 'вс'];

    private const MONTHS = [1 => 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь',
        'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь'];

    /** Текущая дата в часовом поясе дежурств. */
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(config('duty.timezone'))->startOfDay();
    }

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(config('duty.timezone'));
    }

    public static function parse(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', substr($date, 0, 10), config('duty.timezone'));
    }

    public static function weekday(CarbonInterface $date): string
    {
        return self::WEEKDAYS[$date->dayOfWeekIso];
    }

    /** 05.12.2026 (пт) */
    public static function full(CarbonInterface $date): string
    {
        return $date->format('d.m.Y').' ('.self::weekday($date).')';
    }

    /** 05.12 (пт) */
    public static function short(CarbonInterface $date): string
    {
        return $date->format('d.m').' ('.self::weekday($date).')';
    }

    /** Декабрь 2026 */
    public static function monthTitle(CarbonInterface $date): string
    {
        return self::MONTHS[$date->month].' '.$date->year;
    }

    public static function isValid(string $date): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return false;
        }

        [$y, $m, $d] = array_map('intval', explode('-', $date));

        return checkdate($m, $d, $y);
    }
}
