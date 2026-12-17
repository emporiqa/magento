<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Api;

/**
 * The REST routes of the ready-made rule actions (etc/webapi.xml):
 * POST /rest/V1/emporiqa/action/{verify,orderstatus,customerprices,customerinfo,ordersbyemail}.
 *
 * Model\Actions\RestRequestProcessor answers them before Magento's own REST
 * processor would call these methods, because the signed body and its
 * X-Emporiqa-Response-Signature must leave byte for byte as ActionEndpoint
 * built them, and Magento's REST output serializer re-encodes every answer.
 * The methods only exist for the route declarations.
 */
interface ActionsInterface
{
    /**
     * Connect origin proof and signed endpoint challenge.
     *
     * @return string
     */
    public function verify(): string;

    /**
     * Order status lookup for the Order status rule.
     *
     * @return string
     */
    public function orderStatus(): string;

    /**
     * A signed-in customer's own prices.
     *
     * @return string
     */
    public function customerPrices(): string;

    /**
     * A signed-in customer's name, email and newest orders.
     *
     * @return string
     */
    public function customerInfo(): string;

    /**
     * The newest orders placed with one email address, for the store's team.
     *
     * @return string
     */
    public function ordersByEmail(): string;
}
