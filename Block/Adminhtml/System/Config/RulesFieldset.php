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
 * The "Ready-made rules" group, shown only once Emporiqa has said (at
 * connect or Test connection) that this store has them.
 */
class RulesFieldset extends Fieldset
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
        if (!$this->emporiqaConfig->isEnabled() || !$this->connectService->getRulesStatus()['available']) {
            return '';
        }

        return parent::render($element);
    }
}
