<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\CustomerData;

use Magento\Customer\CustomerData\SectionSourceInterface;
use Magento\Customer\Model\Session as CustomerSession;

/**
 * Whether the shopper is signed in, so emporiqa-customer-token.js answers a
 * guest without a request. The token itself is never in a section (sections
 * sit in localStorage); the uncached /emporiqa/token controller serves it.
 */
class EmporiqaSection implements SectionSourceInterface
{
    public function __construct(
        private CustomerSession $customerSession,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getSectionData(): array
    {
        return ['logged_in' => (bool) $this->customerSession->isLoggedIn()];
    }
}
