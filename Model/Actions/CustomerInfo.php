<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The `customer_info` action: who a signed-in shopper is, so the chat can
 * answer "where is my order?" with their newest order and pass a handoff on
 * with their details.
 *
 * The name and email come from the customer account, never from an order.
 * The orders are this account's own (its customer_id, never a guest order
 * placed with the same email), placed in the store views this module
 * syncs, newest first. Nothing else: no address, phone, group or ids.
 *
 * Read-only. The customer id comes from a customer token Emporiqa verified
 * and is inside the signed request.
 */
class CustomerInfo
{
    public const MAX_ORDERS = 10;

    private const MAX_TEXT = 200;

    public function __construct(
        private Config $config,
        private StoreManagerInterface $storeManager,
        private CustomerRepositoryInterface $customerRepository,
        private Share $shareConfig,
        private OrderCollectionFactory $orderCollectionFactory,
        private EventManager $eventManager,
    ) {}

    /**
     * The customer id of a request, 0 when absent or malformed.
     */
    public function customerId(array $payload): int
    {
        $id = $payload['customer']['id'] ?? null;
        if (is_int($id) && $id > 0) {
            return $id;
        }
        if (is_string($id) && ctype_digit($id) && strlen($id) <= 10) {
            return (int) $id;
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $payload decoded, signature-verified request body
     * @return array<string, mixed> response envelope
     */
    public function handle(array $payload): array
    {
        $rawId = $payload['customer']['id'] ?? null;
        if ($rawId === null || $rawId === '' || $rawId === 0) {
            return ['status' => 'rejected', 'message_code' => 'missing_field'];
        }
        $customerId = $this->customerId($payload);
        if ($customerId <= 0) {
            return ['status' => 'rejected', 'message_code' => 'invalid_field'];
        }

        $storeIds = $this->syncedStoreIds();
        $customer = $storeIds === [] ? null : $this->findCustomer($customerId, $storeIds);
        if ($customer === null) {
            return ['status' => 'not_found'];
        }

        $orders = $this->orders($customerId, array_keys($storeIds));
        $data = [
            'customer' => $this->customerData($customer),
            'orders' => array_map(fn (Order $order) => self::orderSummary($order), $orders),
        ];

        // Built first, so an observer can change or remove any key and add
        // its own fields under `extra` (README, "Customer info action"):
        //   $data = $observer->getTransport()->getData('data');
        //   $data['extra']['loyalty_tier'] = 'gold';
        //   $observer->getTransport()->setData('data', $data);
        $transport = new DataObject(['data' => $data]);
        $this->eventManager->dispatch('emporiqa_customer_info_data', [
            'customer' => $customer,
            'orders' => $orders,
            'transport' => $transport,
        ]);
        $data = $transport->getData('data');

        return ['status' => 'found', 'data' => is_array($data) ? $data : []];
    }

    /**
     * The synced store views that still exist: the ones Order status
     * searches, so both answer about the same orders.
     *
     * @return array<int, int> store view id => website id
     */
    private function syncedStoreIds(): array
    {
        $stores = [];
        foreach ($this->config->getEnabledStoreViewIds() as $storeId) {
            try {
                $stores[(int) $storeId] = (int) $this->storeManager->getStore($storeId)->getWebsiteId();
            } catch (NoSuchEntityException $e) {
                continue;
            }
        }

        return $stores;
    }

    /**
     * The customer, when they can sign in where this module syncs: with
     * accounts per website (Magento's default), a customer of a website
     * with no synced store view is unknown here.
     *
     * @param array<int, int> $storeIds store view id => website id
     */
    private function findCustomer(int $customerId, array $storeIds): ?CustomerInterface
    {
        try {
            $customer = $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
        if ($this->shareConfig->isWebsiteScope()
            && !in_array((int) $customer->getWebsiteId(), $storeIds, true)
        ) {
            return null;
        }

        return $customer;
    }

    /**
     * @return array<string, string>
     */
    private function customerData(CustomerInterface $customer): array
    {
        $first = self::text($customer->getFirstname());
        $last = self::text($customer->getLastname());
        $data = [
            'name' => self::text($first . ' ' . $last),
            'first_name' => $first,
            'last_name' => $last,
            'email' => trim((string) $customer->getEmail()),
        ];

        return array_filter($data, static fn (string $value) => $value !== '');
    }

    /**
     * The account's own orders in the synced store views, newest first.
     *
     * @param int[] $storeIds
     * @return Order[]
     */
    private function orders(int $customerId, array $storeIds): array
    {
        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('customer_id', ['eq' => $customerId]);
        // Orders saved before the flag existed may hold NULL there.
        $collection->addFieldToFilter('customer_is_guest', [['neq' => 1], ['null' => true]]);
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        $collection->setOrder('created_at', 'DESC');
        $collection->setOrder('entity_id', 'DESC');
        $collection->setPageSize(self::MAX_ORDERS);
        $collection->setCurPage(1);

        $orders = [];
        foreach ($collection->getItems() as $order) {
            // The collection filters already; checked again so nothing but
            // this account's own orders can ever be answered.
            if ($order instanceof Order
                && !$order->getCustomerIsGuest()
                && (int) $order->getCustomerId() === $customerId
                && count($orders) < self::MAX_ORDERS
            ) {
                $orders[] = $order;
            }
        }

        return $orders;
    }

    /**
     * One order as customer_info and orders_by_email list it.
     *
     * @return array<string, mixed>
     */
    public static function orderSummary(Order $order): array
    {
        $data = [
            'order_number' => (string) $order->getIncrementId(),
            'placed_at' => OrderStatus::placedAt($order),
            'status_code' => OrderStatus::statusCode($order),
            'status_label' => self::text(OrderStatus::statusLabel($order)),
            'total' => round((float) $order->getGrandTotal(), 4),
            'currency' => strtoupper((string) $order->getOrderCurrencyCode()),
        ];

        return array_filter($data, static fn ($value) => $value !== '');
    }

    private static function text(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, self::MAX_TEXT);
    }
}
