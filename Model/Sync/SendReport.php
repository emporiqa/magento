<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

/**
 * Result of EventSender::send() for a list of events.
 */
class SendReport
{
    /** Every event was accepted, except the ones listed in getRejected(). */
    public const DELIVERED = 'delivered';

    /** Emporiqa kept asking us to back off until the time budget ran out. */
    public const THROTTLED = 'throttled';

    /** Server/network errors persisted through the in-process retries. */
    public const FAILED = 'failed';

    /** A permanent error (bad credentials, store not found, ...): stop sending. */
    public const FATAL = 'fatal';

    private string $outcome = self::DELIVERED;
    private int $sent = 0;
    private ?string $error = null;
    private ?int $retryAfter = null;

    /** @var array<string, string> identification_number => reason */
    private array $rejected = [];

    public function getOutcome(): string
    {
        return $this->outcome;
    }

    public function isDelivered(): bool
    {
        return $this->outcome === self::DELIVERED;
    }

    public function setOutcome(string $outcome, ?string $error = null): void
    {
        $this->outcome = $outcome;
        if ($error !== null) {
            $this->error = $error;
        }
    }

    public function addSent(int $count): void
    {
        $this->sent += $count;
    }

    public function getSent(): int
    {
        return $this->sent;
    }

    public function reject(string $identificationNumber, string $reason): void
    {
        $this->rejected[$identificationNumber] = $reason;
    }

    /**
     * @return array<string, string> identification_number => reason
     */
    public function getRejected(): array
    {
        return $this->rejected;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setRetryAfter(?int $seconds): void
    {
        $this->retryAfter = $seconds;
    }

    /**
     * Seconds Emporiqa asked us to wait, when the outcome is THROTTLED.
     */
    public function getRetryAfter(): ?int
    {
        return $this->retryAfter;
    }
}
