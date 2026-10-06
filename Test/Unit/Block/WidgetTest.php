<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Block;

use Emporiqa\ChatAssistant\Block\Widget;
use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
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
