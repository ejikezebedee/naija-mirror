<?php

namespace App\Logging;

use Illuminate\Log\Logger;
use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\Logger as Monolog;
use Monolog\LogRecord;

/**
 * Takes email addresses out of everything a log channel writes. The errors of a mail server and of the database repeat
 * them, also in the errors behind an error, so the finished text is cleaned and not each place that reports something.
 */
final class WithoutAddresses
{
    public function __invoke(Logger $logger): void
    {
        $inner = $logger->getLogger();
        foreach ($inner instanceof Monolog ? $inner->getHandlers() : [] as $handler) {
            if ($handler instanceof FormattableHandlerInterface) {
                $handler->setFormatter($this->clean($handler->getFormatter()));
            }
        }
    }

    public static function text(string $text): string
    {
        // The @ as programs write it: in a link, in JSON, in a page, in an email.
        $at = '(?:@|%(?:25)*40|\\\\+u0040|&#(?:64|x40);|&commat;|=40)';
        $name = '(?:(?:(?!'.$at.')(?:[A-Za-z0-9.!#$&*+\/=?^_`{|}~\'\x80-\xff-]|%[0-9A-Fa-f]{2})){1,64}+|\\\\*"[^"\r\n]{1,64}+")';

        // Never the text itself when the search fails.
        return preg_replace('/'.$name.$at.'(?:[A-Za-z0-9\x80-\xff-]{1,63}+\.)+[A-Za-z\x80-\xff][A-Za-z0-9\x80-\xff-]{1,62}/', '[address]', $text) ?? "[left out: this entry could not be cleaned]\n";
    }

    private function clean(FormatterInterface $formatter): FormatterInterface
    {
        return new class($formatter) implements FormatterInterface
        {
            public function __construct(private readonly FormatterInterface $formatter) {}

            public function format(LogRecord $record): mixed
            {
                $text = $this->formatter->format($record);

                return is_string($text) ? WithoutAddresses::text($text) : $text;
            }

            /** @param  array<LogRecord>  $records */
            public function formatBatch(array $records): mixed
            {
                $text = $this->formatter->formatBatch($records);

                return is_string($text) ? WithoutAddresses::text($text) : $text;
            }
        };
    }
}
