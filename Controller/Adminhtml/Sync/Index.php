<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Sync;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\View\Result\PageFactory;

class Index extends Action
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::sync';

    public function __construct(
        Context $context,
        private PageFactory $resultPageFactory,
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu('Emporiqa_ChatAssistant::sync');
        $resultPage->getConfig()->getTitle()->prepend(__('Emporiqa Sync Dashboard'));
        return $resultPage;
    }
}
