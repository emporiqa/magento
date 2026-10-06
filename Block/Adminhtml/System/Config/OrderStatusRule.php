<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml\System\Config;

use Emporiqa\ChatAssistant\Model\ConnectService;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * The Order status ready-made rule: the address to copy into the rule in
 * Emporiqa, whether the rule is on, and the link to add or test it there.
 */
class OrderStatusRule extends Field
{
    public function __construct(
        Context $context,
        private ConnectService $connectService,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        $escaper = $this->_escaper;
        $address = $this->connectService->actionsBaseUrl();
        $live = in_array('order_status', $this->connectService->getRulesStatus()['live'], true);
        $openUrl = $this->connectService->baseUrl() . '/platform/rules/?add=order_status';

        $element->setData('value', $address);
        $element->setReadonly(true);
        // Shown, not a setting: no name, so Save does not store it.
        $element->setData('name', '');
        $elementId = $element->getHtmlId();
        $btnId = $elementId . '_copy_btn';

        $html = '<div style="display: flex; align-items: center;">'
            . $element->getElementHtml()
            . '<button type="button" id="' . $escaper->escapeHtmlAttr($btnId) . '" class="action-default scalable" style="margin-left: 8px;">'
            . '<span>' . $escaper->escapeHtml((string) __('Copy')) . '</span></button>'
            . '</div>';

        if ($address === '') {
            $html .= '<p class="note"><span>' . $escaper->escapeHtml((string) __(
                'Magento builds this store\'s links with http://, and Emporiqa only calls https:// addresses. Set the Secure Base URL and Use Secure URLs on Storefront under Stores > Configuration > General > Web.'
            )) . '</span></p>';
        } else {
            $html .= '<p class="note"><span>' . $escaper->escapeHtml((string) __(
                'Emporiqa fills this in for you when you add the Order status rule. If it ever asks for the address, use this one.'
            )) . '</span></p>';
        }

        $html .= '<p style="margin-top: 12px;"><strong>' . $escaper->escapeHtml((string) __('Order status')) . ':</strong> '
            . $escaper->escapeHtml((string) ($live ? __('On') : __('Not added')))
            . ' &mdash; <a href="' . $escaper->escapeUrl($openUrl) . '" target="_blank" rel="noopener noreferrer">'
            . $escaper->escapeHtml((string) __('Open in Emporiqa')) . '</a></p>'
            . '<p class="note"><span>' . $escaper->escapeHtml((string) __(
                'Answers "Where is my order?" from your Magento orders. A shopper signed in to your store only gives the order number; a guest also gives the email used for the order. On and Not added show what Emporiqa said at your last connect or Test Connection (Emporiqa > Dashboard); run it again after changing the rule.'
            )) . '</span></p>';

        if ($live) {
            $html .= '<p class="message message-notice" style="margin-top: 12px;">' . $escaper->escapeHtml((string) __(
                'The Order status rule is on, so the Order Tracking URL above is no longer needed. Remove it in your Emporiqa dashboard (Settings > Integration > For your developer > Order tracking API URL).'
            )) . '</p>';
        }

        $btn = $escaper->escapeJs($btnId);
        $input = $escaper->escapeJs($elementId);
        $copied = $escaper->escapeJs((string) __('Copied!'));
        $copy = $escaper->escapeJs((string) __('Copy'));

        return $html . <<<SCRIPT
        <script>
        (function () {
            var btn = document.getElementById('{$btn}');
            var input = document.getElementById('{$input}');
            if (!btn || !input) return;
            btn.addEventListener('click', function () {
                var span = btn.querySelector('span');
                function done() {
                    span.textContent = '{$copied}';
                    setTimeout(function () { span.textContent = '{$copy}'; }, 2000);
                }
                if (navigator.clipboard && window.isSecureContext) {
                    navigator.clipboard.writeText(input.value).then(done);
                } else {
                    input.select();
                    document.execCommand('copy');
                    done();
                }
            });
        })();
        </script>
        SCRIPT;
    }
}
