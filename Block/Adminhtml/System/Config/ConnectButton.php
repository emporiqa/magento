<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Block\Adminhtml\System\Config;

use Emporiqa\ChatAssistant\Model\Config as EmporiqaConfig;
use Magento\Backend\Block\Template\Context;
use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;

/**
 * Custom field rendered at the top of the General config group. Shows
 * either the connected-state pill (with Reconnect affordance) or the
 * one-click Connect CTA with a 3-step expectation preview. The primary
 * onboarding surface for a fresh merchant lives on the dedicated
 * Welcome page (emporiqa/welcome/index); this block is the equivalent
 * affordance for merchants who land on Configuration directly.
 */
class ConnectButton extends Field
{
    /**
     * @var string
     */
    protected $_template = 'Emporiqa_ChatAssistant::system/config/connect_button.phtml';

    public function __construct(
        Context $context,
        private EmporiqaConfig $emporiqaConfig,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    protected function _getElementHtml(AbstractElement $element): string
    {
        return $this->_toHtml();
    }

    public function render(AbstractElement $element): string
    {
        $element->addClass('emporiqa-connect-row');
        return parent::render($element);
    }

    public function getConnectUrl(): string
    {
        return $this->getUrl('emporiqa/connect/initiate');
    }

    public function isConnected(): bool
    {
        return $this->emporiqaConfig->isEnabled();
    }

    public function getStoreIdMasked(): string
    {
        $storeId = (string) $this->emporiqaConfig->getStoreId();
        if ($storeId === '') {
            return '';
        }
        if (strlen($storeId) <= 8) {
            return $storeId;
        }
        return substr($storeId, 0, 4) . '…' . substr($storeId, -4);
    }

    public function getLastError(): string
    {
        return (string) $this->_scopeConfig->getValue('emporiqa/connect/last_error');
    }
}
