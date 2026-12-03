<?php

namespace App\Telegram\Handlers;

use App\Models\Duty;
use App\Support\RuDate;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use Carbon\CarbonImmutable;

class ScheduleHandler
{
    public function show(Context $ctx, ?string $weekStart = null): void
    {
        $today = RuDate::today();
        $start = ($weekStart && RuDate::isValid($weekStart) ? RuDate::parse($weekStart) : $today)
            ->startOfWeek(CarbonImmutable::MONDAY);
        $end = $start->addDays(6);

        $duties = Duty::with('employee')
            ->whereBetween('date', [$start->toDateString(), $end->toDateString()])
            ->get()
            ->keyBy(fn (Duty $d) => $d->dateKey());

        $lines = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $duty = $duties->get($day->toDateString());
            $label = mb_convert_case(RuDate::weekday($day), MB_CASE_TITLE).' '.$day->format('d.m');
            $who = $duty ? $duty->employee->displayName() : '⚠️ <i>не назначен</i>';
            $line = "{$label} — {$who}";

            $lines[] = $day->equalTo($today) ? "👉 <b>{$line}</b> (сегодня)" : "▫️ {$line}";
        }

        $title = $start->isSameWeek($today) ? 'текущая неделя' : $start->format('d.m').' – '.$end->format('d.m.Y');

        $text = "📅 <b>График дежурств</b> ({$title})\n"
            .$start->format('d.m.Y').' – '.$end->format('d.m.Y')."\n\n"
            .implode("\n", $lines);

        $ctx->reply($text, Keyboard::inline([
            [
                Keyboard::button('◀️ Пред. неделя', 'sch:'.$start->subWeek()->toDateString()),
                Keyboard::button('След. неделя ▶️', 'sch:'.$start->addWeek()->toDateString()),
            ],
            $start->isSameWeek($today) ? null : [Keyboard::button('🔘 Текущая неделя', 'sch:'.$today->toDateString())],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        $this->show($ctx, $args[0] ?? null);
    }
}
