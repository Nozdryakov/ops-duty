<?php

namespace App\Telegram;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Минимальный клиент Telegram Bot API.
 */
class TelegramApi
{
    public function call(string $method, array $params = [], int $timeout = 15): mixed
    {
        $token = (string) config('duty.telegram.token');

        if ($token === '') {
            throw new TelegramApiException('TELEGRAM_BOT_TOKEN не задан в .env', 0);
        }

        $url = rtrim((string) config('duty.telegram.api_url'), '/')."/bot{$token}/{$method}";

        try {
            $response = Http::timeout($timeout)->asJson()->post($url, $params);
        } catch (ConnectionException $e) {
            throw new TelegramApiException('Ошибка соединения с Telegram: '.$e->getMessage(), 0, $e);
        }

        $data = $response->json();

        if (! is_array($data) || ! ($data['ok'] ?? false)) {
            throw new TelegramApiException(
                (string) ($data['description'] ?? 'HTTP '.$response->status()),
                (int) ($data['error_code'] ?? $response->status()),
            );
        }

        return $data['result'] ?? null;
    }

    public function getUpdates(int $offset, int $timeout): array
    {
        return $this->call('getUpdates', [
            'offset' => $offset,
            'timeout' => $timeout,
            'allowed_updates' => ['message', 'callback_query'],
        ], $timeout + 10) ?? [];
    }

    public function sendMessage(int $chatId, string $text, ?array $replyMarkup = null): mixed
    {
        return $this->call('sendMessage', array_filter([
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $replyMarkup,
        ], fn ($v) => $v !== null));
    }

    public function editMessageText(int $chatId, int $messageId, string $text, ?array $inlineMarkup = null): mixed
    {
        return $this->call('editMessageText', array_filter([
            'chat_id' => $chatId,
            'message_id' => $messageId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
            'reply_markup' => $inlineMarkup,
        ], fn ($v) => $v !== null));
    }

    public function answerCallbackQuery(string $callbackId, ?string $text = null, bool $alert = false): mixed
    {
        return $this->call('answerCallbackQuery', array_filter([
            'callback_query_id' => $callbackId,
            'text' => $text,
            'show_alert' => $alert ?: null,
        ], fn ($v) => $v !== null));
    }
}
