<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Data;

use Emporiqa\ChatAssistant\Api\Data\CustomerTokenInterface;

class CustomerToken implements CustomerTokenInterface
{
    public function __construct(private string $token) {}

    public function getToken(): string
    {
        return $this->token;
    }
}
