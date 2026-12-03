<?php

namespace App\Telegram;

use App\Models\Employee;

/**
 * Контекст обработки одного входящего обновления.
 * reply() редактирует сообщение с кнопками при callback-запросе
 * и отправляет новое сообщение при текстовой команде.
 */
class Context
{
    private bool $answered = false;

    public function __construct(
        public readonly TelegramApi $api,
        public readonly Employee $employee,
        public readonly int $chatId,
        public readonly ?int $messageId = null,
        public readonly ?string $callbackId = null,
    ) {}

    public function isCallback(): bool
    {
        return $this->callbackId !== null;
    }

    public function reply(string $text, ?array $inlineMarkup = null): void
    {
        if ($this->isCallback() && $this->messageId) {
            try {
                $this->api->editMessageText($this->chatId, $this->messageId, $text, $inlineMarkup);

                return;
            } catch (TelegramApiException $e) {
                if ($e->isMessageNotModified()) {
                    return;
                }
                // Сообщение нельзя отредактировать — отправим новое.
            }
        }

        $this->send($text, $inlineMarkup);
    }

    public function send(string $text, ?array $markup = null): void
    {
        $this->api->sendMessage($this->chatId, $text, $markup);
    }

    public function answer(?string $text = null, bool $alert = false): void
    {
        if (! $this->isCallback() || $this->answered) {
            return;
        }

        $this->answered = true;

        try {
            $this->api->answerCallbackQuery($this->callbackId, $text, $alert);
        } catch (TelegramApiException) {
            // Устаревший callback — не критично.
        }
    }
}
