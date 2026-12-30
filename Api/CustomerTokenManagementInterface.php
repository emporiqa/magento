<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Api;

/**
 * POST /rest/V1/emporiqa/token: the signed customer token for a storefront
 * Magento does not render. The storefront controller Controller\Token\Index
 * answers the same from the shopper's session.
 */
interface CustomerTokenManagementInterface
{
    /**
     * The token of the customer who is signed in, empty for anyone else.
     *
     * @param int $customerId
     * @return \Emporiqa\ChatAssistant\Api\Data\CustomerTokenInterface
     */
    public function create(int $customerId): Data\CustomerTokenInterface;
}
