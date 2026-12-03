<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Ошибка бизнес-логики дежурств. Сообщение показывается пользователю.
 */
class DutyException extends RuntimeException {}
