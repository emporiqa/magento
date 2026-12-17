<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ModuleVersion;
use Emporiqa\ChatAssistant\Model\Signature;
use Psr\Log\LoggerInterface;

/**
 * The endpoint for Emporiqa ready-made rules and actions, behind the
 * storefront controllers at /emporiqa/action/<name> and the REST routes at
 * /rest/V1/emporiqa/action/<name> (Model/Actions/RestRequestProcessor):
 *
 *   orderstatus     read-only order lookup, signed both ways (scheme 2)
 *   customerprices  what a signed-in customer pays, signed both ways
 *   customerinfo    a signed-in customer's name, email and newest orders,
 *                   signed both ways
 *   ordersbyemail   the newest orders placed with one email address, for
 *                   the store's team, signed both ways
 *   verify          the origin proof during one-click connect, and the
 *                   signed endpoint challenge
 *
 * Returns [HTTP code, raw body, headers] so the controllers only send it.
 * Every signed answer also names the module version, so Emporiqa learns
 * which actions this shop answers from a signed verify.
 */
class ActionEndpoint
{
    public const KEY_ORDER_STATUS = 'order_status';

    public const KEY_VERIFY = 'verify';

    public const KEY_CUSTOMER_PRICES = 'customer_prices';

    public const KEY_CUSTOMER_INFO = 'customer_info';

    public const KEY_ORDERS_BY_EMAIL = 'orders_by_email';

    private const LOOKUP_KEYS = [
        self::KEY_ORDER_STATUS,
        self::KEY_CUSTOMER_PRICES,
        self::KEY_CUSTOMER_INFO,
        self::KEY_ORDERS_BY_EMAIL,
    ];

    private const ORIGIN_PROOF_MAX_BYTES = 4096;

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private Config $config,
        private ConnectService $connectService,
        private OrderStatus $orderStatus,
        private CustomerPrices $customerPrices,
        private CustomerInfo $customerInfo,
        private OrdersByEmail $ordersByEmail,
        private RequestGuard $guard,
        private LoggerInterface $logger,
    ) {}

    /**
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    public function handle(string $key, string $method, string $body, string $signatureHeader): array
    {
        if ($method !== 'POST') {
            return $this->unsigned(405, ['status' => 'error', 'message_code' => 'invalid_field']);
        }

        // The origin proof is the one unsigned call: a first connect has no
        // secret yet. Only it is decoded before a signature is checked, and small.
        if ($key === self::KEY_VERIFY && $signatureHeader === '') {
            $proof = strlen($body) <= self::ORIGIN_PROOF_MAX_BYTES ? json_decode($body, true, 8) : null;
            if (is_array($proof) && isset($proof['state'], $proof['nonce'])) {
                return $this->answerOriginProof($proof);
            }
        }

        $secret = $this->config->getWebhookSecret();
        $storeId = $this->config->getStoreId();
        if ($secret === '' || $storeId === '') {
            return $this->unsigned(503, ['status' => 'error', 'message_code' => 'disabled']);
        }

        $verdict = Signature::verifyHeader($signatureHeader, $body, $secret, $storeId, Signature::LABEL_OUTBOUND);
        if ($verdict !== 'ok') {
            // Unsigned: nothing proves the caller, so there is nothing to sign for.
            return $this->unsigned(401, ['status' => 'error', 'message_code' => $verdict]);
        }

        $payload = json_decode($body, true, 64);
        $requestId = is_array($payload) && isset($payload['request_id']) && is_string($payload['request_id'])
            ? $payload['request_id']
            : '';
        if ($requestId === '' || strlen($requestId) > 100 || !isset($payload['rule'])) {
            return $this->signed(400, ['status' => 'error', 'message_code' => 'invalid_field'], '');
        }

        if ($key === self::KEY_VERIFY && $payload['rule'] === 'verify') {
            return $this->answerChallenge($payload, $requestId);
        }

        if (!in_array($key, self::LOOKUP_KEYS, true) || $payload['rule'] !== $key) {
            return $this->signed(404, ['status' => 'error', 'message_code' => 'disabled'], $requestId);
        }

        try {
            $remembered = $this->guard->remembered($requestId);
            if ($remembered !== null) {
                return $this->signed($remembered[0], $remembered[1], $requestId);
            }

            // Counted after the dedupe, so Emporiqa's retry of one call is free.
            $limited = match ($key) {
                self::KEY_ORDER_STATUS => $this->guard->rateLimitHit(
                    OrderStatus::field($payload, 'order_number'),
                    OrderStatus::field($payload, 'email'),
                ),
                self::KEY_CUSTOMER_PRICES => $this->guard->customerPricesLimitHit(
                    $this->customerPrices->customerId($payload)
                ),
                self::KEY_ORDERS_BY_EMAIL => $this->guard->ordersByEmailLimitHit($this->ordersByEmail->email($payload)),
                default => $this->guard->customerInfoLimitHit($this->customerInfo->customerId($payload)),
            };
            if ($limited !== null) {
                return $this->signed(
                    429,
                    ['status' => 'error', 'message_code' => 'rate_limited', 'data' => ['scope' => $limited['scope']]],
                    $requestId,
                    ['Retry-After' => (string) $limited['retry_after']],
                );
            }

            $answer = match ($key) {
                self::KEY_ORDER_STATUS => $this->orderStatus->handle($payload),
                self::KEY_CUSTOMER_PRICES => $this->customerPrices->handle($payload),
                self::KEY_ORDERS_BY_EMAIL => $this->ordersByEmail->handle($payload),
                default => $this->customerInfo->handle($payload),
            };
            $encoded = (string) json_encode($answer, self::JSON_FLAGS);
            $this->guard->remember($requestId, 200, $encoded);
        } catch (\Throwable $e) {
            // Not the message: a database error quotes its query, with the
            // shopper's email or order number in it.
            $this->logger->error(sprintf(
                '[Emporiqa] %s failed: %s (code %s) at %s:%d',
                $key,
                get_class($e),
                (string) $e->getCode(),
                $e->getFile(),
                $e->getLine()
            ));

            return $this->signed(500, ['status' => 'error', 'message_code' => 'internal'], $requestId);
        }

        return $this->signed(200, $encoded, $requestId);
    }

    /**
     * Connect origin proof: answer only for an exchange this shop started
     * with that state, with HMAC-SHA256(code_verifier, nonce). Unsigned,
     * since a first connect has no secret yet; the verifier is the proof.
     * Emporiqa's nonce is always 64 lowercase hex; anything else is refused.
     * Whoever knows `state` can still get a MAC over a 64-hex nonce of their
     * choosing while the exchange is in flight (120 s); that is harmless,
     * since the verifier is single use and already on its way to Emporiqa.
     *
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function answerOriginProof(array $payload): array
    {
        $state = is_string($payload['state']) ? $payload['state'] : '';
        $nonce = is_string($payload['nonce']) ? $payload['nonce'] : '';
        $verifier = ($state !== '' && preg_match('/^[0-9a-f]{64}$/D', $nonce))
            ? $this->connectService->exchangingVerifier($state)
            : null;
        if ($verifier === null) {
            return $this->unsigned(404, ['status' => 'not_found']);
        }

        return $this->unsigned(200, [
            'status' => 'found',
            'data' => ['nonce_mac' => hash_hmac('sha256', $nonce, $verifier)],
        ]);
    }

    /**
     * Endpoint challenge: HMAC-SHA256(K_resp, challenge), signed as any answer.
     *
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function answerChallenge(array $payload, string $requestId): array
    {
        $challenge = isset($payload['challenge']) && is_string($payload['challenge']) ? $payload['challenge'] : '';
        if (!preg_match('/^[0-9a-f]{64}$/D', $challenge)) {
            return $this->signed(200, ['status' => 'rejected', 'message_code' => 'invalid_field'], $requestId);
        }
        $key = Signature::deriveKey(
            $this->config->getWebhookSecret(),
            Signature::LABEL_RESPONSE,
            $this->config->getStoreId()
        );

        return $this->signed(200, [
            'status' => 'found',
            'data' => ['challenge_mac' => hash_hmac('sha256', $challenge, $key)],
        ], $requestId);
    }

    /**
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function unsigned(int $code, array $envelope): array
    {
        return [$code, (string) json_encode($envelope, self::JSON_FLAGS), []];
    }

    /**
     * @param array<string, mixed>|string $envelope a string is an already encoded body (a remembered answer)
     * @param array<string, string> $headers
     * @return array{0: int, 1: string, 2: array<string, string>}
     */
    private function signed(int $code, array|string $envelope, string $requestId, array $headers = []): array
    {
        $body = is_array($envelope) ? (string) json_encode($envelope, self::JSON_FLAGS) : $envelope;
        $key = Signature::deriveKey(
            $this->config->getWebhookSecret(),
            Signature::LABEL_RESPONSE,
            $this->config->getStoreId()
        );
        $headers['X-Emporiqa-Response-Signature'] = Signature::buildHeader($key, $requestId . '.' . $body);
        $headers['X-Emporiqa-Plugin-Version'] = ModuleVersion::HEADER_VALUE;

        return [$code, $body, $headers];
    }
}
