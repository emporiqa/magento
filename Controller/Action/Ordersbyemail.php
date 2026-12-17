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
 * The newest orders placed with one email address (the orders_by_email action).
 * Server to server, signed (Model/Actions/ActionEndpoint); GET answers 405.
 */
class Ordersbyemail implements HttpPostActionInterface, HttpGetActionInterface, CsrfAwareActionInterface
{
    /**
     * @param HttpAnswer $httpAnswer
     */
    public function __construct(
        private HttpAnswer $httpAnswer,
    ) {
    }

    /**
     * Answer the signed request.
     *
     * @return Raw
     */
    public function execute(): Raw
    {
        return $this->httpAnswer->answer(ActionEndpoint::KEY_ORDERS_BY_EMAIL);
    }

    /**
     * Signed by Emporiqa's secret, not a form key.
     *
     * @param RequestInterface $request
     * @return InvalidRequestException|null
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    /**
     * Signed by Emporiqa's secret, not a form key.
     *
     * @param RequestInterface $request
     * @return bool|null
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
