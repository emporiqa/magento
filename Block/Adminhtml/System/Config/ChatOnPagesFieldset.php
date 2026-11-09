<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml\System\Config;

use Emporiqa\ChatAssistant\Model\Config as EmporiqaConfig;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Magento\Backend\Block\Context;
use Magento\Backend\Model\Auth\Session;
use Magento\Config\Block\System\Config\Form\Fieldset;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\View\Helper\Js;

/**
 * The "Put the chat on your pages" group, shown once the store is connected:
 * snippets the merchant pastes into pages, then where to paste them. The
 * module adds nothing to the storefront itself.
 */
class ChatOnPagesFieldset extends Fieldset
{
    public function __construct(
        Context $context,
        Session $authSession,
        Js $jsHelper,
        private EmporiqaConfig $emporiqaConfig,
        private ConnectService $connectService,
        array $data = [],
    ) {
        parent::__construct($context, $authSession, $jsHelper, $data);
    }

    public function render(AbstractElement $element): string
    {
        if (!$this->emporiqaConfig->isEnabled()) {
            return '';
        }

        return parent::render($element);
    }

    /**
     * Where to paste the snippets, below them, and the Copy buttons' script.
     *
     * @param AbstractElement $element
     * @return string
     */
    protected function _getFooterHtml($element)
    {
        $escaper = $this->_escaper;
        $securityUrl = $this->connectService->baseUrl() . '/platform/store-settings/?tab=security#allowed-domains';
        $copied = $escaper->escapeJs((string) __('Copied!'));
        $copy = $escaper->escapeJs((string) __('Copy'));

        $html = '<div class="emporiqa-chat-on-pages-help">'
            . '<p class="note"><span><strong>' . $escaper->escapeHtml((string) __('Where to paste it:')) . '</strong> '
            . $escaper->escapeHtml((string) __(
                'a Page Builder HTML Code element takes all three, in a CMS page, a CMS block or a product description. Without Page Builder, click Show / Hide Editor and paste into the HTML. For every product page, put it in a CMS block and add the block under Content > Widgets (type CMS Static Block, displayed on All Product Types).'
            )) . '</span></p>'
            . '<p class="note"><span>' . $escaper->escapeHtml((string) __(
                'Questions are sent straight away once your store is listed under Site lock in Emporiqa (Settings > Security); otherwise they are filled in for the shopper to send.'
            )) . ' <a href="' . $escaper->escapeUrl($securityUrl) . '" target="_blank" rel="noopener noreferrer">'
            . $escaper->escapeHtml((string) __('Open Security in Emporiqa')) . '</a></span></p>'
            . '<p><a href="https://emporiqa.com/docs/widget-embedding/#open-from-page" target="_blank" rel="noopener noreferrer">'
            . $escaper->escapeHtml((string) __('More options')) . '</a></p>'
            . '</div>';

        $help = $html . <<<SCRIPT
        <script>
        (function () {
            document.querySelectorAll('[data-emporiqa-copy]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var input = document.getElementById(btn.getAttribute('data-emporiqa-copy'));
                    var span = btn.querySelector('span');
                    if (!input) return;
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
            });
        })();
        </script>
        SCRIPT;

        // The help goes below the fields, after the table the parent closes.
        $close = '</tbody></table>';
        $footer = (string) parent::_getFooterHtml($element);
        $at = strpos($footer, $close);

        return $at === false
            ? $help . $footer
            : substr_replace($footer, $close . $help, $at, strlen($close));
    }
}
