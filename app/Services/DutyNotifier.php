<?php

namespace App\Services;

use App\Jobs\SendTelegramMessage;
use App\Models\Duty;
use App\Models\DutyTransfer;
use App\Models\Employee;
use App\Support\RuDate;
use App\Telegram\Keyboard;
use Carbon\CarbonInterface;

/**
 * Уведомления сотрудникам. Все сообщения отправляются через очередь.
 */
class DutyNotifier
{
    /** @param  CarbonInterface[]  $dates */
    public function assigned(Employee $employee, array $dates): void
    {
        if ($dates === []) {
            return;
        }

        usort($dates, fn ($a, $b) => $a <=> $b);
        $lines = array_map(fn ($d) => '• '.RuDate::full($d), $dates);

        $this->send($employee, "📌 <b>Вам назначено дежурство</b>\n".implode("\n", $lines));
    }

    public function cancelled(Employee $employee, CarbonInterface $date): void
    {
        $this->send($employee, '🗑 Ваше дежурство на <b>'.RuDate::full($date).'</b> отменено администратором.');
    }

    public function transferRequested(DutyTransfer $transfer): void
    {
        $transfer->loadMissing('fromEmployee', 'toEmployee');

        $this->send(
            $transfer->toEmployee,
            "🔄 <b>Запрос на передачу дежурства</b>\n"
            .$transfer->fromEmployee->displayName().' просит вас принять дежурство на <b>'.RuDate::full($transfer->day()).'</b>.',
            Keyboard::inline([[
                Keyboard::button('✅ Принять', "tf:a:{$transfer->id}"),
                Keyboard::button('❌ Отклонить', "tf:d:{$transfer->id}"),
            ]]),
        );
    }

    /** Получатель видит результат в ответе на своё действие, инициатору уходит уведомление. */
    public function transferAccepted(DutyTransfer $transfer): void
    {
        $transfer->loadMissing('fromEmployee', 'toEmployee');
        $date = RuDate::full($transfer->day());

        $this->send($transfer->fromEmployee,
            "✅ {$transfer->toEmployee->displayName()} принял(а) ваше дежурство на <b>{$date}</b>. Ответственность передана.");
    }

    public function transferDeclined(DutyTransfer $transfer): void
    {
        $transfer->loadMissing('fromEmployee', 'toEmployee');
        $date = RuDate::full($transfer->day());

        $this->send($transfer->fromEmployee,
            "❌ {$transfer->toEmployee->displayName()} отклонил(а) передачу дежурства на <b>{$date}</b>. Дежурство остаётся за вами.");
    }

    public function transferWithdrawn(DutyTransfer $transfer): void
    {
        $transfer->loadMissing('fromEmployee', 'toEmployee');

        $this->send($transfer->toEmployee,
            "↩️ {$transfer->fromEmployee->displayName()} отозвал(а) запрос на передачу дежурства на <b>".RuDate::full($transfer->day()).'</b>.');
    }

    public function transferVoided(DutyTransfer $transfer): void
    {
        $transfer->loadMissing('toEmployee');

        $this->send($transfer->toEmployee,
            'ℹ️ Запрос на передачу дежурства на <b>'.RuDate::full($transfer->day()).'</b> больше не актуален: администратор изменил график.');
    }

    public function reminder(Duty $duty): void
    {
        $this->send($duty->employee, '⏰ Напоминание: завтра, <b>'.RuDate::full($duty->day()).'</b>, ваше дежурство.');
    }

    public function started(Duty $duty): void
    {
        $this->send($duty->employee, '🚨 Ваше дежурство началось: <b>'.RuDate::full($duty->day()).'</b>. Удачной смены!');
    }

    private function send(Employee $employee, string $text, ?array $markup = null): void
    {
        SendTelegramMessage::dispatch($employee->telegram_id, $text, $markup);
    }
}
