<?php

namespace App\Telegram\Handlers;

use App\Models\Duty;
use App\Support\RuDate;
use App\Telegram\Context;

class WhoIsOnDutyHandler
{
    public function show(Context $ctx): void
    {
        $today = RuDate::today();
        $current = Duty::with('employee')->where('date', $today->toDateString())->first();
        $next = Duty::with('employee')->where('date', '>', $today->toDateString())->orderBy('date')->first();

        if ($current) {
            $text = "👤 <b>Текущий дежурный</b>\n"
                .e($current->employee->name)."\n"
                .'Telegram: '.e($current->employee->usernameLabel())."\n"
                .'Дата: '.RuDate::full($current->day());

            $pending = $current->transfers()->pending()->with('toEmployee')->first();
            if ($pending) {
                $text .= "\n⏳ Ожидает подтверждения передачи: ".$pending->toEmployee->displayName();
            }
        } else {
            $text = '⚠️ На сегодня ('.RuDate::full($today).') дежурный не назначен.';
        }

        $text .= "\n\n➡️ <b>Следующий дежурный</b>\n";
        $text .= $next
            ? $next->employee->displayName().' — '.RuDate::full($next->day())
            : 'Не назначен.';

        $ctx->reply($text);
    }
}
