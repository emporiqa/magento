<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

/**
 * Outcome of a single webhook HTTP request, classified by what the sender
 * should do next.
 */
class DeliveryResult
{
    /** 2xx: every event in the request was accepted. */
    public const OK = 'ok';

    /** 429, or 503 with Retry-After: Emporiqa asked us to back off and retry later. */
    public const THROTTLED = 'throttled';

    /** Other 5xx, timeouts and network errors: worth a bounded number of retries. */
    public const TRANSIENT = 'transient';

    /** 413: the request body is over Emporiqa's size cap. */
    public const TOO_LARGE = 'too_large';

    /** 400, or a payload that can't be JSON-encoded: something in the batch is invalid. */
    public const INVALID = 'invalid';

    /** 401 / 403 / 404 / 409 / other 4xx, or missing credentials: retrying won't help. */
    public const FATAL = 'fatal';

    /**
     * @param array<int, string> $invalidEvents Event index within the request => reason,
     *                                          when Emporiqa reported which events failed validation
     */
    public function __construct(
        private string $outcome,
        private int $statusCode = 0,
        private ?int $retryAfter = null,
        private ?string $error = null,
        private array $invalidEvents = [],
    ) {}

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function isOk(): bool
    {
        return $this->outcome === self::OK;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * @return array<int, string>
     */
    public function getInvalidEvents(): array
    {
        return $this->invalidEvents;
    }
}
