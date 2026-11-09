<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Block\Adminhtml\System\Config;

use Emporiqa\ChatAssistant\Block\Adminhtml\System\Config\ChatOnPagesFieldset;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Magento\Backend\Block\Context;
use Magento\Framework\Data\Form\Element\Fieldset as FieldsetElement;
use Magento\Framework\Escaper;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\TestCase;

class ChatOnPagesFieldsetTest extends TestCase
{
    /**
     * The snippets do nothing before the store is connected (no chat on the storefront yet).
     */
    public function testHiddenUntilConnected(): void
    {
        $element = $this->createMock(FieldsetElement::class);

        $this->assertSame('', $this->fieldset(false)->render($element));
    }

    /**
     * Where to paste goes below the snippets, outside the fields table, and links to Site lock.
     */
    public function testHelpFollowsTheFieldsTable(): void
    {
        $element = $this->getMockBuilder(FieldsetElement::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getElements', 'getHtmlId'])
            ->addMethods(['getIsNested'])
            ->getMock();
        $element->method('getElements')->willReturn([]);
        $element->method('getIsNested')->willReturn(false);
        $element->method('getHtmlId')->willReturn('emporiqa_chat_on_pages');

        $method = new \ReflectionMethod(ChatOnPagesFieldset::class, '_getFooterHtml');
        $method->setAccessible(true);
        $footer = (string) $method->invoke($this->fieldset(true), $element);

        $this->assertStringStartsWith('</tbody></table><div class="emporiqa-chat-on-pages-help">', $footer);
        $this->assertStringContainsString('https://emporiqa.test/platform/store-settings/?tab=security#allowed-domains', $footer);
        $this->assertStringContainsString('Page Builder HTML Code', $footer);
        $this->assertStringContainsString('</fieldset>', $footer);
    }

    private function fieldset(bool $connected): ChatOnPagesFieldset
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn($connected);
        $connect = $this->createMock(ConnectService::class);
        $connect->method('baseUrl')->willReturn('https://emporiqa.test');

        $objectManager = new ObjectManager($this);
        $context = $objectManager->getObject(Context::class, ['escaper' => new Escaper()]);

        return $objectManager->getObject(
            ChatOnPagesFieldset::class,
            ['context' => $context, 'emporiqaConfig' => $config, 'connectService' => $connect]
        );
    }
}
