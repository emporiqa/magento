<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

/**
 * A queue message for the product/page sync topics. It carries IDs only:
 * the consumer loads and formats the items when it processes the message,
 * so a retried message always sends current data.
 *
 * Serialized as one pipe-separated line:
 *
 *   v1|<kind>|<entity>|<session>|<number>|<attempt>|<since>|<flag>|<ids>
 *
 * - kind:    chunk (part of a full sync), finish (closes a full sync) or live (a change)
 * - entity:  products or pages
 * - session: the full sync session ID, "-" for live messages
 * - number:  chunk number (chunk), expected chunk count (finish), 0 (live)
 * - attempt: how many times this work was re-queued after a failure
 * - since:   Unix time of the first of those failures, 0 when it hasn't failed
 * - flag:    finish: the run's nonce; live: "c" for newly created items, "m" for variations
 *            taken off a configurable product or added to one; otherwise "-"
 * - ids:     comma-separated entity IDs
 *
 * The fixed field order lets RunTracker find a session's messages with a
 * prefix LIKE on queue_message.body. Every character used here is safe inside
 * the JSON string Magento stores, so the stored body is `"v1|..."` verbatim.
 */
class SyncMessage
{
    public const KIND_CHUNK = 'chunk';
    public const KIND_FINISH = 'finish';
    public const KIND_LIVE = 'live';

    public const ENTITY_PRODUCTS = 'products';
    public const ENTITY_PAGES = 'pages';

    public const VERSION = 'v1';
    private const EMPTY_FIELD = '-';
    private const CREATED_FLAG = 'c';
    private const MOVED_VARIATION_FLAG = 'm';

    /**
     * @param int[] $ids
     */
    public function __construct(
        private string $kind,
        private string $entity,
        private ?string $session,
        private int $number,
        private int $attempt,
        private ?string $flag,
        private array $ids,
        private int $since = 0,
    ) {}

    /**
     * @param int[] $ids
     */
    public static function chunk(string $entity, string $session, int $number, array $ids): self
    {
        return new self(self::KIND_CHUNK, $entity, $session, $number, 0, null, $ids);
    }

    public static function finish(string $entity, string $session, int $chunkCount, string $nonce): self
    {
        return new self(self::KIND_FINISH, $entity, $session, $chunkCount, 0, $nonce, []);
    }

    /**
     * @param int[] $ids
     */
    public static function live(
        string $entity,
        array $ids,
        bool $created = false,
        bool $movedVariations = false
    ): self {
        $flag = $created ? self::CREATED_FLAG : ($movedVariations ? self::MOVED_VARIATION_FLAG : null);

        return new self(self::KIND_LIVE, $entity, null, 0, 0, $flag, $ids);
    }

    /**
     * @throws \InvalidArgumentException When the string is not a valid sync message
     */
    public static function fromString(string $message): self
    {
        $parts = explode('|', trim($message));
        if (count($parts) !== 9 || $parts[0] !== self::VERSION) {
            throw new \InvalidArgumentException('Not an Emporiqa sync message.');
        }

        [, $kind, $entity, $session, $number, $attempt, $since, $flag, $ids] = $parts;

        if (!in_array($kind, [self::KIND_CHUNK, self::KIND_FINISH, self::KIND_LIVE], true)
            || !in_array($entity, [self::ENTITY_PRODUCTS, self::ENTITY_PAGES], true)
            || !ctype_digit($number)
            || !ctype_digit($attempt)
            || !ctype_digit($since)
        ) {
            throw new \InvalidArgumentException('Malformed Emporiqa sync message.');
        }

        $idList = [];
        if ($ids !== '') {
            foreach (explode(',', $ids) as $id) {
                if (ctype_digit($id) && (int) $id > 0) {
                    $idList[] = (int) $id;
                }
            }
        }

        return new self(
            $kind,
            $entity,
            $session === self::EMPTY_FIELD ? null : $session,
            (int) $number,
            (int) $attempt,
            $flag === self::EMPTY_FIELD ? null : $flag,
            $idList,
            (int) $since,
        );
    }

    public function toString(): string
    {
        return implode('|', [
            self::VERSION,
            $this->kind,
            $this->entity,
            $this->session ?? self::EMPTY_FIELD,
            (string) $this->number,
            (string) $this->attempt,
            (string) $this->since,
            $this->flag ?? self::EMPTY_FIELD,
            implode(',', array_map('intval', $this->ids)),
        ]);
    }

    /**
     * The start of every serialized message of this kind for a session,
     * up to and including the separator after the session ID.
     */
    public static function sessionPrefix(string $kind, string $entity, string $session): string
    {
        return implode('|', [self::VERSION, $kind, $entity, $session]) . '|';
    }

    /**
     * The same work, re-queued after a failure at $now.
     */
    public function withNextAttempt(int $now): self
    {
        return new self(
            $this->kind,
            $this->entity,
            $this->session,
            $this->number,
            $this->attempt + 1,
            $this->flag,
            $this->ids,
            $this->since > 0 ? $this->since : $now,
        );
    }

    public function getKind(): string
    {
        return $this->kind;
    }

    public function getEntity(): string
    {
        return $this->entity;
    }

    public function getSession(): ?string
    {
        return $this->session;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function getAttempt(): int
    {
        return $this->attempt;
    }

    /**
     * Unix time of the first failure of this work, 0 when it hasn't failed.
     */
    public function getSince(): int
    {
        return $this->since;
    }

    public function getFlag(): ?string
    {
        return $this->flag;
    }

    public function isCreated(): bool
    {
        return $this->flag === self::CREATED_FLAG;
    }

    public function hasMovedVariations(): bool
    {
        return $this->flag === self::MOVED_VARIATION_FLAG;
    }

    /**
     * @return int[]
     */
    public function getIds(): array
    {
        return $this->ids;
    }
}
