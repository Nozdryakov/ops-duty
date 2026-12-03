<?php

namespace App\Telegram\Handlers;

use App\Models\DutyTransfer;
use App\Services\DutyService;
use App\Support\RuDate;
use App\Telegram\Context;
use App\Telegram\Keyboard;

/**
 * Входящие запросы на передачу дежурства: принять или отклонить.
 */
class AcceptHandler
{
    public function __construct(private DutyService $duties) {}

    public function entry(Context $ctx): void
    {
        $transfers = DutyTransfer::pending()
            ->with('fromEmployee')
            ->where('to_employee_id', $ctx->employee->id)
            ->where('duty_date', '>=', RuDate::today()->toDateString())
            ->orderBy('duty_date')
            ->get();

        if ($transfers->isEmpty()) {
            $ctx->reply('✅ Входящих запросов на передачу дежурства нет.');

            return;
        }

        $lines = [];
        $rows = [];
        foreach ($transfers as $transfer) {
            $date = RuDate::short($transfer->day());
            $lines[] = "• {$date} — от ".$transfer->fromEmployee->displayName();
            $rows[] = [
                Keyboard::button("✅ Принять {$date}", 'tf:a:'.$transfer->id),
                Keyboard::button('❌ Отклонить', 'tf:d:'.$transfer->id),
            ];
        }

        $ctx->reply("✅ <b>Запросы на передачу дежурства</b>\n".implode("\n", $lines), Keyboard::inline($rows));
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = $args[0] ?? '';
        $id = (int) ($args[1] ?? 0);

        if ($action === 'a') {
            $transfer = $this->duties->acceptTransfer($ctx->employee, $id);
            $ctx->reply(
                '✅ Вы приняли дежурство на <b>'.RuDate::full($transfer->day()).'</b> от '
                .$transfer->fromEmployee->displayName().'. Теперь дежурный — вы.',
            );
        } elseif ($action === 'd') {
            $transfer = $this->duties->declineTransfer($ctx->employee, $id);
            $ctx->reply(
                '❌ Вы отклонили передачу дежурства на <b>'.RuDate::full($transfer->day()).'</b> от '
                .$transfer->fromEmployee->displayName().'.',
            );
        } else {
            $ctx->answer('Неизвестное действие');
        }
    }
}
