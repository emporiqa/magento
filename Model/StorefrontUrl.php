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
 * link base, and so do links to Magento's pages typed into product texts,
 * specs and CMS pages. Image URLs never go through it; media stays on
 * Magento's host.
 */
class StorefrontUrl
{
    /** A backend secret key segment: Magento signs admin URLs with a 64-hex hash. */
    private const SECRET_KEY_PATTERN = '#/key/[0-9a-f]{32,}(/|$)#i';

    public const XML_PATH_STOREFRONT_BASE_URL = 'emporiqa/storefront/base_url';

    /** Magento's own route for a product without a URL rewrite; no other frontend serves it. */
    private const TECHNICAL_PRODUCT_PATH = '#^(index\.php/)?catalog/product/view/#i';

    /**
     * The rest of a tag after its name. A quoted value may hold ">"; the second
     * branch is for a quote that is never closed. Neither goes back or runs past
     * the next "<" outside quotes, so broken HTML takes no longer than clean HTML.
     */
    public const TAG_REST = '(?:(?:[^<>=]++|=\s*+(?:"[^"]*+"|\'[^\']*+\')?+)*+|[^<>]*+)>';

    /** One attribute with its value; reading all of them skips an "href=" inside a title. */
    private const TAG_ATTRIBUTE = '#(?<=[\s"\'])([^\s=<>"\']++)\s*+=\s*+("[^"]*+"|\'[^\']*+\'|[^\s>]++)#';

    private ?string $adminFrontName = null;

    /** @var array<string, true> Warnings about texts that are already in the log */
    private array $loggedTexts = [];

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
     * The address a link typed into a text has outside its page.
     *
     * One to a page of this Magento follows the product links to the
     * Storefront base URL; files and other sites' links stay. Null when it
     * leads nowhere a shopper can go (an anchor, a script, the admin).
     *
     * @param string $href
     * @param int $storeId
     * @param array<string, mixed> $context For the log
     * @return string|null
     */
    public function typedUrl(string $href, int $storeId, array $context = []): ?string
    {
        if ($href === '' || preg_match('/^(#|javascript:|data:|\{\{)/i', $href) === 1) {
            return null;
        }
        if (preg_match('/^(?!https?:)[a-z][a-z0-9+.-]*:/i', $href) === 1) {
            return $href;
        }

        $url = $this->absoluteUrl($href, $storeId);
        if ($this->isTypedAdminUrl($url)) {
            $this->warnOncePerText(
                'Emporiqa: a text links to the admin; the link was sent without its address',
                $url,
                $context
            );
            return null;
        }
        $base = $this->storefrontBaseUrl($storeId);
        if ($base === null
            || $this->isOnStorefront($url, $base, $storeId)
            || !$this->isMagentoPage($url, $storeId)
        ) {
            return $url;
        }
        if (preg_match(self::TECHNICAL_PRODUCT_PATH, $this->pathBelowLinkBase($url, $storeId)) === 1) {
            $this->warnOncePerText(
                'Emporiqa: a text links to a product by ID, not by URL key; the link was sent without its address',
                $url,
                $context
            );
            return null;
        }

        return $this->rebase($url, $storeId, $context);
    }

    /**
     * HTML whose links have their typedUrl().
     *
     * Unchanged without a Storefront base URL: its relative links then work
     * from the text's own page.
     *
     * @param string $html
     * @param int $storeId
     * @param array<string, mixed> $context For the log
     * @return string
     */
    public function typedLinks(string $html, int $storeId, array $context = []): string
    {
        if ($this->storefrontBaseUrl($storeId) === null) {
            return $html;
        }

        $replaceHref = function (array $attribute) use ($storeId, $context): string {
            if (strcasecmp($attribute[1], 'href') !== 0) {
                return $attribute[0];
            }
            $url = $this->typedUrl($this->attributeValue($attribute[2]), $storeId, $context);

            return $url === null ? '' : 'href="' . str_replace(['&', '"'], ['&amp;', '&quot;'], $url) . '"';
        };

        return preg_replace_callback(
            '#<a\s' . self::TAG_REST . '#i',
            fn (array $tag): string => preg_replace_callback(self::TAG_ATTRIBUTE, $replaceHref, $tag[0]) ?? $tag[0],
            $html
        ) ?? $html;
    }

    /**
     * The address in a link's opening tag, as typed; empty when it has none.
     *
     * @param string $tag
     * @return string
     */
    public function hrefOf(string $tag): string
    {
        preg_match_all(self::TAG_ATTRIBUTE, $tag, $attributes, PREG_SET_ORDER);
        foreach ($attributes as [, $name, $value]) {
            if (strcasecmp($name, 'href') === 0) {
                return $this->attributeValue($value);
            }
        }

        return '';
    }

    private function attributeValue(string $quoted): string
    {
        return html_entity_decode(trim($quoted, "\"' \t\r\n"), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Whether a typed link leads into this Magento's admin.
     *
     * Other sites have folders named like the admin path too; their links are kept.
     *
     * @param string $url
     * @return bool
     */
    private function isTypedAdminUrl(string $url): bool
    {
        if (!$this->isAdminUrl($url)) {
            return false;
        }
        if (preg_match(self::SECRET_KEY_PATTERN, (string) parse_url($url, PHP_URL_PATH)) === 1) {
            return true;
        }

        $host = (string) parse_url($url, PHP_URL_HOST);
        // Store 0 is the admin, which can have its own domain.
        foreach ($this->storeManager->getStores(true) as $store) {
            foreach ([true, false] as $isSecure) {
                $baseUrl = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB, $isSecure);
                if (strcasecmp((string) parse_url($baseUrl, PHP_URL_HOST), $host) === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A product's texts are read again for each variation and store view.
     *
     * @param string $message
     * @param string $url
     * @param array<string, mixed> $context
     * @return void
     */
    private function warnOncePerText(string $message, string $url, array $context): void
    {
        $key = $message . implode('|', array_diff_key($context, ['store_id' => 0]));
        if (isset($this->loggedTexts[$key])) {
            return;
        }
        $this->loggedTexts[$key] = true;
        $this->logger->warning(
            $message,
            $context + ['path_head' => mb_substr((string) parse_url($url, PHP_URL_PATH), 0, 40)]
        );
    }

    private function absoluteUrl(string $href, int $storeId): string
    {
        if (str_starts_with($href, '//')) {
            return 'https:' . $href;
        }
        if (preg_match('/^https?:/i', $href) === 1) {
            return $href;
        }
        $base = (string) $this->storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_WEB);
        if ($href[0] === '/') {
            $base = (string) preg_replace('#^([a-z]+://[^/]+).*$#i', '$1', $base);
        }

        return rtrim($base, '/') . '/' . ltrim((string) preg_replace('#^(\.{1,2}/)+#', '', $href), '/');
    }

    /**
     * Whether a link already has the Storefront base URL, which can be a path
     * on Magento's own host. Not when Magento itself is below that base (in a
     * subdirectory, or with a store code) and the link is Magento's.
     */
    private function isOnStorefront(string $url, string $base, int $storeId): bool
    {
        [$address, $base, $linkBase] = preg_replace('#^https?://|[?\#].*$#is', '', [
            $url,
            $base,
            (string) $this->storeManager->getStore($storeId)->getBaseUrl(UrlInterface::URL_TYPE_LINK),
        ]);
        $isBelow = static fn (string $path, string $parent): bool
            => stripos(rtrim($path, '/') . '/', rtrim($parent, '/') . '/') === 0;

        return $isBelow($address, $base) && !($isBelow($linkBase, $base) && $isBelow($address, $linkBase));
    }

    /**
     * Whether a link is to a page of this Magento, not to one of its files, which no other frontend serves.
     *
     * @param string $url
     * @param int $storeId
     * @return bool
     */
    private function isMagentoPage(string $url, int $storeId): bool
    {
        $store = $this->storeManager->getStore($storeId);
        [$address, $web, $media] = preg_replace('#^https?://|[?\#].*$#is', '', [
            $url,
            (string) $store->getBaseUrl(UrlInterface::URL_TYPE_WEB),
            (string) $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA),
        ]);
        $host = explode('/', $web)[0];
        if (stripos("$address/", "$host/") !== 0 || stripos($address, $media) === 0) {
            return false;
        }
        $path = ltrim(substr($address, strlen(stripos($address, $web) === 0 ? $web : $host)), '/');

        // A file extension has a letter: "pump-2.5" is a page.
        return preg_match(
            '#^(pub/)?(media|static)/|(^|/)downloadable/(download|customer)/|\.(?!html?$)\d*[a-z]\w*$#i',
            $path
        ) !== 1;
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
            // Without the scheme: an "http://" link is often older than the shop's HTTPS.
            $linkBase = preg_replace('#^https?:#i', '', rtrim($linkBase, '/') . '/');
            $address = preg_replace('#^https?:#i', '', $url);
            if ($linkBase !== '/' && stripos($address, $linkBase) === 0) {
                return substr($address, strlen($linkBase));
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
