<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml\System\Config;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Stops Chrome/Safari/Firefox from autofilling saved admin credentials into
 * the Store ID and Connection Secret fields. `new-password` is respected by
 * modern password managers even on non-password inputs.
 */
class NoAutocomplete extends Field
{
    protected function _getElementHtml(AbstractElement $element): string
    {
        $html = parent::_getElementHtml($element);
        // Magento's form element whitelist drops `autocomplete`, so inject it
        // into the rendered <input> tag directly.
        return preg_replace('/<input\b/', '<input autocomplete="new-password"', $html, 1);
    }
}
