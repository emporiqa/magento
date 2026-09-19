<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use PHPUnit\Framework\TestCase;

class SyncMessageTest extends TestCase
{
    public function testChunkRoundTrip(): void
    {
        $message = SyncMessage::chunk('products', 'products-abc123', 7, [3, 4, 5]);

        $this->assertSame('v1|chunk|products|products-abc123|7|0|0|-|3,4,5', $message->toString());

        $parsed = SyncMessage::fromString($message->toString());
        $this->assertSame(SyncMessage::KIND_CHUNK, $parsed->getKind());
        $this->assertSame('products', $parsed->getEntity());
        $this->assertSame('products-abc123', $parsed->getSession());
        $this->assertSame(7, $parsed->getNumber());
        $this->assertSame(0, $parsed->getAttempt());
        $this->assertSame([3, 4, 5], $parsed->getIds());
    }

    public function testFinishCarriesChunkCountAndNonce(): void
    {
        $parsed = SyncMessage::fromString(SyncMessage::finish('pages', 'pages-ff', 12, 'a1b2')->toString());

        $this->assertSame(SyncMessage::KIND_FINISH, $parsed->getKind());
        $this->assertSame(12, $parsed->getNumber());
        $this->assertSame('a1b2', $parsed->getFlag());
        $this->assertSame([], $parsed->getIds());
    }

    public function testLiveMessageHasNoSessionAndKeepsCreatedFlag(): void
    {
        $parsed = SyncMessage::fromString(SyncMessage::live('products', [9], true)->toString());

        $this->assertNull($parsed->getSession());
        $this->assertTrue($parsed->isCreated());
        $this->assertFalse(SyncMessage::fromString(SyncMessage::live('products', [9])->toString())->isCreated());
    }

    public function testNextAttemptRemembersWhenFailuresStarted(): void
    {
        $next = SyncMessage::chunk('products', 'products-abc', 2, [1])->withNextAttempt(1000)->withNextAttempt(2000);

        $this->assertSame(2, $next->getAttempt());
        $this->assertSame(1000, $next->getSince());
        $this->assertSame(2, $next->getNumber());
        $this->assertSame('products-abc', $next->getSession());

        $parsed = SyncMessage::fromString($next->toString());
        $this->assertSame(1000, $parsed->getSince());
        $this->assertSame([1], $parsed->getIds());
    }

    public function testSessionPrefixMatchesSerializedMessages(): void
    {
        $prefix = SyncMessage::sessionPrefix('chunk', 'products', 'products-abc');

        $this->assertStringStartsWith($prefix, SyncMessage::chunk('products', 'products-abc', 10, [1])->toString());
        $this->assertStringStartsNotWith($prefix, SyncMessage::chunk('products', 'products-abcd', 10, [1])->toString());
    }

    public function testSerializedMessageNeedsNoJsonEscaping(): void
    {
        $string = SyncMessage::chunk('products', 'products-abc', 1, [1, 2])->toString();

        $this->assertSame('"' . $string . '"', json_encode($string));
    }

    /**
     * @dataProvider invalidMessages
     */
    public function testRejectsInvalidMessages(string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SyncMessage::fromString($message);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidMessages(): array
    {
        return [
            'legacy json' => ['[1,2,3]'],
            'wrong version' => ['v2|chunk|products|s|1|0|0|-|1'],
            'unknown kind' => ['v1|bogus|products|s|1|0|0|-|1'],
            'unknown entity' => ['v1|chunk|orders|s|1|0|0|-|1'],
            'non-numeric number' => ['v1|chunk|products|s|x|0|0|-|1'],
            'non-numeric since' => ['v1|chunk|products|s|1|0|x|-|1'],
            'too few fields' => ['v1|chunk|products|s|1'],
        ];
    }
}
