<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Action;

use Emporiqa\ChatAssistant\Model\Actions\ActionEndpoint;
use Emporiqa\ChatAssistant\Model\Actions\HttpAnswer;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;

/**
 * What a signed-in customer pays (the customer_prices action).
 * Server to server, signed (Model/Actions/ActionEndpoint); GET answers 405.
 */
class Customerprices implements HttpPostActionInterface, HttpGetActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private HttpAnswer $httpAnswer,
    ) {}

    public function execute(): Raw
    {
        return $this->httpAnswer->answer(ActionEndpoint::KEY_CUSTOMER_PRICES);
    }

    /** Signed by Emporiqa's secret, not a form key. */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
