<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * A read-only snippet with a Copy button, under "Put the chat on your pages".
 * The field id in system.xml picks the snippet. The embed script on the
 * storefront acts on this markup; the module adds nothing to the pages.
 */
class PageSnippet extends Field
{
    public const SNIPPETS = [
        'question_link' => '<a href="#emporiqa=Is it waterproof?" class="emporiqa-ask">Is it waterproof?</a>',
        'open_link' => '<a href="#emporiqa" class="emporiqa-ask">Chat with us</a>',
        'chat_page' => '<div class="emporiqa-inline"></div>',
    ];

    protected function _getElementHtml(AbstractElement $element): string
    {
        $fieldId = (string) ($element->getData('field_config')['id'] ?? '');
        $element->setData('value', self::SNIPPETS[$fieldId] ?? '');
        $element->setReadonly(true);
        // Shown, not a setting: no name, so Save does not store it.
        $element->setData('name', '');

        $escaper = $this->_escaper;
        $label = (string) $element->getData('label');

        return '<div style="display: flex; align-items: center;">'
            . $element->getElementHtml()
            . '<button type="button" class="action-default scalable" style="margin-left: 8px;"'
            . ' data-emporiqa-copy="' . $escaper->escapeHtmlAttr($element->getHtmlId()) . '"'
            . ' aria-label="' . $escaper->escapeHtmlAttr((string) __('Copy %1', $label)) . '">'
            . '<span>' . $escaper->escapeHtml((string) __('Copy')) . '</span></button>'
            . '</div>';
    }
}
