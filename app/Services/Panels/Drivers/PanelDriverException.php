<?php

declare(strict_types=1);

namespace App\Services\Panels\Drivers;

use RuntimeException;

/**
 * A panel API failure with enough transport context for safe recovery.
 *
 * Ordinary 4xx responses are definite rejections. A connection failure,
 * HTTP 408 or 5xx from a mutating request is ambiguous: the panel may have
 * committed the operation before the response was lost.
 */
class PanelDriverException extends RuntimeException
{
    public function __construct(
        string $message,
        int $statusCode = 0,
        public readonly bool $ambiguous = false,
        public readonly ?string $responseBody = null,
    ) {
        parent::__construct($message, $statusCode);
    }

    public static function fromResponse(string $panel, string $method, int $status, string $body): self
    {
        $mutating = in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        // A redirect response can be emitted after the server has already
        // applied a mutation. Redirects are disabled by every driver, so the
        // caller must freeze the operation for review instead of replaying it.
        $ambiguous = $mutating && (
            $status === 0
            || $status === 408
            || ($status >= 300 && $status < 400)
            || $status >= 500
        );
        $detail = trim(strip_tags($body));
        $detail = $detail === '' ? 'بدون جزئیات' : mb_substr($detail, 0, 240);

        return new self(
            "درخواست {$method} به {$panel} ناموفق بود (HTTP {$status}): {$detail}",
            $status,
            $ambiguous,
            $body,
        );
    }
}
