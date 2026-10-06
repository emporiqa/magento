<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Url as ProductUrl;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Storefront URLs for synced records, whatever area the sync runs in.
 *
 * Product::getProductUrl() builds its URL through Magento\Framework\UrlInterface,
 * and the ObjectManager resolves that interface by the area the PROCESS
 * started in, not the one store emulation switches to. A sync run from an
 * admin save therefore gets the backend URL model: with no URL rewrite for
 * the store view it returns `<base>/<admin path>/catalog/product/view/.../key/<secret>/`,
 * which then reached shoppers as the product link. The ProductUrl injected
 * here is wired in di.xml to the frontend URL class directly, so the area
 * of the caller no longer matters, and every URL is checked before it leaves.
 *
 * A store view whose storefront is not rendered by Magento (a headless
 * frontend on another host) sets a Storefront base URL: product and CMS page
 * links then keep Magento's path and take that base instead of Magento's own
 * link base. Image URLs never go through it; media stays on Magento's host.
 */
class StorefrontUrl
{
    /** A backend secret key segment: Magento signs admin URLs with a 64-hex hash. */
    private const SECRET_KEY_PATTERN = '#/key/[0-9a-f]{32,}(/|$)#i';

    public const XML_PATH_STOREFRONT_BASE_URL = 'emporiqa/storefront/base_url';

    /** Magento's own route for a product without a URL rewrite; no other frontend serves it. */
    private const TECHNICAL_PRODUCT_PATH = '#^(index\.php/)?catalog/product/view/#i';

    private ?string $adminFrontName = null;

    public function __construct(
        private ProductUrl $productUrl,
        private FrontNameResolver $frontNameResolver,
        private LoggerInterface $logger,
        private ScopeConfigInterface $scopeConfig,
        private StoreManagerInterface $storeManager,
    ) {}

    /**
     * The product's storefront URL in the store view it was loaded for, or
     * null when no safe URL could be built.
     */
    public function productUrl(Product $product): ?string
    {
        try {
            $url = (string) $this->productUrl->getProductUrl($product);
        } catch (\Throwable $e) {
            $this->logger->error('Emporiqa: could not build the storefront product URL', [
                'product_id' => $product->getId(),
                'store_id' => $product->getData('store_id'),
                'error' => $e->getMessage(),
            ]);
            return null;
        }

        $context = ['product_id' => $product->getId(), 'store_id' => $product->getData('store_id')];
        $url = $this->guard($url, $context);
        if ($url === null) {
            return null;
        }

        return $this->rebase($url, (int) $product->getData('store_id'), $context);
    }

    /**
     * A CMS page's storefront URL: the store view's Storefront base URL when
     * one is set, else Magento's link base, plus the page identifier.
     *
     * @param array<string, mixed> $context
     */
    public function pageUrl(int $storeId, string $identifier, array $context = []): ?string
    {
        $base = $this->storefrontBaseUrl($storeId);
        if ($base === null) {
            $base = rtrim((string) $this->storeManager->getStore($storeId)->getBaseUrl(), '/') . '/';
        }

        return $this->guard($base . ltrim($identifier, '/'), $context);
    }

    /**
     * The Storefront base URL set for this store view, always ending in "/",
     * or null when none is set (Magento renders the storefront itself).
     */
    public function storefrontBaseUrl(int $storeId): ?string
    {
        $value = trim((string) $this->scopeConfig->getValue(
            self::XML_PATH_STOREFRONT_BASE_URL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));

        return $value === '' ? null : rtrim($value, '/') . '/';
    }

    /**
     * Move a storefront URL Magento built onto the store view's Storefront
     * base URL, keeping the path (url key, suffix, category path). Unchanged
     * when no base URL is set. Null for a URL only Magento can serve.
     *
     * @param array<string, mixed> $context
     */
    public function rebase(string $url, int $storeId, array $context = []): ?string
    {
        $base = $this->storefrontBaseUrl($storeId);
        if ($base === null) {
            return $url;
        }

        $path = $this->pathBelowLinkBase($url, $storeId);
        $query = '';
        $queryPos = strpos($path, '?');
        if ($queryPos !== false) {
            $query = $this->storefrontQuery(substr($path, $queryPos + 1));
            $path = substr($path, 0, $queryPos);
        }

        if (preg_match(self::TECHNICAL_PRODUCT_PATH, $path) === 1) {
            // No URL rewrite: /catalog/product/view/id/N/ exists only on Magento's own storefront.
            $this->logger->warning('Emporiqa: no storefront link for a product without a URL rewrite', $context + [
                'path_head' => mb_substr($path, 0, 40),
            ]);
            return null;
        }

        return $base . $path . ($query !== '' ? '?' . $query : '');
    }

    /**
     * The part of $url below the store view's link base (store code and
     * index.php included in the base), or below the host when it was built
     * on another base.
     */
    private function pathBelowLinkBase(string $url, int $storeId): string
    {
        try {
            $store = $this->storeManager->getStore($storeId);
            $bases = [
                (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true),
                (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, false),
            ];
        } catch (\Throwable $e) {
            $bases = [];
        }
        foreach ($bases as $linkBase) {
            $linkBase = rtrim($linkBase, '/') . '/';
            if ($linkBase !== '/' && stripos($url, $linkBase) === 0) {
                return substr($url, strlen($linkBase));
            }
        }

        $origin = preg_match('#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', $url, $m) === 1 ? $m[0] : '';
        return ltrim(substr($url, strlen($origin)), '/');
    }

    /** The query without Magento's store switcher parameters, which another frontend does not know. */
    private function storefrontQuery(string $query): string
    {
        $kept = array_filter(
            explode('&', $query),
            static fn (string $pair): bool => $pair !== ''
                && !in_array(strtolower(explode('=', $pair, 2)[0]), ['___store', '___from_store', 'sid'], true)
        );

        return implode('&', $kept);
    }

    /**
     * Return $url when it is safe to show a shopper, null (and a log line)
     * when it points into the admin.
     *
     * @param array<string, mixed> $context
     */
    public function guard(string $url, array $context = []): ?string
    {
        if ($url === '') {
            return null;
        }
        if (!$this->isAdminUrl($url)) {
            return $url;
        }

        // Log the path only: the full URL carries the admin secret key.
        $this->logger->error('Emporiqa: dropped an admin URL from the sync payload', $context + [
            'path_head' => mb_substr((string) parse_url($url, PHP_URL_PATH), 0, 40),
        ]);
        return null;
    }

    public function isAdminUrl(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match(self::SECRET_KEY_PATTERN, $path) === 1) {
            return true;
        }

        $frontName = $this->getAdminFrontName();
        if ($frontName === '') {
            return false;
        }
        foreach (explode('/', trim($path, '/')) as $segment) {
            if (strcasecmp($segment, $frontName) === 0) {
                return true;
            }
        }
        return false;
    }

    private function getAdminFrontName(): string
    {
        if ($this->adminFrontName === null) {
            try {
                $this->adminFrontName = trim((string) $this->frontNameResolver->getFrontName(), '/');
            } catch (\Throwable $e) {
                $this->adminFrontName = '';
            }
        }
        return $this->adminFrontName;
    }
}
