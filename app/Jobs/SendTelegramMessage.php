<?php

namespace App\Jobs;

use App\Telegram\TelegramApi;
use App\Telegram\TelegramApiException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SendTelegramMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public array $backoff = [5, 30];

    public function __construct(
        public int $chatId,
        public string $text,
        public ?array $replyMarkup = null,
    ) {}

    public function handle(TelegramApi $api): void
    {
        try {
            $api->sendMessage($this->chatId, $this->text, $this->replyMarkup);
        } catch (TelegramApiException $e) {
            if ($e->isRecipientUnavailable()) {
                // Пользователь не запускал бота или заблокировал его — повтор не поможет.
                Log::warning('Telegram: получатель недоступен', ['chat_id' => $this->chatId, 'error' => $e->getMessage()]);

                return;
            }

            throw $e;
        }
    }
}
