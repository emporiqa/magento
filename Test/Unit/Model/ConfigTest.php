<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class ConfigTest extends TestCase
{
    private Config $config;
    private ScopeConfigInterface&MockObject $scopeConfig;
    private StoreManagerInterface&MockObject $storeManager;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->storeManager = $this->createMock(StoreManagerInterface::class);

        // Default website
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn('base');
        $this->storeManager->method('getWebsites')->willReturn([1 => $website]);

        $this->config = new Config(
            $this->scopeConfig,
            $this->storeManager,
        );
    }

    public function testIsEnabled(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('emporiqa/general/enabled')
            ->willReturn(true);

        $this->assertTrue($this->config->isEnabled());
    }

    public function testIsDisabled(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('emporiqa/general/enabled')
            ->willReturn(false);

        $this->assertFalse($this->config->isEnabled());
    }

    public function testGetStoreId(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/general/store_id')
            ->willReturn('store-123');

        $this->assertEquals('store-123', $this->config->getStoreId());
    }

    public function testGetWebhookUrl(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/advanced/webhook_url')
            ->willReturn('https://emporiqa.com/webhooks/sync');

        $this->assertEquals('https://emporiqa.com/webhooks/sync', $this->config->getWebhookUrl());
    }

    public function testGetWebhookSecret(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/general/webhook_secret')
            ->willReturn('secret-123');

        $this->assertEquals('secret-123', $this->config->getWebhookSecret());
    }

    public function testGetEnabledStoreViewIds(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/general/enabled_store_views')
            ->willReturn('1,2,3');

        $this->assertEquals([1, 2, 3], $this->config->getEnabledStoreViewIds());
    }

    public function testGetEnabledStoreViewIdsEmpty(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/general/enabled_store_views')
            ->willReturn('');

        $this->assertEquals([], $this->config->getEnabledStoreViewIds());
    }

    public function testGetBatchSizeDefault(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/advanced/batch_size')
            ->willReturn(null);

        $this->assertEquals(50, $this->config->getBatchSize());
    }

    public function testGetBatchSizeCustom(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/advanced/batch_size')
            ->willReturn('100');

        $this->assertEquals(100, $this->config->getBatchSize());
    }

    public function testGetBatchSizeCappedAt500(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/advanced/batch_size')
            ->willReturn('9999');

        $this->assertEquals(500, $this->config->getBatchSize());
    }

    public function testGetLanguageCode(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturnCallback(function (string $path, ?string $scopeType = null, ?string $scopeCode = null) {
                if ($path === 'general/locale/code') {
                    return match ($scopeCode) {
                        1 => 'en_US',
                        2 => 'de_DE',
                        3 => 'pt_BR',
                        default => 'en_US',
                    };
                }
                return null;
            });

        $this->assertEquals('en-us', $this->config->getLanguageCode(1));
        $this->assertEquals('de-de', $this->config->getLanguageCode(2));
        $this->assertEquals('pt-br', $this->config->getLanguageCode(3));
    }

    public function testGetLanguageCodeEmptyLocaleFallback(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturn(null);

        $this->assertEquals('en', $this->config->getLanguageCode(99));
    }

    public function testGetChannelReturnsWebsiteCode(): void
    {
        $website = $this->createMock(WebsiteInterface::class);
        $website->method('getCode')->willReturn('base');

        $store = $this->getMockBuilder(\Magento\Store\Model\Store::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getWebsite'])
            ->getMock();
        $store->method('getWebsite')->willReturn($website);
        $this->storeManager->method('getStore')->willReturn($store);

        $this->assertEquals('base', $this->config->getChannel());
        $this->assertEquals('base', $this->config->getChannel(1));
    }

    public function testGetWidgetBaseUrl(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/advanced/webhook_url')
            ->willReturn('https://emporiqa.com/webhooks/sync');

        $this->assertEquals('https://emporiqa.com/chat/embed/', $this->config->getWidgetBaseUrl());
    }

    public function testGetWebhookEndpoint(): void
    {
        $this->scopeConfig->method('getValue')
            ->willReturnCallback(function (string $path) {
                return match ($path) {
                    'emporiqa/advanced/webhook_url' => 'https://emporiqa.com/webhooks/sync',
                    'emporiqa/general/store_id' => 'store-abc',
                    default => null,
                };
            });

        $this->assertEquals(
            'https://emporiqa.com/webhooks/sync/store-abc/',
            $this->config->getWebhookEndpoint()
        );
    }

    public function testIsOrderTrackingEnabled(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('emporiqa/order_tracking/enabled')
            ->willReturn(true);

        $this->assertTrue($this->config->isOrderTrackingEnabled());
    }

    public function testIsOrderTrackingDisabled(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('emporiqa/order_tracking/enabled')
            ->willReturn(false);

        $this->assertFalse($this->config->isOrderTrackingEnabled());
    }

    public function testIsOrderTrackingEmailRequired(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('emporiqa/order_tracking/require_email')
            ->willReturn(true);

        $this->assertTrue($this->config->isOrderTrackingEmailRequired());
    }

    public function testIsOrderTrackingEmailNotRequired(): void
    {
        $this->scopeConfig->method('isSetFlag')
            ->with('emporiqa/order_tracking/require_email')
            ->willReturn(false);

        $this->assertFalse($this->config->isOrderTrackingEmailRequired());
    }

    public function testGetBrandAttribute(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/sync/brand_attribute')
            ->willReturn('manufacturer');

        $this->assertEquals('manufacturer', $this->config->getBrandAttribute());
    }

    public function testGetBrandAttributeEmpty(): void
    {
        $this->scopeConfig->method('getValue')
            ->with('emporiqa/sync/brand_attribute')
            ->willReturn(null);

        $this->assertEquals('', $this->config->getBrandAttribute());
    }
}
