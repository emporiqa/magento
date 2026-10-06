<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Sync;

use Emporiqa\ChatAssistant\Model\StorefrontCheck as Check;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

/**
 * The Sync Dashboard asks this after it has loaded, so a slow or silent
 * storefront never delays the page. Answers the cached check when there is one.
 */
class StorefrontCheck extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::sync';

    public function __construct(
        Context $context,
        private Check $check,
        private JsonFactory $jsonFactory,
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        try {
            $warnings = $this->check->warnings($this->check->result());
        } catch (\Throwable $e) {
            $warnings = [];
        }

        return $this->jsonFactory->create()->setData(['warnings' => $warnings]);
    }
}
