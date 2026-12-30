<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Token;

use Emporiqa\ChatAssistant\Model\CustomerToken;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

/**
 * The signed customer token for the chat widget, {"token": "..."} for a
 * signed-in customer and "" otherwise. POST only and no-store, private, so
 * no page cache or proxy can hand one customer's token to another;
 * emporiqa-customer-token.js fetches it when the chat opens. No form key:
 * it changes nothing, and another site cannot read the answer.
 */
class Index implements HttpPostActionInterface, HttpGetActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private HttpRequest $request,
        private RawFactory $rawFactory,
        private CustomerSession $customerSession,
        private CustomerToken $customerToken,
    ) {}

    public function execute(): Raw
    {
        $isPost = $this->request->getMethod() === 'POST';
        $token = $isPost && $this->customerSession->isLoggedIn()
            ? $this->customerToken->sign((string) $this->customerSession->getCustomerId())
            : '';

        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($isPost ? 200 : 405);
        $result->setHeader('Content-Type', 'application/json', true);
        $result->setHeader('Cache-Control', 'no-store, private', true);
        $result->setHeader('Vary', 'Cookie', true);

        return $result->setContents((string) json_encode(['token' => $token]));
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
