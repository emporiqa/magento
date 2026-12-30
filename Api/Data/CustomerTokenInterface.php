<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Api\Data;

interface CustomerTokenInterface
{
    /**
     * Get the signed token, or '' when there is none.
     *
     * @return string
     */
    public function getToken(): string;
}
