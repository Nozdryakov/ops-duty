<?php

namespace App\Telegram;

use RuntimeException;

class TelegramApiException extends RuntimeException
{
    /** Пользователь заблокировал бота или ещё не запускал его. */
    public function isRecipientUnavailable(): bool
    {
        return $this->getCode() === 403
            || ($this->getCode() === 400 && str_contains(strtolower($this->getMessage()), 'chat not found'));
    }

    public function isMessageNotModified(): bool
    {
        return $this->getCode() === 400 && str_contains($this->getMessage(), 'message is not modified');
    }
}
