<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Support\LogRedaction;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * Raised when the Connectix seller API is unreachable or returns an error.
 */
class ConnectixApiException extends Exception
{
    public function __construct(
        string $message,
        private readonly ?string $endpoint = null,
        private readonly ?int $statusCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromResponse(string $endpoint, int $status, string $body): self
    {
        // The body is whatever the panel saw fit to answer with; it is masked
        // so a payload carrying credentials cannot reach the log file.
        return new self(
            sprintf('Connectix API [%s] returned HTTP %d: %s', $endpoint, $status, LogRedaction::mask(self::summarise($body))),
            $endpoint,
            $status,
        );
    }

    public static function transport(string $endpoint, string $reason, ?Throwable $previous = null): self
    {
        return new self(
            sprintf('Connectix API [%s] could not be reached: %s', $endpoint, LogRedaction::mask($reason)),
            $endpoint,
            null,
            $previous,
        );
    }

    public function endpoint(): ?string
    {
        return $this->endpoint;
    }

    public function statusCode(): ?int
    {
        return $this->statusCode;
    }

    /**
     * Whether cURL proves the request never reached the remote application.
     *
     * This is intentionally conservative: DNS/connect/TLS failures and a
     * connect timeout are safe to fail over; a generic operation/read timeout
     * may have happened after the remote write was committed.
     */
    public function isProvenNotSent(): bool
    {
        $previous = $this->getPrevious();

        if (! $previous instanceof ConnectionException) {
            return false;
        }

        $message = $previous->getMessage();

        return preg_match('/cURL error (?:6|7|35|51|58|59|60|77):/i', $message) === 1
            || preg_match('/cURL error 28: Connection timed out\b/i', $message) === 1;
    }

    /**
     * Keep the response body short so an unexpectedly large payload cannot
     * flood the log file.
     */
    private static function summarise(string $body): string
    {
        $body = trim($body);

        return mb_strlen($body) > 300 ? mb_substr($body, 0, 300).'…' : $body;
    }
}
