<?php

namespace App\Console\Commands;

use App\Models\Duty;
use App\Services\DutyNotifier;
use App\Support\RuDate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Напоминания о завтрашнем дежурстве и уведомления о начале дежурства.
 * Запускается планировщиком каждую минуту; повторная отправка исключена отметками в БД.
 */
class SendDutyNotifications extends Command
{
    protected $signature = 'duty:notify';

    protected $description = 'Отправить напоминания о завтрашнем дежурстве и уведомления о начале дежурства';

    public function handle(DutyNotifier $notifier): int
    {
        $now = RuDate::now();
        $today = RuDate::today();

        if ($now->format('H:i') >= $this->time('duty.reminder_time')) {
            $sent = $this->notify($today->addDay()->toDateString(), 'reminder_sent_at', fn (Duty $d) => $notifier->reminder($d));
            $sent && $this->info("Напоминаний отправлено: {$sent}");
        }

        if ($now->format('H:i') >= $this->time('duty.start_time')) {
            $sent = $this->notify($today->toDateString(), 'start_notified_at', fn (Duty $d) => $notifier->started($d));
            $sent && $this->info("Уведомлений о начале отправлено: {$sent}");
        }

        return self::SUCCESS;
    }

    private function notify(string $date, string $flag, callable $send): int
    {
        $duty = DB::transaction(function () use ($date, $flag) {
            $duty = Duty::with('employee')->where('date', $date)->whereNull($flag)->lockForUpdate()->first();
            $duty?->update([$flag => now()]);

            return $duty;
        });

        if (! $duty) {
            return 0;
        }

        $send($duty);

        return 1;
    }

    private function time(string $key): string
    {
        return str_pad((string) config($key), 5, '0', STR_PAD_LEFT);
    }
}
