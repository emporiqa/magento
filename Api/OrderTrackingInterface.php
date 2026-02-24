<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Api;

interface OrderTrackingInterface
{
    /**
     * Track an order by identifier with HMAC signature verification.
     *
     * @return mixed[]
     */
    public function track(): array;
}
