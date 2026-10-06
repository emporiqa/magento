<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config as AppConfig;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use Psr\Log\LoggerInterface;

/**
 * Asks the shop's own addresses whether they answer, from the admin only
 * (Test Connection, the CLI test and the Sync Dashboard), never on a shopper
 * request: one product link per enabled store view (at most three) and the
 * verify action at the address the module gives Emporiqa (the REST route,
 * ConnectService::actionsBaseUrl()). A storefront Magento does not render (a
 * headless frontend) answers 404 for Magento's product pages, and nothing
 * else would tell the merchant that the chat links there; a 404 on the REST
 * route means a proxy or firewall keeps Emporiqa out.
 *
 * Cached for a day under the config cache tag; changing a Storefront base
 * URL drops it (Model/Config/Backend/StorefrontBaseUrl), so the next look
 * checks the new address.
 */
class StorefrontCheck
{
    public const CACHE_KEY = 'emporiqa_storefront_check';
    private const CACHE_LIFETIME = 86400;
    private const CONNECT_TIMEOUT = 3;
    private const TIMEOUT = 4;
    private const MAX_STORE_VIEWS = 3;

    public const OK = 'ok';
    public const DEAD = 'dead';
    public const UNKNOWN = 'unknown';

    public function __construct(
        private Config $config,
        private ProductCollectionFactory $productCollectionFactory,
        private ProductRepositoryInterface $productRepository,
        private StorefrontUrl $storefrontUrl,
        private ConnectService $connectService,
        private CurlFactory $curlFactory,
        private CacheInterface $cache,
        private Json $json,
        private LoggerInterface $logger,
    ) {}

    /**
     * The cached result, checking only when none is cached.
     *
     * @return array{products: list<array<string, mixed>>, actions: array<string, mixed>|null}
     */
    public function result(): array
    {
        $cached = $this->cache->load(self::CACHE_KEY);
        if (is_string($cached) && $cached !== '') {
            try {
                $result = $this->json->unserialize($cached);
                if (is_array($result) && isset($result['products'])) {
                    return $result;
                }
            } catch (\Throwable $e) {
                // Unreadable entry: check again.
            }
        }

        return $this->run();
    }

    /**
     * Check now and cache the answer.
     *
     * @return array{products: list<array<string, mixed>>, actions: array<string, mixed>|null}
     */
    public function run(): array
    {
        $result = ['products' => $this->checkProducts(), 'actions' => $this->checkActions()];
        try {
            $this->cache->save(
                $this->json->serialize($result),
                self::CACHE_KEY,
                [AppConfig::CACHE_TAG],
                self::CACHE_LIFETIME
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Emporiqa: could not cache the storefront check', ['error' => $e->getMessage()]);
        }

        return $result;
    }

    /**
     * What the merchant must know about $result, as sentences.
     *
     * @param array{products: list<array<string, mixed>>, actions: array<string, mixed>|null} $result
     * @return string[]
     */
    public function warnings(array $result): array
    {
        $warnings = [];
        foreach ($result['products'] as $product) {
            if (($product['status'] ?? '') !== self::DEAD) {
                continue;
            }
            if (!empty($product['base_set'])) {
                $warnings[] = (string) __(
                    'Product links in the chat would not open: %1 answers %2. Check the Storefront base URL of this store view (Stores > Configuration > Emporiqa > Chat Assistant > Storefront address): your storefront must open products at Magento\'s URL key and suffix.',
                    $product['url'],
                    $product['code']
                );
                continue;
            }
            $warnings[] = (string) __(
                'Product links in the chat would not open: %1 answers %2, so Magento does not show your storefront at this address. If shoppers browse a storefront that Magento does not render, enter its address under Stores > Configuration > Emporiqa > Chat Assistant > Storefront address (store view scope), then run Sync Products and Sync Pages. Magento does not add the chat widget to such a storefront either: add it with the embed code, see https://emporiqa.com/docs/widget-embedding/',
                $product['url'],
                $product['code']
            );
        }

        $actions = $result['actions'];
        if (is_array($actions) && ($actions['status'] ?? '') === self::DEAD) {
            $warnings[] = (string) __(
                'Emporiqa cannot reach this module at %1 (it answers %2), so the Order status rule cannot look up orders. Emporiqa calls Magento\'s REST API there; allow requests to /rest/V1/emporiqa/action/ from the internet.',
                $actions['url'],
                $actions['code']
            );
        }

        return array_values(array_unique($warnings));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function checkProducts(): array
    {
        $checks = [];
        $seen = [];
        foreach (array_slice($this->config->getEnabledStoreViewIds(), 0, self::MAX_STORE_VIEWS) as $storeId) {
            $url = $this->productUrlIn((int) $storeId);
            if ($url === null || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            [$status, $code] = $this->fetch($url, false);
            $checks[] = [
                'store_id' => (int) $storeId,
                'url' => $url,
                'status' => $status,
                'code' => $code,
                'base_set' => $this->storefrontUrl->storefrontBaseUrl((int) $storeId) !== null,
            ];
        }

        return $checks;
    }

    /**
     * @return array<string, mixed>|null null when Magento has no https address to call
     */
    private function checkActions(): ?array
    {
        $base = $this->connectService->actionsBaseUrl();
        if ($base === '') {
            return null;
        }
        $url = $base . 'verify';
        [$status, $code] = $this->fetch($url, true);

        return ['url' => $url, 'status' => $status, 'code' => $code];
    }

    private function productUrlIn(int $storeId): ?string
    {
        try {
            $collection = $this->productCollectionFactory->create();
            $collection->setStoreId($storeId);
            $collection->addStoreFilter($storeId);
            $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
            $collection->addAttributeToFilter('visibility', ['in' => [
                Visibility::VISIBILITY_IN_CATALOG,
                Visibility::VISIBILITY_BOTH,
            ]]);
            $collection->setPageSize(1)->setCurPage(1);
            $id = (int) $collection->getFirstItem()->getId();
            if ($id === 0) {
                return null;
            }
            /** @var Product $product */
            $product = $this->productRepository->getById($id, false, $storeId);

            return $this->storefrontUrl->productUrl($product);
        } catch (\Throwable $e) {
            $this->logger->warning('Emporiqa: storefront check found no product link', [
                'store_id' => $storeId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * GET $url. A product page is OK when it answers 2xx after redirects;
     * the verify action is OK when this module answers it (405 to a GET, with
     * its JSON). 404 and 410 are DEAD; anything else (timeouts, 5xx, 401 of a
     * protected staging site) is UNKNOWN and warns nobody.
     *
     * @return array{0: string, 1: int}
     */
    private function fetch(string $url, bool $isModuleAction): array
    {
        try {
            $curl = $this->curlFactory->create();
            $curl->setTimeout(self::TIMEOUT);
            $curl->setOption(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
            $curl->setOption(CURLOPT_FOLLOWLOCATION, !$isModuleAction);
            $curl->setOption(CURLOPT_MAXREDIRS, 3);
            $curl->addHeader('User-Agent', 'Emporiqa storefront check');
            $curl->get($url);
            $code = (int) $curl->getStatus();
            $body = (string) $curl->getBody();
        } catch (\Throwable $e) {
            return [self::UNKNOWN, 0];
        }

        if ($code === 404 || $code === 410) {
            return [self::DEAD, $code];
        }
        if ($isModuleAction) {
            return [$code === 405 && str_contains($body, '"message_code"') ? self::OK : self::UNKNOWN, $code];
        }

        return [$code >= 200 && $code < 300 ? self::OK : self::UNKNOWN, $code];
    }
}
