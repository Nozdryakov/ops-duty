<?php

namespace App\Telegram;

use App\Exceptions\DutyException;
use App\Models\Employee;
use App\Telegram\Handlers\AcceptHandler;
use App\Telegram\Handlers\AssignHandler;
use App\Telegram\Handlers\ScheduleHandler;
use App\Telegram\Handlers\TransferHandler;
use App\Telegram\Handlers\WhoIsOnDutyHandler;

/**
 * Точка входа для всех обновлений Telegram: авторизация и маршрутизация.
 */
class UpdateHandler
{
    public function __construct(
        private TelegramApi $api,
        private StateStore $state,
        private WhoIsOnDutyHandler $who,
        private ScheduleHandler $schedule,
        private AssignHandler $assign,
        private TransferHandler $transfer,
        private AcceptHandler $accept,
    ) {}

    public function handle(array $update): void
    {
        if (isset($update['callback_query'])) {
            $this->handleCallback($update['callback_query']);
        } elseif (isset($update['message'])) {
            $this->handleMessage($update['message']);
        }
    }

    private function handleMessage(array $message): void
    {
        if (($message['chat']['type'] ?? null) !== 'private' || ! isset($message['from']['id'])) {
            return;
        }

        $chatId = (int) $message['chat']['id'];
        $employee = $this->authenticate($message['from']);

        if (! $employee) {
            $this->api->sendMessage($chatId, $this->accessDeniedText((int) $message['from']['id']), ['remove_keyboard' => true]);

            return;
        }

        $ctx = new Context($this->api, $employee, $chatId);
        $text = trim((string) ($message['text'] ?? ''));

        try {
            match (true) {
                in_array(strtok($text, ' @'), ['/start', '/menu'], true) => $this->welcome($ctx),
                $text === Keyboard::WHO => $this->who->show($ctx),
                $text === Keyboard::SCHEDULE => $this->schedule->show($ctx),
                $text === Keyboard::ASSIGN => $this->assign->entry($ctx),
                $text === Keyboard::TRANSFER => $this->transfer->entry($ctx),
                $text === Keyboard::ACCEPT => $this->accept->entry($ctx),
                default => $ctx->send('Пожалуйста, воспользуйтесь кнопками меню 👇', Keyboard::mainMenu($employee)),
            };
        } catch (DutyException $e) {
            $ctx->send('⚠️ '.e($e->getMessage()));
        }
    }

    private function handleCallback(array $query): void
    {
        $callbackId = (string) $query['id'];
        $data = (string) ($query['data'] ?? '');
        $chatId = (int) ($query['message']['chat']['id'] ?? $query['from']['id']);
        $messageId = isset($query['message']['message_id']) ? (int) $query['message']['message_id'] : null;

        $employee = $this->authenticate($query['from']);

        if (! $employee) {
            $this->api->answerCallbackQuery($callbackId, '⛔ Доступ запрещён.', true);

            return;
        }

        $ctx = new Context($this->api, $employee, $chatId, $messageId, $callbackId);
        $parts = explode(':', $data);
        $prefix = array_shift($parts);

        try {
            match ($prefix) {
                'noop' => null,
                'x' => $this->cancel($ctx),
                'sch' => $this->schedule->callback($ctx, $parts),
                'as' => $this->assign->callback($ctx, $parts),
                'tr' => $this->transfer->callback($ctx, $parts),
                'tf' => $this->accept->callback($ctx, $parts),
                default => $ctx->answer('Кнопка устарела. Откройте меню заново.'),
            };
        } catch (DutyException $e) {
            $ctx->answer($e->getMessage(), true);
        } finally {
            $ctx->answer();
        }
    }

    private function authenticate(array $from): ?Employee
    {
        $employee = Employee::active()->where('telegram_id', (int) $from['id'])->first();

        if ($employee) {
            if (isset($from['username'])) {
                $employee->username = $from['username'];
            }

            // Временное имя заменяется именем из профиля Telegram.
            $telegramName = trim(($from['first_name'] ?? '').' '.($from['last_name'] ?? ''));
            if ($employee->hasPlaceholderName() && $telegramName !== '') {
                $employee->name = $telegramName;
            }

            $employee->save();
        }

        return $employee;
    }

    private function welcome(Context $ctx): void
    {
        $this->state->forget($ctx->employee->id, 'assign');

        $ctx->send(
            '👋 Здравствуйте, '.e($ctx->employee->name)."!\n"
            .'Вы вошли как <b>'.$ctx->employee->role->label()."</b>.\n\n"
            .'OpsDuty поможет узнать, кто дежурит, посмотреть график, передать или принять дежурство. Выберите действие в меню 👇',
            Keyboard::mainMenu($ctx->employee),
        );
    }

    private function cancel(Context $ctx): void
    {
        $this->state->forget($ctx->employee->id, 'assign');
        $ctx->reply('✖️ Действие отменено.');
    }

    private function accessDeniedText(int $telegramId): string
    {
        return "⛔ <b>Доступ запрещён</b>\n"
            ."Бот доступен только сотрудникам, добавленным администратором.\n\n"
            ."Ваш Telegram ID: <code>{$telegramId}</code>\n"
            .'Передайте его администратору для получения доступа.';
    }
}
