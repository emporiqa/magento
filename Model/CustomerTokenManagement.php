<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Emporiqa\ChatAssistant\Api\CustomerTokenManagementInterface;
use Emporiqa\ChatAssistant\Api\Data\CustomerTokenInterface;
use Emporiqa\ChatAssistant\Model\Data\CustomerToken as CustomerTokenData;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Webapi\Rest\Response;

class CustomerTokenManagement implements CustomerTokenManagementInterface
{
    public function __construct(
        private UserContextInterface $userContext,
        private CustomerToken $customerToken,
        private Response $response,
    ) {}

    /**
     * The route's "self" and forced %customer_id% are not enough: Magento lets
     * a full-access admin or integration token pass "self", and as it has no
     * customer id, a customer_id in the request body would arrive here.
     */
    public function create(int $customerId): CustomerTokenInterface
    {
        // Not every supported Magento version adds a no-store of its own to a REST answer.
        $this->response->setHeader('Cache-Control', 'no-store, private', true);

        $isSignedIn = $this->userContext->getUserType() === UserContextInterface::USER_TYPE_CUSTOMER
            && (int) $this->userContext->getUserId() === $customerId;

        return new CustomerTokenData($isSignedIn ? $this->customerToken->sign((string) $customerId) : '');
    }
}
