<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Actions;

use Emporiqa\ChatAssistant\Model\Actions\OrderDetails;
use Magento\Payment\Model\MethodInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Payment;
use Magento\Tax\Model\Config as TaxConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * The order contents an Order status answer carries: amounts as the store
 * view's sales display shows them, variants, totals, payment, addresses, and
 * nothing that identifies the customer beyond the name on the order.
 */
class OrderDetailsTest extends TestCase
{
    private bool $inclTax = true;

    private function details(): OrderDetails
    {
        $tax = $this->createMock(TaxConfig::class);
        foreach (['displaySalesPricesInclTax', 'displaySalesSubtotalInclTax', 'displaySalesShippingInclTax'] as $method) {
            $tax->method($method)->willReturnCallback(fn () => $this->inclTax);
        }

        return new OrderDetails($tax);
    }

    private function item(string $name, string $sku, float $qty, array $prices, ?array $options = null): Item
    {
        $item = $this->createMock(Item::class);
        $item->method('getName')->willReturn($name);
        $item->method('getSku')->willReturn($sku);
        $item->method('getQtyOrdered')->willReturn($qty);
        $item->method('getPrice')->willReturn($prices[0]);
        $item->method('getPriceInclTax')->willReturn($prices[1]);
        $item->method('getRowTotal')->willReturn($prices[2]);
        $item->method('getRowTotalInclTax')->willReturn($prices[3]);
        $item->method('getProductOptions')->willReturn($options);

        return $item;
    }

    private function address(array $street, string $company = ''): Address
    {
        $address = $this->createMock(Address::class);
        $address->method('getFirstname')->willReturn('Jane');
        $address->method('getLastname')->willReturn('Roe');
        $address->method('getCompany')->willReturn($company);
        $address->method('getStreet')->willReturn($street);
        $address->method('getPostcode')->willReturn('10115');
        $address->method('getCity')->willReturn('Berlin');
        $address->method('getRegion')->willReturn(null);
        $address->method('getCountryId')->willReturn('DE');
        $address->method('getTelephone')->willReturn('+49 30 1234');

        return $address;
    }

    private function order(array $items, bool $virtual = false, float $discount = 0.0, array $payment = ['title' => 'Check / Money order']): Order&MockObject
    {
        $order = $this->createMock(Order::class);
        $order->method('getStoreId')->willReturn(1);
        $order->method('getIncrementId')->willReturn('000001042');
        $order->method('getCustomerFirstname')->willReturn('Jane');
        $order->method('getCustomerLastname')->willReturn('Roe');
        $order->method('getCustomerEmail')->willReturn('jane@example.com');
        $order->method('getCustomerId')->willReturn(77);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $order->method('getAllVisibleItems')->willReturn($items);
        $order->method('getIsVirtual')->willReturn($virtual ? 1 : 0);
        $order->method('getSubtotal')->willReturn(100.0);
        $order->method('getSubtotalInclTax')->willReturn(119.0);
        $order->method('getShippingAmount')->willReturn(5.0);
        $order->method('getShippingInclTax')->willReturn(5.95);
        $order->method('getTaxAmount')->willReturn(19.95);
        $order->method('getDiscountAmount')->willReturn(-$discount);
        $order->method('getGrandTotal')->willReturn(124.95 - $discount);
        $order->method('getTotalPaid')->willReturn(0.0);
        $order->method('getTotalRefunded')->willReturn(0.0);
        $order->method('getShippingDescription')->willReturn($virtual ? null : 'Flat Rate - Fixed');
        $order->method('getShippingAddress')->willReturn($virtual ? null : $this->address(['Main St 1', 'Floor 2'], 'Emporiqa test GmbH'));
        $order->method('getBillingAddress')->willReturn($this->address(['Main St 1']));
        $pay = $this->createMock(Payment::class);
        $pay->method('getAdditionalInformation')->willReturn(isset($payment['title']) ? ['method_title' => $payment['title']] : []);
        $method = $this->createMock(MethodInterface::class);
        $method->method('getTitle')->willReturn('Current method title');
        $pay->method('getMethodInstance')->willReturn($method);
        $order->method('getPayment')->willReturn($pay);

        return $order;
    }

    public function testAMultiItemOrderWithVariantsAndADiscount(): void
    {
        $data = $this->details()->build($this->order([
            $this->item('Emporiqa test tee', 'TEE-BL-XL', 2.0, [20.0, 23.8, 40.0, 47.6], [
                'attributes_info' => [['label' => 'Color', 'value' => 'Blue'], ['label' => 'Size', 'value' => 'XL']],
            ]),
            $this->item('Emporiqa test coffee', 'COF-1', 1.5, [40.0, 47.6, 60.0, 71.4], [
                'options' => [['label' => 'Grind', 'value' => 'Fine', 'print_value' => 'Fine']],
            ]),
        ], false, 10.0));

        $this->assertSame([
            'order_number' => '000001042',
            'customer_name' => 'Jane Roe',
            'currency' => 'EUR',
            'items' => [
                ['name' => 'Emporiqa test tee', 'sku' => 'TEE-BL-XL', 'quantity' => 2, 'unit_price' => 23.8, 'total_price' => 47.6, 'variant' => 'Blue / XL'],
                ['name' => 'Emporiqa test coffee', 'sku' => 'COF-1', 'quantity' => 1.5, 'unit_price' => 47.6, 'total_price' => 71.4, 'variant' => 'Fine'],
            ],
            'totals' => ['subtotal' => 119.0, 'tax' => 19.95, 'total' => 114.95, 'shipping' => 5.95, 'discount' => 10.0],
            'payment_method' => 'Check / Money order',
            'payment_status' => 'pending',
            'shipping_method' => 'Flat Rate - Fixed',
            'shipping_address' => [
                'name' => 'Jane Roe', 'company' => 'Emporiqa test GmbH', 'address1' => 'Main St 1', 'address2' => 'Floor 2',
                'postcode' => '10115', 'city' => 'Berlin', 'country' => 'DE', 'phone' => '+49 30 1234',
            ],
            'billing_address' => [
                'name' => 'Jane Roe', 'address1' => 'Main St 1', 'postcode' => '10115', 'city' => 'Berlin',
                'country' => 'DE', 'phone' => '+49 30 1234',
            ],
        ], $data);
        $this->assertStringNotContainsString('jane@example.com', (string) json_encode($data));
        $this->assertStringNotContainsString('"77"', (string) json_encode($data));
    }

    public function testAmountsWithoutTaxWhenTheStoreShowsThemWithout(): void
    {
        $this->inclTax = false;

        $data = $this->details()->build($this->order([$this->item('Emporiqa test tee', 'TEE', 1.0, [20.0, 23.8, 20.0, 23.8])]));

        $this->assertSame(20.0, $data['items'][0]['unit_price']);
        $this->assertSame(['subtotal' => 100.0, 'tax' => 19.95, 'total' => 124.95, 'shipping' => 5.0], $data['totals']);
        $this->assertArrayNotHasKey('variant', $data['items'][0]);
    }

    /**
     * A virtual order has no shipping address, shipping method or shipping
     * total: they are left out, not sent empty.
     */
    public function testAVirtualOrderHasNoShippingKeys(): void
    {
        $data = $this->details()->build($this->order([$this->item('Emporiqa test e-book', 'EB', 1.0, [9.0, 9.0, 9.0, 9.0])], true));

        $this->assertArrayNotHasKey('shipping_address', $data);
        $this->assertArrayNotHasKey('shipping_method', $data);
        $this->assertArrayNotHasKey('shipping', $data['totals']);
        $this->assertArrayHasKey('billing_address', $data);
    }

    public function testPaymentTitleFallsBackToTheMethodAndItemsAreCapped(): void
    {
        $items = array_fill(0, 60, $this->item('Emporiqa test pen', 'PEN', 1.0, [1.0, 1.0, 1.0, 1.0]));

        $data = $this->details()->build($this->order($items, false, 0.0, []));

        $this->assertSame('Current method title', $data['payment_method']);
        $this->assertCount(OrderDetails::MAX_ITEMS, $data['items']);
    }
}
