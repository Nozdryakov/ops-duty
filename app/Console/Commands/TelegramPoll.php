<?php

namespace App\Console\Commands;

use App\Telegram\TelegramApi;
use App\Telegram\TelegramApiException;
use App\Telegram\UpdateHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Получение обновлений Telegram через Long Polling.
 */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll {--once : Обработать одну пачку обновлений и выйти}';

    protected $description = 'Запустить Telegram-бота в режиме Long Polling';

    private bool $shouldStop = false;

    public function handle(TelegramApi $api, UpdateHandler $handler): int
    {
        if ((string) config('duty.telegram.token') === '') {
            $this->error('TELEGRAM_BOT_TOKEN не задан. Укажите токен в .env и перезапустите бота.');
            sleep(30); // не даём контейнеру перезапускаться слишком часто

            return self::FAILURE;
        }

        $this->trap([SIGTERM, SIGINT], fn () => $this->shouldStop = true);

        try {
            // Long Polling не работает при установленном webhook.
            $api->call('deleteWebhook');
            $api->call('setMyCommands', ['commands' => [['command' => 'start', 'description' => 'Главное меню']]]);
            $me = $api->call('getMe');
            $this->info('Бот @'.($me['username'] ?? '?').' запущен (Long Polling).');
        } catch (TelegramApiException $e) {
            $this->error('Не удалось подключиться к Telegram: '.$e->getMessage());
            sleep($e->getCode() === 401 ? 60 : 10);

            return self::FAILURE;
        }

        // Offset привязан к токену: при смене бота старое значение не применяется.
        $offsetKey = 'telegram:polling:offset:'.sha1((string) config('duty.telegram.token'));
        $offset = (int) Cache::get($offsetKey, 0);
        $timeout = (int) config('duty.telegram.polling_timeout');

        while (! $this->shouldStop) {
            try {
                $updates = $api->getUpdates($offset, $this->option('once') ? 0 : $timeout);
            } catch (TelegramApiException $e) {
                Log::warning('Telegram getUpdates: '.$e->getMessage());
                $this->warn('getUpdates: '.$e->getMessage());
                sleep(5);

                continue;
            }

            foreach ($updates as $update) {
                $offset = (int) $update['update_id'] + 1;

                try {
                    $handler->handle($update);
                } catch (Throwable $e) {
                    // Ошибка одного обновления не должна останавливать бота.
                    Log::error('Ошибка обработки обновления Telegram', ['update' => $update, 'exception' => $e]);
                    $this->error($e->getMessage());
                }

                Cache::forever($offsetKey, $offset);
            }

            if ($this->option('once')) {
                break;
            }
        }

        $this->info('Бот остановлен.');

        return self::SUCCESS;
    }
}
