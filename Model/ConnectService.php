<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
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
 *                           consumes the nonce, POSTs (code, verifier,
 *                           shop_origin) to /connect/exchange, persists
 *                           (store_id, webhook_url, webhook_secret) on
 *                           success. Returns true if the merchant is now
 *                           connected.
 *
 * Security model: the `state` parameter IS the CSRF nonce. We hash it before
 * storing so a database read does not let an attacker complete an in-flight
 * handshake. Atomic single-use is enforced by a DELETE + Affected_Rows check.
 */
class ConnectService
{
    public const DEFAULT_BASE_URL = 'https://emporiqa.com';

    public const NONCE_TTL_SECONDS = 300;

    private const EXCHANGE_TIMEOUT_SECONDS = 10;

    private const NONCE_TABLE = 'emporiqa_connect_nonce';

    private const XML_PATH_BASE_URL = 'emporiqa/advanced/base_url';
    private const XML_PATH_STORE_ID = 'emporiqa/general/store_id';
    private const XML_PATH_WEBHOOK_URL = 'emporiqa/advanced/webhook_url';
    private const XML_PATH_WEBHOOK_SECRET = 'emporiqa/general/webhook_secret';
    private const XML_PATH_CONNECT_LAST_ERROR = 'emporiqa/connect/last_error';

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
    ) {}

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
        $verifier = $this->consumeNonce($state);
        if ($verifier === null) {
            $this->setLastError('invalid_state: connection link expired or already used');
            return false;
        }

        $payload = [
            'code' => $code,
            'code_verifier' => $verifier,
            'shop_origin' => $shopOrigin,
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
            $this->curl->addHeader('User-Agent', 'Emporiqa-Magento/' . $this->moduleVersion());
            $this->curl->post(rtrim($this->baseUrl(), '/') . '/connect/exchange', $body);
        } catch (\Throwable $e) {
            $this->logger->warning('[Emporiqa] Connect exchange failed: ' . $e->getMessage());
            $this->setLastError('network_error: ' . $e->getMessage());
            return false;
        }

        $httpCode = (int) $this->curl->getStatus();
        if ($httpCode < 200 || $httpCode >= 300) {
            $this->setLastError('http_' . $httpCode);
            return false;
        }

        $data = json_decode((string) $this->curl->getBody(), true);
        if (!is_array($data) || empty($data['webhook_secret']) || empty($data['store_id'])) {
            $this->setLastError('bad_response');
            return false;
        }

        $this->persistCredentials(
            (string) $data['store_id'],
            (string) ($data['webhook_url'] ?? ''),
            (string) $data['webhook_secret']
        );

        return true;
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

        // GC expired rows opportunistically.
        $conn->delete($table, ['created_at < ?' => time() - self::NONCE_TTL_SECONDS]);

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
     * Atomic single-use: only the request whose DELETE affects 1 row wins.
     * A racing tab will get 0 affected rows and abort.
     */
    private function consumeNonce(string $state): ?string
    {
        $conn = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::NONCE_TABLE);
        $hash = hash('sha256', $state);
        $cutoff = time() - self::NONCE_TTL_SECONDS;

        $select = $conn->select()
            ->from($table, ['verifier'])
            ->where('state_hash = ?', $hash)
            ->where('created_at >= ?', $cutoff);
        $verifier = $conn->fetchOne($select);
        if ($verifier === false || $verifier === null || $verifier === '') {
            return null;
        }

        $affected = $conn->delete($table, ['state_hash = ?' => $hash]);
        if ((int) $affected < 1) {
            return null;
        }

        return (string) $verifier;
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

    private function moduleVersion(): string
    {
        // composer.json carries the canonical version; if unavailable,
        // return a stable placeholder. Magento's ModuleListInterface
        // could give us the registered version but is heavier than this.
        $composer = dirname(__DIR__) . '/composer.json';
        if (is_file($composer)) {
            $json = json_decode((string) file_get_contents($composer), true);
            if (is_array($json) && !empty($json['version'])) {
                return (string) $json['version'];
            }
        }
        return 'dev';
    }
}
