<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Block\Adminhtml\System\Config;

use Emporiqa\ChatAssistant\Block\Adminhtml\System\Config\PageSnippet;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Data\Form;
use Magento\Framework\Data\Form\Element\CollectionFactory;
use Magento\Framework\Data\Form\Element\Factory;
use Magento\Framework\Data\Form\Element\Text;
use Magento\Framework\Escaper;
use Magento\Framework\Math\Random;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\ZendEscaper;
use PHPUnit\Framework\TestCase;

class PageSnippetTest extends TestCase
{
    /**
     * The same three snippets the other Emporiqa plugins offer; the embed script acts on them.
     */
    public function testEachFieldShowsItsSnippet(): void
    {
        foreach (PageSnippet::SNIPPETS as $fieldId => $snippet) {
            $html = $this->render($fieldId);

            $this->assertStringContainsString('value="' . htmlspecialchars($snippet, ENT_QUOTES) . '"', $html);
        }
    }

    /**
     * A snippet is shown, not a setting: Save must not store it, and the merchant cannot edit it.
     */
    public function testSnippetIsReadOnlyAndNotSaved(): void
    {
        $html = $this->render('chat_page');

        $this->assertStringContainsString('readonly', $html);
        $this->assertStringNotContainsString('name="groups', $html);
    }

    public function testCopyButtonPointsAtItsField(): void
    {
        $this->assertStringContainsString('data-emporiqa-copy="emporiqa_chat_on_pages_open_link"', $this->render('open_link'));
    }

    private function render(string $fieldId): string
    {
        $element = $this->getMockBuilder(Text::class)
            ->setConstructorArgs([
                $this->createMock(Factory::class),
                $this->createMock(CollectionFactory::class),
                new Escaper(),
                [],
                $this->createMock(SecureHtmlRenderer::class),
                $this->createMock(Random::class),
            ])
            ->onlyMethods(['getElements', 'getHtmlId', 'getForm'])
            ->getMock();
        $element->method('getElements')->willReturn([]);
        $element->method('getForm')->willReturn($this->createMock(Form::class));
        $element->method('getHtmlId')->willReturn('emporiqa_chat_on_pages_' . $fieldId);
        $element->addData([
            'name' => 'groups[chat_on_pages][fields][' . $fieldId . '][value]',
            'label' => 'Snippet',
            'field_config' => ['id' => $fieldId],
        ]);

        $objectManager = new ObjectManager($this);
        $escaper = new Escaper();
        $objectManager->setBackwardCompatibleProperty($escaper, 'escaper', new ZendEscaper());
        $context = $objectManager->getObject(Context::class, ['escaper' => $escaper]);
        $block = $objectManager->getObject(PageSnippet::class, ['context' => $context]);
        $method = new \ReflectionMethod($block, '_getElementHtml');
        $method->setAccessible(true);

        return (string) $method->invoke($block, $element);
    }
}
