<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Block;

use Emporiqa\ChatAssistant\Block\Widget;
use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class WidgetTest extends TestCase
{
    /**
     * A store view that is not ticked is neither synced nor offered: its pages show no chat.
     */
    public function testUntickedStoreViewShowsNoWidget(): void
    {
        $this->assertFalse($this->widgetForStoreView(2, [1, 3])->isEnabled());
    }

    public function testTickedStoreViewShowsTheWidget(): void
    {
        $this->assertTrue($this->widgetForStoreView(3, [1, 3])->isEnabled());
    }

    /**
     * The cart script sends the session cookie with a same-origin fetch, so its address must not
     * carry a scheme or host: an HTTP page calling the HTTPS secure base would be cross-origin.
     */
    public function testCartAddressIsAPathOnThePageOrigin(): void
    {
        $config = $this->configJson($this->widgetWithUrls('https://secure.shop.test/', 'default'));

        $this->assertSame('/rest/default/V1/emporiqa/cart', $config['cartApiBaseUrl']);
    }

    public function testCartAddressKeepsTheBasePathOfAShopInASubdirectory(): void
    {
        $config = $this->configJson($this->widgetWithUrls('https://shop.test/magento/', 'de'));

        $this->assertSame('/magento/rest/de/V1/emporiqa/cart', $config['cartApiBaseUrl']);
    }

    public function testTokenAddressIsAPathOnThePageOrigin(): void
    {
        $widget = $this->widgetWithUrls('https://shop.test/', 'default', 'https://shop.test/index.php/de/emporiqa/token/');

        $this->assertSame('/index.php/de/emporiqa/token/', $this->configJson($widget)['tokenUrl']);
    }

    /**
     * HTTP and HTTPS pages get their own cached widget: the script URLs carry the scheme.
     */
    public function testHttpAndHttpsPagesCacheTheWidgetSeparately(): void
    {
        $this->assertNotSame(
            $this->widgetWithUrls('https://shop.test/', 'default', 'https://shop.test/emporiqa/token/', false)->getCacheKeyInfo(),
            $this->widgetWithUrls('https://shop.test/', 'default', 'https://shop.test/emporiqa/token/', true)->getCacheKeyInfo()
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function configJson(Widget $widget): array
    {
        return json_decode($widget->getWidgetConfigJson(), true, 8, JSON_THROW_ON_ERROR);
    }

    private function widgetWithUrls(
        string $secureWebBase,
        string $storeCode,
        string $tokenUrl = 'https://shop.test/emporiqa/token/',
        bool $secureRequest = true
    ): Widget {
        $request = $this->createMock(\Magento\Framework\App\RequestInterface::class);
        $request->method('isSecure')->willReturn($secureRequest);

        $store = $this->getMockBuilder(\Magento\Store\Model\Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getCode', 'getBaseUrl', 'getCurrentCurrencyCode'])
            ->getMock();
        $store->method('getId')->willReturn(1);
        $store->method('getCode')->willReturn($storeCode);
        $store->method('getCurrentCurrencyCode')->willReturn('EUR');
        $store->method('getBaseUrl')->willReturnCallback(
            static fn (string $type = UrlInterface::URL_TYPE_LINK, $secure = null): string => $secure === true
                ? $secureWebBase
                : str_replace('https://', 'http://', $secureWebBase)
        );
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getUrl')->willReturn($tokenUrl);

        $config = $this->createMock(Config::class);
        $config->method('getStoreId')->willReturn('store-1');
        $config->method('getWidgetBaseUrl')->willReturn('https://emporiqa.test/widget/');
        $config->method('getLanguageCode')->willReturn('en');
        $config->method('getChannel')->willReturn('');

        $objectManager = new ObjectManager($this);
        $context = $objectManager->getObject(
            Context::class,
            ['storeManager' => $storeManager, 'urlBuilder' => $urlBuilder, 'request' => $request]
        );

        return $objectManager->getObject(Widget::class, ['context' => $context, 'config' => $config]);
    }

    /**
     * @param int[] $enabledStoreViews
     */
    private function widgetForStoreView(int $storeViewId, array $enabledStoreViews): Widget
    {
        $store = $this->createMock(StoreInterface::class);
        $store->method('getId')->willReturn($storeViewId);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getEnabledStoreViewIds')->willReturn($enabledStoreViews);

        $objectManager = new ObjectManager($this);
        $context = $objectManager->getObject(Context::class, ['storeManager' => $storeManager]);

        return $objectManager->getObject(Widget::class, ['context' => $context, 'config' => $config]);
    }
}
