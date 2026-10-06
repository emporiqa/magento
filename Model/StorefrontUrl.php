<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Url as ProductUrl;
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
 */
class StorefrontUrl
{
    /** A backend secret key segment: Magento signs admin URLs with a 64-hex hash. */
    private const SECRET_KEY_PATTERN = '#/key/[0-9a-f]{32,}(/|$)#i';

    private ?string $adminFrontName = null;

    public function __construct(
        private ProductUrl $productUrl,
        private FrontNameResolver $frontNameResolver,
        private LoggerInterface $logger,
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

        return $this->guard($url, ['product_id' => $product->getId(), 'store_id' => $product->getData('store_id')]);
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
