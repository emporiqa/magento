<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Emporiqa\ChatAssistant\Api\ActionsInterface;
use Magento\Framework\Webapi\Exception as WebapiException;

/**
 * Reached only if RestRequestProcessor is not in the REST processor pool
 * (etc/webapi_rest/di.xml): then the answer could not be sent byte for byte,
 * so none is sent.
 */
class RestActions implements ActionsInterface
{
    public function verify(): string
    {
        throw $this->unavailable();
    }

    public function orderStatus(): string
    {
        throw $this->unavailable();
    }

    public function customerPrices(): string
    {
        throw $this->unavailable();
    }

    public function customerInfo(): string
    {
        throw $this->unavailable();
    }

    /**
     * @inheritDoc
     */
    public function ordersByEmail(): string
    {
        throw $this->unavailable();
    }

    private function unavailable(): WebapiException
    {
        return new WebapiException(__('Service unavailable.'), 0, WebapiException::HTTP_INTERNAL_ERROR);
    }
}
