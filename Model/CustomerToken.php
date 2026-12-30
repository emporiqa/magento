<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

/**
 * Signs the chat's customer token for the storefront controller and the REST
 * route. Callers take the customer id from Magento, never from the request.
 */
class CustomerToken
{
    public function __construct(private Config $config) {}

    /** @return string '' while the module is not connected */
    public function sign(string $customerId): string
    {
        $secret = $this->config->getWebhookSecret();
        $storeId = $this->config->getStoreId();
        if ($secret === '' || $storeId === '') {
            return '';
        }

        return Signature::userToken($customerId, $secret, $storeId);
    }
}
