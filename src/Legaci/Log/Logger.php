<?php

namespace Legaci\Log;

use DateTimeImmutable;
use DateTimeInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;
use Stringable;
use Throwable;

/**
 * A PSR-3 logger that appends one entry per line to a file or stream, set
 * in config/logging.php. Type-hint Psr\Log\LoggerInterface to use it:
 *
 *     $logger->warning('Payment {id} was declined.', ['id' => $payment->id]);
 *
 * "line" entries are for people: [2026-12-19T10:30:00+00:00] ERROR: message {"context"}.
 * "json" entries are one JSON object per line, for log collectors. An
 * exception in the context under "exception" is logged with its class,
 * message, location, and trace. Entries below the configured level are
 * dropped, and a log that can't be written never breaks the request.
 */
final class Logger extends AbstractLogger
{
    private const LEVELS = [
        LogLevel::DEBUG => 0, LogLevel::INFO => 1, LogLevel::NOTICE => 2, LogLevel::WARNING => 3,
        LogLevel::ERROR => 4, LogLevel::CRITICAL => 5, LogLevel::ALERT => 6, LogLevel::EMERGENCY => 7,
    ];

    /**
     * @param  string  $path  A file, or a stream such as "php://stderr"
     * @param  string  $format  "line" or "json"
     */
    public function __construct(
        private string $path,
        private string $format = 'line',
        private string $level = LogLevel::DEBUG,
    ) {
        if (! isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException("Unknown log level [$level].");
        }

        if (! in_array($format, ['line', 'json'], true)) {
            throw new InvalidArgumentException("Unknown log format [$format]; use \"line\" or \"json\".");
        }
    }

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $level = (string) $level;

        if (! isset(self::LEVELS[$level])) {
            throw new InvalidArgumentException("Unknown log level [$level].");
        }

        if (self::LEVELS[$level] < self::LEVELS[$this->level]) {
            return;
        }

        $message = $this->interpolate((string) $message, $context);
        $context = array_map($this->normalize(...), $context);
        $time = (new DateTimeImmutable())->format(DateTimeInterface::RFC3339_EXTENDED);

        $entry = $this->format === 'json'
            ? json_encode(['time' => $time, 'level' => $level, 'message' => $message] + ($context === [] ? [] : ['context' => $context]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            : "[$time] ".strtoupper($level).": $message".($context === [] ? '' : ' '.json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));

        $this->write($entry."\n");
    }

    /**
     * Replace {key} placeholders with context values that read as text.
     */
    private function interpolate(string $message, array $context): string
    {
        if (! str_contains($message, '{')) {
            return $message;
        }

        $replacements = [];

        foreach ($context as $key => $value) {
            if (is_scalar($value) || $value === null || $value instanceof Stringable) {
                $replacements['{'.$key.'}'] = $value === null ? 'null' : (is_bool($value) ? var_export($value, true) : (string) $value);
            }
        }

        return strtr($message, $replacements);
    }

    private function normalize(mixed $value): mixed
    {
        return match (true) {
            $value instanceof Throwable => [
                'class' => $value::class,
                'message' => $value->getMessage(),
                'at' => $value->getFile().':'.$value->getLine(),
                'trace' => array_map(fn (array $frame) => ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0), $value->getTrace()),
            ],
            $value instanceof DateTimeInterface => $value->format(DateTimeInterface::RFC3339_EXTENDED),
            $value instanceof Stringable => (string) $value,
            is_object($value) => $value::class,
            is_array($value) => array_map($this->normalize(...), $value),
            default => $value,
        };
    }

    private function write(string $entry): void
    {
        $file = ! str_contains($this->path, '://');

        if ($file && ! is_dir($directory = dirname($this->path))) {
            @mkdir($directory, 0755, true);
        }

        // A lock keeps concurrent workers' lines whole; failures go to PHP's own error log.
        if (@file_put_contents($this->path, $entry, $file ? FILE_APPEND | LOCK_EX : FILE_APPEND) === false) {
            error_log('Legaci could not write to its log ['.$this->path.']: '.rtrim($entry));
        }
    }
}
