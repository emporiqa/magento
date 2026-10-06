<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Customer\Model\Address\AbstractAddress;
use Magento\Customer\Model\Group as CustomerGroup;

/**
 * Who a price is computed for. The public sync prices as a guest (the
 * default); the customer_prices action as one signed-in customer. Null tax fields fall
 * back to the customer session, which for the sync is a guest's: the store's
 * default tax destination and the NOT LOGGED IN group's tax class.
 */
class PriceAudience
{
    public function __construct(
        public readonly int $groupId = CustomerGroup::NOT_LOGGED_IN_ID,
        public readonly ?int $customerTaxClassId = null,
        public readonly ?AbstractAddress $shippingAddress = null,
        public readonly ?AbstractAddress $billingAddress = null,
    ) {}
}
