<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml\System\Config;

use Emporiqa\ChatAssistant\Model\Config as EmporiqaConfig;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

class OrderTrackingUrl extends Field
{
    public function __construct(
        Context $context,
        private EmporiqaConfig $emporiqaConfig,
        private ConnectService $connectService,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Suppress the entire row (label + value) when the merchant hasn't
     * connected yet. The URL is meaningless without an Emporiqa dashboard
     * to paste it into; showing it pre-connection is just noise.
     */
    public function render(AbstractElement $element): string
    {
        if (!$this->emporiqaConfig->isEnabled()) {
            return '';
        }
        // Kept working for stores set up before 1.4.0; the Order status
        // rule replaces it where Emporiqa offers ready-made rules.
        if ($this->connectService->getRulesStatus()['available']) {
            $element->setData('label', (string) __('Order Tracking URL (old)'));
            $element->setData('comment', $this->_escaper->escapeHtml((string) __(
                'Kept so that stores set up before version 1.4.0 keep answering order questions. The Order status rule under Ready-made rules below replaces it. Once that rule is on, remove this address from your Emporiqa dashboard (Settings > Integration > For your developer > Order tracking API URL).'
            )));
        }
        return parent::render($element);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $defaultStore = $this->_storeManager->getDefaultStoreView();
        $baseUrl = $defaultStore ? $defaultStore->getBaseUrl() : $this->_storeManager->getStore()->getBaseUrl();
        $url = $baseUrl . 'rest/V1/emporiqa/order/tracking';

        $element->setData('value', $url);
        $element->setReadonly(true);
        $element->setData('css_class', 'emporiqa-readonly-url');

        $inputHtml = $element->getElementHtml();

        $elementId = $element->getHtmlId();
        $btnId = $elementId . '_copy_btn';

        $copyButton = '<button type="button" id="' . $btnId . '" '
            . 'class="action-default scalable" '
            . 'title="Copy to clipboard" '
            . 'style="margin-left: 8px;">'
            . '<span>Copy</span>'
            . '</button>';

        $script = <<<SCRIPT
        <script>
        (function() {
            var btn = document.getElementById('{$btnId}');
            var input = document.getElementById('{$elementId}');
            if (!btn || !input) return;
            btn.addEventListener('click', function() {
                var url = input.value;
                var span = btn.querySelector('span');
                function done() {
                    span.textContent = 'Copied!';
                    setTimeout(function() { span.textContent = 'Copy'; }, 2000);
                }
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(url).then(done);
                } else {
                    var t = document.createElement('textarea');
                    t.value = url;
                    t.style.position = 'fixed';
                    t.style.opacity = '0';
                    document.body.appendChild(t);
                    t.select();
                    document.execCommand('copy');
                    document.body.removeChild(t);
                    done();
                }
            });
        })();
        </script>
        SCRIPT;

        return '<div style="display: flex; align-items: center;">'
            . $inputHtml
            . $copyButton
            . '</div>'
            . $script;
    }
}
