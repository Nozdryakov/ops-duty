<?php

namespace App\Services;

use App\Enums\TransferStatus;
use App\Exceptions\DutyException;
use App\Models\Duty;
use App\Models\DutyTransfer;
use App\Models\Employee;
use App\Support\RuDate;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Бизнес-логика дежурств. Все изменения выполняются в транзакциях
 * с блокировкой строк; уведомления отправляются после фиксации.
 */
class DutyService
{
    public function __construct(private DutyNotifier $notifier) {}

    /**
     * Назначить сотрудника на даты. Если дата занята другим сотрудником,
     * дежурство переназначается, а прежний дежурный получает уведомление об отмене.
     *
     * @param  string[]  $dates  Y-m-d
     * @return array{assigned: string[], replaced: array<string, Employee>}
     */
    public function assign(Employee $admin, Employee $employee, array $dates): array
    {
        $this->ensureAdmin($admin);

        if (! $employee->is_active) {
            throw new DutyException('Сотрудник неактивен.');
        }

        $dates = array_values(array_unique($dates));
        sort($dates);

        if ($dates === []) {
            throw new DutyException('Не выбрано ни одной даты.');
        }

        foreach ($dates as $date) {
            $this->ensureNotPast($date);
        }

        return $this->transaction(function () use ($admin, $employee, $dates) {
            $assigned = [];
            $replaced = [];
            $after = [];

            foreach ($dates as $date) {
                $duty = Duty::where('date', $date)->lockForUpdate()->first();

                if ($duty && $duty->employee_id === $employee->id) {
                    continue;
                }

                if ($duty) {
                    $previous = $duty->employee;
                    $after = array_merge($after, $this->voidPendingTransfers($duty));
                    $duty->update([
                        'employee_id' => $employee->id,
                        'assigned_by' => $admin->id,
                        'reminder_sent_at' => null,
                        'start_notified_at' => null,
                    ]);
                    $replaced[$date] = $previous;
                    $after[] = fn () => $this->notifier->cancelled($previous, RuDate::parse($date));
                } else {
                    Duty::create(['date' => $date, 'employee_id' => $employee->id, 'assigned_by' => $admin->id]);
                }

                $assigned[] = $date;
            }

            if ($assigned !== []) {
                $after[] = fn () => $this->notifier->assigned($employee, array_map(RuDate::parse(...), $assigned));
            }

            return [['assigned' => $assigned, 'replaced' => $replaced], $after];
        });
    }

    /** Отменить дежурство на дату. */
    public function cancel(Employee $admin, string $date): void
    {
        $this->ensureAdmin($admin);
        $this->ensureNotPast($date);

        $this->transaction(function () use ($date) {
            $duty = Duty::where('date', $date)->lockForUpdate()->first();

            if (! $duty) {
                throw new DutyException('На эту дату дежурство не назначено.');
            }

            $employee = $duty->employee;
            $after = $this->voidPendingTransfers($duty);
            $duty->delete();
            $after[] = fn () => $this->notifier->cancelled($employee, RuDate::parse($date));

            return [null, $after];
        });
    }

    /** Создать запрос на передачу дежурства. Ответственность остаётся за текущим дежурным. */
    public function requestTransfer(Employee $from, string $date, Employee $to): DutyTransfer
    {
        if ($from->id === $to->id) {
            throw new DutyException('Нельзя передать дежурство самому себе.');
        }

        if (! $to->is_active) {
            throw new DutyException('Сотрудник неактивен.');
        }

        $this->ensureNotPast($date);

        return $this->transaction(function () use ($from, $date, $to) {
            $duty = Duty::where('date', $date)->lockForUpdate()->first();

            if (! $duty || $duty->employee_id !== $from->id) {
                throw new DutyException('Вы не дежурите в эту дату.');
            }

            if ($duty->transfers()->pending()->exists()) {
                throw new DutyException('По этому дежурству уже есть запрос на передачу, ожидающий ответа.');
            }

            $transfer = DutyTransfer::create([
                'duty_id' => $duty->id,
                'duty_date' => $duty->dateKey(),
                'from_employee_id' => $from->id,
                'to_employee_id' => $to->id,
                'status' => TransferStatus::Pending,
            ]);

            return [$transfer, [fn () => $this->notifier->transferRequested($transfer)]];
        });
    }

    /** Принять запрос: дежурство переходит к получателю. */
    public function acceptTransfer(Employee $actor, int $transferId): DutyTransfer
    {
        return $this->transaction(function () use ($actor, $transferId) {
            $transfer = $this->lockPendingTransferFor($actor, $transferId);
            $duty = $transfer->duty_id ? Duty::whereKey($transfer->duty_id)->lockForUpdate()->first() : null;

            if (! $duty || $duty->employee_id !== $transfer->from_employee_id || $duty->dateKey() < RuDate::today()->toDateString()) {
                $transfer->update(['status' => TransferStatus::Cancelled, 'responded_at' => now()]);

                // Фиксируем отмену запроса, но сообщаем пользователю об ошибке.
                return [new DutyException('Запрос больше не актуален: дежурство изменено или уже прошло.'), []];
            }

            $duty->update([
                'employee_id' => $transfer->to_employee_id,
                'reminder_sent_at' => null,
                'start_notified_at' => null,
            ]);
            $transfer->update(['status' => TransferStatus::Accepted, 'responded_at' => now()]);

            return [$transfer, [fn () => $this->notifier->transferAccepted($transfer)]];
        });
    }

    public function declineTransfer(Employee $actor, int $transferId): DutyTransfer
    {
        return $this->transaction(function () use ($actor, $transferId) {
            $transfer = $this->lockPendingTransferFor($actor, $transferId);
            $transfer->update(['status' => TransferStatus::Declined, 'responded_at' => now()]);

            return [$transfer, [fn () => $this->notifier->transferDeclined($transfer)]];
        });
    }

    /** Отзыв запроса его автором. */
    public function withdrawTransfer(Employee $actor, int $transferId): DutyTransfer
    {
        return $this->transaction(function () use ($actor, $transferId) {
            $transfer = DutyTransfer::whereKey($transferId)->lockForUpdate()->first();

            if (! $transfer || $transfer->from_employee_id !== $actor->id) {
                throw new DutyException('Запрос не найден.');
            }

            if ($transfer->status !== TransferStatus::Pending) {
                throw new DutyException('Запрос уже обработан.');
            }

            $transfer->update(['status' => TransferStatus::Cancelled, 'responded_at' => now()]);

            return [$transfer, [fn () => $this->notifier->transferWithdrawn($transfer)]];
        });
    }

    private function lockPendingTransferFor(Employee $actor, int $transferId): DutyTransfer
    {
        $transfer = DutyTransfer::whereKey($transferId)->lockForUpdate()->first();

        if (! $transfer || $transfer->to_employee_id !== $actor->id) {
            throw new DutyException('Запрос не найден.');
        }

        if ($transfer->status !== TransferStatus::Pending) {
            throw new DutyException(match ($transfer->status) {
                TransferStatus::Accepted => 'Этот запрос уже принят.',
                TransferStatus::Declined => 'Этот запрос уже отклонён.',
                default => 'Этот запрос отменён.',
            });
        }

        return $transfer;
    }

    /** @return Closure[] уведомления получателям аннулированных запросов */
    private function voidPendingTransfers(Duty $duty): array
    {
        $after = [];

        foreach ($duty->transfers()->pending()->lockForUpdate()->get() as $transfer) {
            $transfer->update(['status' => TransferStatus::Cancelled, 'responded_at' => now()]);
            $after[] = fn () => $this->notifier->transferVoided($transfer);
        }

        return $after;
    }

    private function ensureAdmin(Employee $employee): void
    {
        if (! $employee->is_active || ! $employee->isAdmin()) {
            throw new DutyException('Недостаточно прав: действие доступно только администратору.');
        }
    }

    private function ensureNotPast(string $date): void
    {
        if (! RuDate::isValid($date)) {
            throw new DutyException('Некорректная дата.');
        }

        if (RuDate::parse($date)->lt(RuDate::today())) {
            throw new DutyException('Нельзя изменять дежурства в прошедшие даты.');
        }
    }

    /**
     * Выполняет $callback в транзакции. Callback возвращает [результат, отложенные действия];
     * отложенные действия (уведомления) выполняются только после фиксации транзакции.
     * Если результат — DutyException, изменения фиксируются, а исключение выбрасывается.
     */
    private function transaction(Closure $callback): mixed
    {
        try {
            [$result, $after] = DB::transaction($callback, 3);
        } catch (UniqueConstraintViolationException) {
            throw new DutyException('Дата уже занята другим дежурным. Обновите данные и попробуйте снова.');
        }

        foreach ($after as $action) {
            $action();
        }

        if ($result instanceof DutyException) {
            throw $result;
        }

        return $result;
    }
}
