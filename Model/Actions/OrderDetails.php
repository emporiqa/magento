<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Magento\Tax\Model\Config as TaxConfig;

/**
 * The order details of a `found` Order status answer (the contract's
 * optional keys): order number, customer name, currency, items, totals,
 * payment, shipping method and addresses. Shown only after OrderStatus
 * proved the order (number + email, or the signed-in customer's own order).
 *
 * Amounts are in the order's currency, as the customer was charged, with or
 * without tax as the store view's Sales display settings show them (Stores >
 * Configuration > Sales > Tax > Orders, Invoices, Credit Memos Display
 * Settings). Never the email, customer id or any internal id.
 */
class OrderDetails
{
    public const MAX_ITEMS = 50;
    private const MAX_TEXT = 255;

    public function __construct(
        private TaxConfig $taxConfig,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function build(Order $order): array
    {
        $storeId = $order->getStoreId();
        $pricesInclTax = $this->taxConfig->displaySalesPricesInclTax($storeId)
            || $this->taxConfig->displaySalesPricesBoth($storeId);

        $data = [
            'order_number' => (string) $order->getIncrementId(),
            'customer_name' => $this->customerName($order),
            'currency' => (string) $order->getOrderCurrencyCode(),
            'items' => $this->items($order, $pricesInclTax),
            'totals' => $this->totals($order, $storeId),
            'payment_method' => $this->paymentMethod($order),
            'payment_status' => $this->paymentStatus($order),
            'shipping_method' => self::text($order->getShippingDescription()),
            'shipping_address' => $order->getIsVirtual() ? [] : $this->address($order->getShippingAddress()),
            'billing_address' => $this->address($order->getBillingAddress()),
        ];

        return array_filter($data, static fn ($value) => $value !== '' && $value !== []);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function items(Order $order, bool $inclTax): array
    {
        $items = [];
        foreach ($order->getAllVisibleItems() as $item) {
            if (!$item instanceof Item || count($items) >= self::MAX_ITEMS) {
                continue;
            }
            $qty = (float) $item->getQtyOrdered();
            $entry = [
                'name' => self::text($item->getName()),
                'sku' => self::text($item->getSku()),
                // Whole quantities as integers; items sold by weight keep their fraction.
                'quantity' => fmod($qty, 1.0) === 0.0 ? (int) $qty : $qty,
                'unit_price' => self::amount($inclTax ? $item->getPriceInclTax() : $item->getPrice()),
                'total_price' => self::amount($inclTax ? $item->getRowTotalInclTax() : $item->getRowTotal()),
            ];
            $variant = $this->variant($item);
            if ($variant !== '') {
                $entry['variant'] = $variant;
            }
            $items[] = $entry;
        }

        return $items;
    }

    /**
     * The chosen configurable attributes and custom options, as the order
     * page lists them: "Blue / XL".
     */
    private function variant(Item $item): string
    {
        $options = $item->getProductOptions();
        if (!is_array($options)) {
            return '';
        }
        $values = [];
        foreach (['attributes_info', 'options'] as $group) {
            foreach ($options[$group] ?? [] as $option) {
                $value = is_array($option) ? trim(strip_tags((string) ($option['print_value'] ?? $option['value'] ?? ''))) : '';
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }

        return self::text(implode(' / ', $values));
    }

    /**
     * @return array<string, float>
     */
    private function totals(Order $order, int|string|null $storeId): array
    {
        $subtotalInclTax = $this->taxConfig->displaySalesSubtotalInclTax($storeId)
            || $this->taxConfig->displaySalesSubtotalBoth($storeId);
        $shippingInclTax = $this->taxConfig->displaySalesShippingInclTax($storeId)
            || $this->taxConfig->displaySalesShippingBoth($storeId);

        $totals = [
            'subtotal' => self::amount($subtotalInclTax ? $order->getSubtotalInclTax() : $order->getSubtotal()),
            'tax' => self::amount($order->getTaxAmount()),
            'total' => self::amount($order->getGrandTotal()),
        ];
        if (!$order->getIsVirtual()) {
            $totals['shipping'] = self::amount($shippingInclTax ? $order->getShippingInclTax() : $order->getShippingAmount());
        }
        $discount = abs((float) $order->getDiscountAmount());
        if ($discount > 0) {
            $totals['discount'] = self::amount($discount);
        }

        return $totals;
    }

    private function customerName(Order $order): string
    {
        $name = trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname());
        if ($name === '' && $order->getBillingAddress() !== null) {
            $billing = $order->getBillingAddress();
            $name = trim($billing->getFirstname() . ' ' . $billing->getLastname());
        }

        return self::text($name);
    }

    /**
     * The title saved with the order (what the shopper picked at checkout),
     * else the payment method's current title.
     */
    private function paymentMethod(Order $order): string
    {
        $payment = $order->getPayment();
        if (!$payment instanceof Payment) {
            return '';
        }
        $info = $payment->getAdditionalInformation();
        $title = is_array($info) ? (string) ($info['method_title'] ?? '') : '';
        if ($title === '') {
            try {
                $title = (string) $payment->getMethodInstance()->getTitle();
            } catch (\Throwable $e) {
                $title = '';
            }
        }

        return self::text($title);
    }

    /**
     * Magento keeps paid and refunded amounts, not a payment status, so the
     * status is read from them.
     */
    private function paymentStatus(Order $order): string
    {
        $total = (float) $order->getGrandTotal();
        $paid = (float) $order->getTotalPaid();
        $refunded = (float) $order->getTotalRefunded();
        if ($refunded > 0) {
            return $refunded >= $paid ? 'refunded' : 'partially refunded';
        }
        if ($total <= 0 || $paid >= $total) {
            return 'paid';
        }

        return $paid > 0 ? 'partially paid' : 'pending';
    }

    /**
     * @return array<string, string>
     */
    private function address(mixed $address): array
    {
        if (!$address instanceof Address) {
            return [];
        }
        $street = $address->getStreet();
        $street = is_array($street) ? array_values(array_filter(array_map('trim', $street))) : [];
        $fields = [
            'name' => trim($address->getFirstname() . ' ' . $address->getLastname()),
            'company' => (string) $address->getCompany(),
            'address1' => (string) ($street[0] ?? ''),
            'address2' => implode(', ', array_slice($street, 1)),
            'postcode' => (string) $address->getPostcode(),
            'city' => (string) $address->getCity(),
            'region' => (string) $address->getRegion(),
            'country' => (string) $address->getCountryId(),
            'phone' => (string) $address->getTelephone(),
        ];

        return array_filter(array_map([self::class, 'text'], $fields), static fn (string $v) => $v !== '');
    }

    private static function text(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, self::MAX_TEXT);
    }

    private static function amount(mixed $value): float
    {
        return round((float) $value, 4);
    }
}
