<?php

namespace App\Telegram\Handlers;

use App\Exceptions\DutyException;
use App\Models\Duty;
use App\Models\Employee;
use App\Services\DutyService;
use App\Support\RuDate;
use App\Telegram\Calendar;
use App\Telegram\Context;
use App\Telegram\Keyboard;
use App\Telegram\StateStore;
use Carbon\CarbonImmutable;

/**
 * Назначение, изменение и отмена дежурств (только администратор).
 */
class AssignHandler
{
    private const FLOW = 'assign';

    public function __construct(
        private DutyService $duties,
        private StateStore $state,
    ) {}

    public function entry(Context $ctx): void
    {
        $this->authorize($ctx);
        $this->state->forget($ctx->employee->id, self::FLOW);

        $ctx->reply("✏️ <b>Управление дежурствами</b>\nВыберите действие:", Keyboard::inline([
            [Keyboard::button('➕ Назначить дежурство', 'as:new')],
            [Keyboard::button('🗂 Изменить или отменить', 'as:edit')],
            [Keyboard::cancel()],
        ]));
    }

    public function callback(Context $ctx, array $args): void
    {
        // Права проверяются на каждом шаге, а не только при показе кнопки.
        $this->authorize($ctx);

        $action = array_shift($args);

        match ($action) {
            'menu' => $this->entry($ctx),
            'new' => $this->chooseEmployee($ctx),
            'emp' => $this->startSelection($ctx, (int) ($args[0] ?? 0)),
            'cal' => $this->selectionCalendar($ctx, Calendar::parseMonth($args[0] ?? null)),
            'd' => $this->toggleDate($ctx, (string) ($args[0] ?? '')),
            'review' => $this->review($ctx),
            'ok' => $this->confirm($ctx),
            'edit' => $this->editCalendar($ctx, Calendar::parseMonth($args[0] ?? null)),
            'e' => $this->editDay($ctx, $this->date($args[0] ?? '')),
            'rep' => $this->chooseReplacement($ctx, $this->date($args[0] ?? '')),
            'rp' => $this->confirmReplacement($ctx, $this->date($args[0] ?? ''), (int) ($args[1] ?? 0)),
            'rpok' => $this->replace($ctx, $this->date($args[0] ?? ''), (int) ($args[1] ?? 0)),
            'del' => $this->confirmCancel($ctx, $this->date($args[0] ?? '')),
            'delok' => $this->cancel($ctx, $this->date($args[0] ?? '')),
            default => $ctx->answer('Неизвестное действие'),
        };
    }

    // --- Назначение ---------------------------------------------------------

    private function chooseEmployee(Context $ctx): void
    {
        $this->state->forget($ctx->employee->id, self::FLOW);

        $ctx->reply('👥 <b>Назначение дежурства</b>'."\nВыберите сотрудника:", Keyboard::inline([
            ...$this->employeeButtons('as:emp:'),
            [Keyboard::back('as:menu'), Keyboard::cancel()],
        ]));
    }

    private function startSelection(Context $ctx, int $employeeId): void
    {
        $employee = $this->activeEmployee($employeeId);
        $this->state->put($ctx->employee->id, self::FLOW, ['employee_id' => $employee->id, 'dates' => []]);

        $this->selectionCalendar($ctx, RuDate::today()->startOfMonth());
    }

    private function selectionCalendar(Context $ctx, CarbonImmutable $month): void
    {
        $state = $this->requireState($ctx);
        $employee = $this->activeEmployee($state['employee_id']);
        $selected = array_flip($state['dates']);
        $today = RuDate::today();
        $busy = $this->dutiesInMonth($month);

        $rows = Calendar::rows($month, function (CarbonImmutable $day) use ($selected, $today, $busy, $employee) {
            $key = $day->toDateString();

            if ($day->lt($today)) {
                return Keyboard::noop('·');
            }

            $label = (string) $day->day;
            if (isset($selected[$key])) {
                $label = '✅'.$label;
            } elseif (isset($busy[$key])) {
                $label .= $busy[$key]->employee_id === $employee->id ? '★' : '•';
            }

            return Keyboard::button($label, 'as:d:'.$key);
        }, 'as:cal:');

        $rows[] = [Keyboard::button('➡️ Далее (выбрано: '.count($selected).')', 'as:review')];
        $rows[] = [Keyboard::back('as:new'), Keyboard::cancel()];

        $ctx->reply(
            '📅 <b>Выберите даты</b> для '.$employee->displayName()."\n"
            ."Нажмите на день, чтобы выбрать его или снять выбор.\n\n"
            ."✅ — выбрано, • — назначен другой сотрудник, ★ — уже дежурит этот сотрудник.\n"
            .'Прошедшие даты недоступны.',
            Keyboard::inline($rows),
        );
    }

    private function toggleDate(Context $ctx, string $date): void
    {
        $state = $this->requireState($ctx);

        if (! RuDate::isValid($date) || RuDate::parse($date)->lt(RuDate::today())) {
            $ctx->answer('Эту дату выбрать нельзя.', true);

            return;
        }

        $dates = $state['dates'];
        if (in_array($date, $dates, true)) {
            $dates = array_values(array_diff($dates, [$date]));
        } else {
            $dates[] = $date;
        }

        sort($dates);
        $state['dates'] = $dates;
        $this->state->put($ctx->employee->id, self::FLOW, $state);

        $this->selectionCalendar($ctx, RuDate::parse($date)->startOfMonth());
    }

    private function review(Context $ctx): void
    {
        $state = $this->requireState($ctx);

        if ($state['dates'] === []) {
            $ctx->answer('Выберите хотя бы одну дату.', true);

            return;
        }

        $employee = $this->activeEmployee($state['employee_id']);
        $existing = Duty::with('employee')->whereIn('date', $state['dates'])->get()->keyBy(fn (Duty $d) => $d->dateKey());

        $lines = [];
        foreach ($state['dates'] as $date) {
            $line = '• '.RuDate::full(RuDate::parse($date));
            $duty = $existing->get($date);
            if ($duty && $duty->employee_id !== $employee->id) {
                $line .= ' — сейчас: '.$duty->employee->displayName().' (будет заменён)';
            } elseif ($duty) {
                $line .= ' — уже назначен';
            }
            $lines[] = $line;
        }

        $ctx->reply(
            "📝 <b>Подтвердите назначение</b>\nСотрудник: ".$employee->displayName()."\n\n".implode("\n", $lines),
            Keyboard::inline([
                [Keyboard::button('✅ Подтвердить', 'as:ok')],
                [Keyboard::back('as:cal:'.substr($state['dates'][0], 0, 7)), Keyboard::cancel()],
            ]),
        );
    }

    private function confirm(Context $ctx): void
    {
        $state = $this->requireState($ctx);
        $employee = $this->activeEmployee($state['employee_id']);

        $result = $this->duties->assign($ctx->employee, $employee, $state['dates']);
        $this->state->forget($ctx->employee->id, self::FLOW);

        $text = '✅ <b>Назначение выполнено</b>'."\nСотрудник: ".$employee->displayName()."\n";
        $text .= $result['assigned'] === []
            ? 'Изменений нет: сотрудник уже назначен на выбранные даты.'
            : 'Даты: '.implode(', ', array_map(fn ($d) => RuDate::short(RuDate::parse($d)), $result['assigned']));

        foreach ($result['replaced'] as $date => $previous) {
            $text .= "\n🔁 ".RuDate::short(RuDate::parse($date)).': заменён '.$previous->displayName();
        }

        $text .= "\n\nСотрудники получат уведомления.";

        $ctx->reply($text, Keyboard::inline([[Keyboard::button('➕ Назначить ещё', 'as:new'), Keyboard::button('⬅️ В меню', 'as:menu')]]));
    }

    // --- Изменение и отмена ------------------------------------------------

    private function editCalendar(Context $ctx, CarbonImmutable $month): void
    {
        $today = RuDate::today();
        $duties = $this->dutiesInMonth($month);

        $rows = Calendar::rows($month, function (CarbonImmutable $day) use ($today, $duties) {
            $key = $day->toDateString();

            if ($day->lt($today)) {
                return Keyboard::noop('·');
            }

            return isset($duties[$key])
                ? Keyboard::button($day->day.'•', 'as:e:'.$key)
                : Keyboard::noop((string) $day->day);
        }, 'as:edit:');

        $rows[] = [Keyboard::back('as:menu'), Keyboard::cancel()];

        $lines = [];
        foreach ($duties as $key => $duty) {
            if ($key >= $today->toDateString()) {
                $lines[] = RuDate::short($duty->day()).' — '.$duty->employee->displayName();
            }
        }

        $ctx->reply(
            "🗂 <b>Изменение дежурств</b>\nВыберите день, отмеченный •, чтобы заменить сотрудника или отменить дежурство.\n\n"
            .($lines ? implode("\n", $lines) : 'В этом месяце нет предстоящих дежурств.'),
            Keyboard::inline($rows),
        );
    }

    private function editDay(Context $ctx, string $date): void
    {
        $duty = $this->existingDuty($date);

        $ctx->reply(
            '📅 <b>'.RuDate::full($duty->day())."</b>\nДежурный: ".$duty->employee->displayName(),
            Keyboard::inline([
                [Keyboard::button('🔁 Заменить сотрудника', 'as:rep:'.$date)],
                [Keyboard::button('🗑 Отменить дежурство', 'as:del:'.$date)],
                [Keyboard::back('as:edit:'.substr($date, 0, 7)), Keyboard::cancel()],
            ]),
        );
    }

    private function chooseReplacement(Context $ctx, string $date): void
    {
        $duty = $this->existingDuty($date);

        $ctx->reply(
            '🔁 Замена дежурного на <b>'.RuDate::full($duty->day())."</b>\nСейчас: ".$duty->employee->displayName()."\nВыберите нового сотрудника:",
            Keyboard::inline([
                ...$this->employeeButtons("as:rp:{$date}:", $duty->employee_id),
                [Keyboard::back('as:e:'.$date), Keyboard::cancel()],
            ]),
        );
    }

    private function confirmReplacement(Context $ctx, string $date, int $employeeId): void
    {
        $duty = $this->existingDuty($date);
        $employee = $this->activeEmployee($employeeId);

        $ctx->reply(
            '🔁 Заменить дежурного на <b>'.RuDate::full($duty->day())."</b>?\n"
            .$duty->employee->displayName().' → '.$employee->displayName(),
            Keyboard::inline([
                [Keyboard::button('✅ Подтвердить', "as:rpok:{$date}:{$employee->id}")],
                [Keyboard::back('as:rep:'.$date), Keyboard::cancel()],
            ]),
        );
    }

    private function replace(Context $ctx, string $date, int $employeeId): void
    {
        $employee = $this->activeEmployee($employeeId);
        $this->duties->assign($ctx->employee, $employee, [$date]);

        $ctx->reply(
            '✅ Дежурный на <b>'.RuDate::full(RuDate::parse($date)).'</b> изменён: '.$employee->displayName().'.',
            Keyboard::inline([[Keyboard::button('⬅️ К графику', 'as:edit:'.substr($date, 0, 7))]]),
        );
    }

    private function confirmCancel(Context $ctx, string $date): void
    {
        $duty = $this->existingDuty($date);

        $ctx->reply(
            '🗑 Отменить дежурство <b>'.RuDate::full($duty->day()).'</b> ('.$duty->employee->displayName().')?',
            Keyboard::inline([
                [Keyboard::button('✅ Да, отменить', 'as:delok:'.$date)],
                [Keyboard::back('as:e:'.$date), Keyboard::cancel()],
            ]),
        );
    }

    private function cancel(Context $ctx, string $date): void
    {
        $this->duties->cancel($ctx->employee, $date);

        $ctx->reply(
            '🗑 Дежурство на <b>'.RuDate::full(RuDate::parse($date)).'</b> отменено. Сотрудник получит уведомление.',
            Keyboard::inline([[Keyboard::button('⬅️ К графику', 'as:edit:'.substr($date, 0, 7))]]),
        );
    }

    // --- Вспомогательное ---------------------------------------------------

    private function authorize(Context $ctx): void
    {
        if (! $ctx->employee->isAdmin()) {
            throw new DutyException('Недостаточно прав: назначать дежурства может только администратор.');
        }
    }

    private function requireState(Context $ctx): array
    {
        $state = $this->state->get($ctx->employee->id, self::FLOW);

        if (! $state) {
            throw new DutyException('Сессия устарела. Начните назначение заново.');
        }

        return $state;
    }

    private function activeEmployee(int $id): Employee
    {
        return Employee::active()->find($id) ?? throw new DutyException('Сотрудник не найден или неактивен.');
    }

    private function existingDuty(string $date): Duty
    {
        $duty = Duty::with('employee')->where('date', $date)->first();

        if (! $duty) {
            throw new DutyException('На эту дату дежурство не назначено.');
        }

        return $duty;
    }

    private function date(string $value): string
    {
        if (! RuDate::isValid($value)) {
            throw new DutyException('Некорректная дата.');
        }

        return $value;
    }

    /** @return array<string, Duty> */
    private function dutiesInMonth(CarbonImmutable $month): array
    {
        return Duty::with('employee')
            ->whereBetween('date', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->orderBy('date')
            ->get()
            ->keyBy(fn (Duty $d) => $d->dateKey())
            ->all();
    }

    private function employeeButtons(string $prefix, ?int $exceptId = null): array
    {
        $employees = Employee::active()
            ->when($exceptId, fn ($q) => $q->whereKeyNot($exceptId))
            ->orderBy('name')
            ->get();

        if ($employees->isEmpty()) {
            throw new DutyException('Нет доступных сотрудников. Добавьте их командой employee:add.');
        }

        return $employees
            ->map(fn (Employee $e) => Keyboard::button($e->name, $prefix.$e->id))
            ->chunk(2)
            ->map(fn ($chunk) => $chunk->values()->all())
            ->values()
            ->all();
    }
}
