<?php

namespace App\Telegram\Handlers;

use App\Exceptions\DutyException;
use App\Models\Duty;
use App\Models\DutyTransfer;
use App\Models\Employee;
use App\Services\DutyService;
use App\Support\RuDate;
use App\Telegram\Context;
use App\Telegram\Keyboard;

/**
 * Передача своего дежурства другому сотруднику.
 */
class TransferHandler
{
    public function __construct(private DutyService $duties) {}

    public function entry(Context $ctx): void
    {
        $duties = Duty::where('employee_id', $ctx->employee->id)
            ->where('date', '>=', RuDate::today()->toDateString())
            ->orderBy('date')
            ->limit(10)
            ->get();

        if ($duties->isEmpty()) {
            $ctx->reply('🔄 У вас нет текущих или предстоящих дежурств, которые можно передать.');

            return;
        }

        $pending = DutyTransfer::pending()
            ->with('toEmployee')
            ->whereIn('duty_id', $duties->pluck('id'))
            ->get()
            ->keyBy('duty_id');

        $rows = [];
        $lines = [];
        foreach ($duties as $duty) {
            $label = RuDate::short($duty->day());
            if ($transfer = $pending->get($duty->id)) {
                $lines[] = "• {$label} — ⏳ ожидает ответа: ".$transfer->toEmployee->displayName();
                $rows[] = [Keyboard::button("↩️ Отозвать запрос на {$label}", 'tr:wd:'.$transfer->id)];
            } else {
                $lines[] = "• {$label}";
                $rows[] = [Keyboard::button("🔄 {$label}", 'tr:p:'.$duty->dateKey())];
            }
        }
        $rows[] = [Keyboard::cancel()];

        $ctx->reply(
            "🔄 <b>Передача дежурства</b>\nВаши дежурства:\n".implode("\n", $lines)."\n\nВыберите дежурство, которое хотите передать.",
            Keyboard::inline($rows),
        );
    }

    public function callback(Context $ctx, array $args): void
    {
        $action = array_shift($args);

        match ($action) {
            'menu' => $this->entry($ctx),
            'p' => $this->chooseRecipient($ctx, $this->ownDuty($ctx, $args[0] ?? '')),
            'to' => $this->confirm($ctx, $this->ownDuty($ctx, $args[0] ?? ''), (int) ($args[1] ?? 0)),
            'ok' => $this->send($ctx, $args[0] ?? '', (int) ($args[1] ?? 0)),
            'wd' => $this->withdraw($ctx, (int) ($args[0] ?? 0)),
            default => $ctx->answer('Неизвестное действие'),
        };
    }

    private function chooseRecipient(Context $ctx, Duty $duty): void
    {
        $employees = Employee::active()->whereKeyNot($ctx->employee->id)->orderBy('name')->get();

        if ($employees->isEmpty()) {
            throw new DutyException('Нет других сотрудников, которым можно передать дежурство.');
        }

        $rows = $employees
            ->map(fn (Employee $e) => Keyboard::button($e->name, "tr:to:{$duty->dateKey()}:{$e->id}"))
            ->chunk(2)->map(fn ($c) => $c->values()->all())->values()->all();
        $rows[] = [Keyboard::back('tr:menu'), Keyboard::cancel()];

        $ctx->reply('🔄 Кому передать дежурство на <b>'.RuDate::full($duty->day()).'</b>?', Keyboard::inline($rows));
    }

    private function confirm(Context $ctx, Duty $duty, int $employeeId): void
    {
        $employee = Employee::active()->whereKeyNot($ctx->employee->id)->find($employeeId)
            ?? throw new DutyException('Сотрудник не найден.');

        $ctx->reply(
            '🔄 Передать дежурство на <b>'.RuDate::full($duty->day()).'</b> сотруднику '.$employee->displayName()."?\n\n"
            .'До подтверждения ответственность остаётся за вами.',
            Keyboard::inline([
                [Keyboard::button('📨 Отправить запрос', "tr:ok:{$duty->dateKey()}:{$employee->id}")],
                [Keyboard::back('tr:p:'.$duty->dateKey()), Keyboard::cancel()],
            ]),
        );
    }

    private function send(Context $ctx, string $date, int $employeeId): void
    {
        $to = Employee::find($employeeId) ?? throw new DutyException('Сотрудник не найден.');
        $transfer = $this->duties->requestTransfer($ctx->employee, $date, $to);

        $ctx->reply(
            '📨 Запрос на передачу дежурства на <b>'.RuDate::full($transfer->day()).'</b> отправлен '.$to->displayName().".\n"
            .'До подтверждения дежурство остаётся за вами. О результате придёт уведомление.',
        );
    }

    private function withdraw(Context $ctx, int $transferId): void
    {
        $transfer = $this->duties->withdrawTransfer($ctx->employee, $transferId);

        $ctx->reply(
            '↩️ Запрос на передачу дежурства на <b>'.RuDate::full($transfer->day()).'</b> отозван.',
            Keyboard::inline([[Keyboard::button('⬅️ К моим дежурствам', 'tr:menu')]]),
        );
    }

    private function ownDuty(Context $ctx, string $date): Duty
    {
        $duty = RuDate::isValid($date)
            ? Duty::where('date', $date)->where('employee_id', $ctx->employee->id)->first()
            : null;

        if (! $duty || $duty->day()->lt(RuDate::today())) {
            throw new DutyException('Вы не дежурите в эту дату.');
        }

        return $duty;
    }
}
