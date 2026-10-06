<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Signature;
use PHPUnit\Framework\TestCase;

/**
 * Signature against the platform's scheme-2 vectors (Test/Unit/_files/
 * signature_vectors.json, byte-identical to the Emporiqa repo's
 * tests/fixtures copy): for every label every key, signature and header must
 * match, and every negative vector must be refused. A rule call signed
 * during a secret change carries two v1 values, and the shop must accept it
 * holding either secret; the rotation vectors pin that, the cap of three,
 * and that one malformed v1 still refuses the header.
 */
class SignatureTest extends TestCase
{
    private const LABELS = [Signature::LABEL_INBOUND, Signature::LABEL_OUTBOUND, Signature::LABEL_RESPONSE];

    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../_files/signature_vectors.json'), true);
    }

    public function testSaltMatches(): void
    {
        $this->assertSame(self::fixture()['salt'], Signature::SALT);
    }

    public function testVectors(): void
    {
        $fixture = self::fixture();
        $nonAscii = [];
        foreach ($fixture['vectors'] as $i => $v) {
            $label = $v['label'];
            $this->assertContains($label, self::LABELS, "vector $i label");
            if (preg_match('/[^\x00-\x7f]/', $v['secret'])) {
                $nonAscii[$label] = true;
            }
            // A response signature covers request_id . "." . body.
            $message = $label === Signature::LABEL_RESPONSE ? $v['request_id'] . '.' . $v['body'] : $v['body'];
            $key = Signature::deriveKey($v['secret'], $label, $v['store_id']);
            $this->assertSame($v['expected_key_hex'], bin2hex($key), "vector $i key");
            $header = Signature::buildHeader($key, $message, $v['t']);
            $this->assertSame($v['expected_header'], $header, "vector $i header");
            $this->assertSame('ok', Signature::verifyHeader($header, $message, $v['secret'], $v['store_id'], $label, $v['t']));
            $this->assertSame(
                'expired',
                Signature::verifyHeader($header, $message, $v['secret'], $v['store_id'], $label, $v['t'] + 301)
            );
            $this->assertSame(
                'ok',
                Signature::verifyHeader($header, $message, $v['secret'], $v['store_id'], $label, $v['t'] - 300)
            );
            foreach (array_diff(self::LABELS, [$label]) as $other) {
                $this->assertSame(
                    'signature',
                    Signature::verifyHeader($header, $message, $v['secret'], $v['store_id'], $other, $v['t']),
                    "vector $i refused under $other"
                );
            }
        }
        foreach (self::LABELS as $label) {
            $this->assertArrayHasKey($label, $nonAscii, "a non-ASCII secret vector for $label");
        }
    }

    public function testNegativeVectorsAreRefused(): void
    {
        foreach (self::fixture()['negative_vectors'] as $v) {
            // Refused by Emporiqa's single-v1 webhook verifier; ours accepts several.
            if (!empty($v['single_v1_only'])) {
                continue;
            }
            $this->assertNotSame(
                'ok',
                Signature::verifyHeader($v['header'], $v['body'], $v['secret'], $v['store_id'], Signature::LABEL_INBOUND, $v['now']),
                'negative: ' . $v['case']
            );
        }
    }

    public function testRotationVectors(): void
    {
        $vectors = self::fixture()['rotation_vectors'];
        $this->assertNotEmpty($vectors);
        foreach ($vectors as $v) {
            foreach ($v['verify_with'] as $secret) {
                $this->assertSame(
                    $v['expect'],
                    Signature::verifyHeader($v['header'], $v['body'], $secret, $v['store_id'], $v['label'], $v['t']),
                    'rotation: ' . $v['case']
                );
            }
        }
        $first = $vectors[0];
        $this->assertSame(
            'expired',
            Signature::verifyHeader($first['header'], $first['body'], $first['verify_with'][0], $first['store_id'], $first['label'], $first['t'] + 301)
        );
    }

    public function testCustomerTokenCarriesAudAndIntegerTs(): void
    {
        $token = Signature::userToken('77', 'secret', 'st_7Kq2mXa9');
        [$encoded, $mac] = explode('.', $token);
        $claims = json_decode((string) base64_decode(strtr($encoded, '-_', '+/')), true);

        $this->assertSame(hash_hmac('sha256', $encoded, 'secret'), $mac, 'signed with the raw secret');
        $this->assertSame('77', $claims['uid']);
        $this->assertSame('st_7Kq2mXa9', $claims['aud']);
        $this->assertIsInt($claims['ts']);
        $this->assertEqualsWithDelta(time(), $claims['ts'], 5);
        // embed.js CUSTOMER_TOKEN_SHAPE
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+={0,2}\.[0-9a-f]{64}$/', $token);
    }
}
