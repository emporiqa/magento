<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\UrlInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * One-click connect handshake: state + PKCE minting, nonce storage,
 * code → secret exchange, credential persistence.
 *
 * Mirrors the PrestaShop AdminEmporiqaConnect / WooCommerce Emporiqa_Connect
 * implementations. Two public entry points:
 *
 *   {@see mintHandshake()}  Called from the Initiate controller — generates
 *                           state + verifier + S256 challenge, persists the
 *                           nonce, returns the params for the redirect to
 *                           emporiqa.com/connect/start.
 *
 *   {@see exchange()}       Called from the Callback controller — atomically
 *                           claims the nonce, POSTs (code, verifier,
 *                           shop_origin, actions_base_url) to
 *                           /connect/exchange, persists (store_id,
 *                           webhook_url, webhook_secret) on success.
 *                           Returns true if the merchant is now connected.
 *
 * Security model: the `state` parameter IS the CSRF nonce. We hash it before
 * storing so a database read does not let an attacker complete an in-flight
 * handshake. Single use is enforced by an UPDATE + affected-rows check that
 * marks the row as exchanging; the row keeps the verifier until the exchange
 * returns, because Emporiqa proves the shop origin meanwhile by asking the
 * verify action for HMAC(verifier, nonce) ({@see exchangingVerifier()}).
 */
class ConnectService
{
    public const DEFAULT_BASE_URL = 'https://emporiqa.com';

    public const NONCE_TTL_SECONDS = 300;

    /** How long a claimed nonce answers the origin proof. */
    public const EXCHANGING_TTL_SECONDS = 120;

    /**
     * The whole exchange, Emporiqa's origin proof inside it included (capped
     * at 4 s), must finish before this. Past it the shop would keep its old
     * secret while Emporiqa has already issued the new one.
     */
    private const EXCHANGE_TIMEOUT_SECONDS = 20;

    /** FlagManager code: what Emporiqa last said about ready-made rules. */
    public const RULES_FLAG = 'emporiqa_rules_status';

    private const NONCE_TABLE = 'emporiqa_connect_nonce';

    private const XML_PATH_BASE_URL = 'emporiqa/advanced/base_url';
    private const XML_PATH_STORE_ID = 'emporiqa/general/store_id';
    private const XML_PATH_WEBHOOK_URL = 'emporiqa/advanced/webhook_url';
    private const XML_PATH_WEBHOOK_SECRET = 'emporiqa/general/webhook_secret';
    private const XML_PATH_CONNECT_LAST_ERROR = 'emporiqa/connect/last_error';

    private string $merchantError = '';

    public function __construct(
        private ResourceConnection $resourceConnection,
        private ConfigWriter $configWriter,
        private ScopeConfigInterface $scopeConfig,
        private StoreManagerInterface $storeManager,
        private Curl $curl,
        private LoggerInterface $logger,
        private DeploymentConfig $deploymentConfig,
        private TypeListInterface $cacheTypeList,
        private ReinitableConfigInterface $reinitableConfig,
        private EncryptorInterface $encryptor,
        private FlagManager $flagManager,
        // Wired in di.xml; without it a locked Store ID or secret is not noticed.
        private ?SettingChecker $settingChecker = null,
    ) {}

    /**
     * Whether app/etc/config.php, app/etc/env.php or an environment variable
     * fixes the Store ID or the secret (`app:config:dump` writes them there).
     * What a new connection saves would then be ignored, while Emporiqa
     * already expects the new secret.
     */
    public function areCredentialsLocked(): bool
    {
        foreach ([self::XML_PATH_STORE_ID, self::XML_PATH_WEBHOOK_SECRET] as $path) {
            if ($this->settingChecker?->isReadOnly($path, ScopeConfigInterface::SCOPE_TYPE_DEFAULT)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mint state + verifier, persist the nonce, return the params for
     * /connect/start. The state is returned in plaintext so the caller
     * can include it in the redirect query string.
     *
     * @return array{state: string, verifier: string, challenge: string}|null
     *         null if persistence failed (caller should set an error and
     *         redirect back to settings).
     */
    public function mintHandshake(): ?array
    {
        // PHP 8.1+ via Magento\Framework\Math\Random for cryptographic strength.
        $state = $this->randomToken(32);
        $verifier = $this->randomToken(64);
        $challenge = $this->pkceChallenge($verifier);

        if (!$this->storeNonce($state, $verifier)) {
            return null;
        }

        return [
            'state' => $state,
            'verifier' => $verifier,
            'challenge' => $challenge,
        ];
    }

    /**
     * Exchange a callback code + verifier for the merchant credentials.
     * Persists store_id + webhook_url + webhook_secret on success.
     *
     * @return bool true if the merchant is now connected; false on any
     *              failure (the last-error config value is set).
     */
    public function exchange(string $state, string $code, string $shopOrigin, string $storeIdHint = ''): bool
    {
        $verifier = $this->beginExchange($state);
        if ($verifier === null) {
            $this->setLastError('invalid_state: connection link expired or already used');
            return false;
        }

        try {
            return $this->runExchange($verifier, $code, $shopOrigin, $storeIdHint);
        } finally {
            $this->finishExchange($state);
        }
    }

    private function runExchange(string $verifier, string $code, string $shopOrigin, string $storeIdHint): bool
    {
        $payload = [
            'code' => $code,
            'code_verifier' => $verifier,
            'shop_origin' => $shopOrigin,
            'actions_base_url' => $this->actionsBaseUrl(),
        ];
        if ($storeIdHint !== '') {
            $payload['store_id'] = $storeIdHint;
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            $this->setLastError('encode_failed');
            return false;
        }

        try {
            $this->curl->setOption(CURLOPT_RETURNTRANSFER, true);
            $this->curl->setOption(CURLOPT_CONNECTTIMEOUT, 5);
            $this->curl->setOption(CURLOPT_TIMEOUT, self::EXCHANGE_TIMEOUT_SECONDS);
            $this->curl->setOption(CURLOPT_FOLLOWLOCATION, false);
            $this->curl->setOption(CURLOPT_SSL_VERIFYPEER, true);
            $this->curl->setOption(CURLOPT_SSL_VERIFYHOST, 2);
            $this->curl->addHeader('Content-Type', 'application/json');
            $this->curl->addHeader('Accept', 'application/json');
            $this->curl->addHeader('User-Agent', 'Emporiqa-Magento/' . ModuleVersion::VERSION);
            $this->curl->post(rtrim($this->baseUrl(), '/') . '/connect/exchange', $body);
        } catch (\Throwable $e) {
            $this->logger->warning('[Emporiqa] Connect exchange failed: ' . $e->getMessage());
            $this->setLastError('network_error: ' . $e->getMessage());
            return false;
        }

        $httpCode = (int) $this->curl->getStatus();
        $data = json_decode((string) $this->curl->getBody(), true);
        // A 409 carries a sentence for the merchant (a move waiting for an
        // owner's email confirmation); show it as it is.
        if ($httpCode === 409 && is_array($data) && !empty($data['error']) && is_string($data['error'])) {
            $this->setLastError('http_409: ' . $data['error']);
            $this->merchantError = $data['error'];
            return false;
        }
        if ($httpCode < 200 || $httpCode >= 300) {
            $this->setLastError('http_' . $httpCode);
            return false;
        }

        if (!is_array($data) || empty($data['webhook_secret']) || empty($data['store_id'])) {
            $this->setLastError('bad_response');
            return false;
        }

        $this->persistCredentials(
            (string) $data['store_id'],
            (string) ($data['webhook_url'] ?? ''),
            (string) $data['webhook_secret']
        );
        $this->storeRulesStatus($data);

        return true;
    }

    /**
     * The sentence Emporiqa sent for the merchant with a refused exchange,
     * or '' when it sent none.
     */
    public function getMerchantError(): string
    {
        return $this->merchantError;
    }

    /**
     * Keep what Emporiqa said about ready-made rules (connect and Test
     * connection both answer `rules_available` and `live_rules`). An answer
     * without them leaves the last one in place.
     *
     * @param array<string, mixed> $answer
     */
    public function storeRulesStatus(array $answer): void
    {
        if (!array_key_exists('rules_available', $answer)) {
            return;
        }
        $live = [];
        foreach (is_array($answer['live_rules'] ?? null) ? $answer['live_rules'] : [] as $key) {
            if (is_string($key) && preg_match('/^[a-z_]{1,40}$/D', $key)) {
                $live[] = $key;
            }
        }
        $available = (bool) $answer['rules_available'];
        $this->flagManager->saveFlag(self::RULES_FLAG, ['available' => $available, 'live' => $available ? $live : []]);
    }

    /**
     * @return array{available: bool, live: string[]}
     */
    public function getRulesStatus(): array
    {
        $flag = $this->flagManager->getFlagData(self::RULES_FLAG);

        return [
            'available' => is_array($flag) && !empty($flag['available']),
            'live' => is_array($flag) && is_array($flag['live'] ?? null)
                ? array_values(array_filter($flag['live'], 'is_string'))
                : [],
        ];
    }

    /**
     * Base for ready-made rule endpoints (Emporiqa appends `orderstatus`,
     * `customerprices` or `verify`): the REST routes (etc/webapi.xml) on the
     * default store view's secure link base without a store code (an
     * index.php without rewrites kept). REST answers where Magento's
     * storefront is switched off, and the actions read no current store, so
     * no store code is needed. 1.4.0 sent the storefront base
     * (`<link base>/emporiqa/action/`), whose controllers still answer for
     * stores that connected with it.
     *
     * @return string '' when Magento cannot build an https URL for the store
     */
    public function actionsBaseUrl(): string
    {
        try {
            $store = $this->storeManager->getDefaultStoreView() ?? $this->storeManager->getStore();
            $base = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_DIRECT_LINK, true);
        } catch (\Throwable $e) {
            return '';
        }
        if (stripos($base, 'https://') !== 0) {
            return '';
        }

        return rtrim($base, '/') . '/rest/V1/emporiqa/action/';
    }

    /**
     * The verifier of an exchange in flight for $state, else null. Pending
     * rows never answer: only an exchange this shop itself started can.
     */
    public function exchangingVerifier(string $state): ?string
    {
        $conn = $this->resourceConnection->getConnection();
        $verifier = $conn->fetchOne(
            $conn->select()
                ->from($this->resourceConnection->getTableName(self::NONCE_TABLE), ['verifier'])
                ->where('state_hash = ?', hash('sha256', $state))
                ->where('exchanging_at >= ?', time() - self::EXCHANGING_TTL_SECONDS)
        );

        return is_string($verifier) && $verifier !== '' ? $verifier : null;
    }

    public function baseUrl(): string
    {
        // 1. env.php takes top precedence (sysadmin override, survives reinstall).
        $env = (string) $this->deploymentConfig->get(
            'system/default/' . self::XML_PATH_BASE_URL,
            ''
        );
        if ($env !== '') {
            return rtrim($env, '/');
        }

        // 2. Admin UI Advanced field — emporiqa/advanced/base_url
        $configured = (string) $this->scopeConfig->getValue(self::XML_PATH_BASE_URL);
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        // 3. Production default.
        return self::DEFAULT_BASE_URL;
    }

    public function shopOrigin(): string
    {
        // Use the default store view's base URL (without trailing slash).
        $base = (string) $this->storeManager->getStore()->getBaseUrl();
        $parts = parse_url($base);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $scheme = $parts['scheme'] ?? 'https';
        return $scheme . '://' . $parts['host'];
    }

    public function setLastError(string $error): void
    {
        $this->configWriter->save(self::XML_PATH_CONNECT_LAST_ERROR, $error);
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    private function randomToken(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function pkceChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private function storeNonce(string $state, string $verifier): bool
    {
        $conn = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::NONCE_TABLE);

        // GC expired rows opportunistically, never an exchange in flight.
        $conn->delete($table, [
            'created_at < ?' => time() - self::NONCE_TTL_SECONDS,
            '(exchanging_at IS NULL OR exchanging_at < ?)' => time() - self::EXCHANGING_TTL_SECONDS,
        ]);

        try {
            $conn->insert($table, [
                'state_hash' => hash('sha256', $state),
                'verifier' => $verifier,
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('[Emporiqa] Connect nonce insert failed: ' . $e->getMessage());
            return false;
        }

        return true;
    }

    /**
     * Claim a pending row for the exchange. Only the request whose UPDATE
     * affects the row wins, so a racing tab or a replayed callback gets null.
     */
    private function beginExchange(string $state): ?string
    {
        $conn = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::NONCE_TABLE);
        $hash = hash('sha256', $state);
        $now = time();

        $affected = $conn->update(
            $table,
            ['exchanging_at' => $now],
            [
                'state_hash = ?' => $hash,
                'exchanging_at IS NULL',
                'created_at >= ?' => $now - self::NONCE_TTL_SECONDS,
            ]
        );
        if ((int) $affected < 1) {
            return null;
        }
        $verifier = $conn->fetchOne($conn->select()->from($table, ['verifier'])->where('state_hash = ?', $hash));

        return is_string($verifier) && $verifier !== '' ? $verifier : null;
    }

    private function finishExchange(string $state): void
    {
        try {
            $this->resourceConnection->getConnection()->delete(
                $this->resourceConnection->getTableName(self::NONCE_TABLE),
                ['state_hash = ?' => hash('sha256', $state)]
            );
        } catch (\Throwable $e) {
            $this->logger->warning('[Emporiqa] Connect nonce cleanup failed: ' . $e->getMessage());
        }
    }

    /**
     * Persist (store_id, webhook_url, webhook_secret). The webhook URL
     * returned by /connect/exchange includes the trailing /<store_id>/
     * segment, which our WebhookClient appends itself — strip it so we
     * don't end up with /<store_id>/<store_id>/.
     */
    private function persistCredentials(string $storeId, string $webhookUrl, string $secret): void
    {
        $webhookUrl = (string) preg_replace('#/sync/[^/]+/?$#', '/sync/', $webhookUrl);

        $this->configWriter->save(self::XML_PATH_STORE_ID, $storeId);
        if ($webhookUrl !== '') {
            $this->configWriter->save(self::XML_PATH_WEBHOOK_URL, $webhookUrl);
        }
        // CRITICAL: encrypt before save. The webhook_secret field is registered
        // in config.xml with backend_model=Magento\Config\Model\Config\Backend\Encrypted,
        // so EVERY read via scopeConfig auto-runs the _afterLoad decrypt. If we
        // wrote plaintext, decrypt would mangle it into ~48 bytes of garbage and
        // every HMAC signature would fail with 401 "Invalid connection secret".
        $this->configWriter->save(
            self::XML_PATH_WEBHOOK_SECRET,
            $this->encryptor->encrypt($secret)
        );

        // Clear any prior last-error so the card doesn't keep showing it.
        $this->configWriter->save(self::XML_PATH_CONNECT_LAST_ERROR, '');

        // Force scopeConfig to drop its cached read of these paths so the
        // immediate post-redirect Dashboard load sees the new values.
        // Without this, `isEnabled()` returns false for one request after
        // a successful Connect and the welcome hero re-renders even though
        // the credentials are in the DB.
        $this->cacheTypeList->cleanType('config');
        $this->reinitableConfig->reinit();

        // Storefront pages cached before the connect rendered an empty
        // widget block (isEnabled() was false) into both the page cache
        // and the block_html cache — drop them so the chat widget appears
        // without a manual cache flush.
        $this->cacheTypeList->cleanType('full_page');
        $this->cacheTypeList->cleanType('block_html');
    }
}
