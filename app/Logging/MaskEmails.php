<?php

namespace App\Logging;

use Illuminate\Log\Logger as IlluminateLogger;
use Monolog\Logger;
use Monolog\LogRecord;

/**
 * Processore Monolog che maschera gli indirizzi email nei log
 * ("mario@example.it" -> "m***@example.it"). Usato anche come "tap" del canale stack.
 */
class MaskEmails
{
    private const PATTERN = '/([A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]*@([A-Za-z0-9.\-]+\.[A-Za-z]{2,})/';

    public function __invoke(LogRecord|Logger|IlluminateLogger $subject): LogRecord|null
    {
        if ($subject instanceof LogRecord) {
            return $subject->with(
                message: $this->mask($subject->message),
                context: $this->maskArray($subject->context),
                extra: $this->maskArray($subject->extra),
            );
        }

        $monolog = $subject instanceof IlluminateLogger ? $subject->getLogger() : $subject;
        $monolog->pushProcessor($this);

        return null;
    }

    private function mask(string $text): string
    {
        return preg_replace(self::PATTERN, '$1***@$2', $text) ?? $text;
    }

    private function maskArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = $this->mask($value);
            } elseif (is_array($value)) {
                $data[$key] = $this->maskArray($value);
            } elseif ($value instanceof \Throwable) {
                // Stringa mascherata (messaggio, trace ed eccezioni precedenti):
                // il formatter di Monolog non puo piu stampare email in chiaro.
                $data[$key] = $this->mask((string) $value);
            } elseif ($value instanceof \Stringable) {
                $data[$key] = $this->mask((string) $value);
            }
        }

        return $data;
    }
}
