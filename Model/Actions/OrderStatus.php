<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Framework\DataObject;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\CollectionFactory as OrderCollectionFactory;
use Magento\Shipping\Helper\Data as ShippingHelper;

/**
 * The `order_status` ready-made rule: request fields in, response envelope out.
 *
 * Read-only. "No such order" and "the email or customer does not match" are
 * one answer on purpose, and required fields are checked before the lookup,
 * so the answer never reveals whether an order exists.
 */
class OrderStatus
{
    /** Increment IDs: digits by default, letters, dashes and underscores with custom prefixes. */
    public const ORDER_NUMBER_PATTERN = '/^[0-9A-Za-z][0-9A-Za-z_\-]{0,63}$/D';

    private const MAX_TRACKING = 10;

    public function __construct(
        private Config $config,
        private OrderCollectionFactory $orderCollectionFactory,
        private ShippingHelper $shippingHelper,
        private EventManager $eventManager,
        private OrderDetails $orderDetails,
    ) {}

    public static function field(array $payload, string $name): string
    {
        $value = $payload['fields'][$name] ?? null;

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param array<string, mixed> $payload decoded, signature-verified request body
     * @return array<string, mixed> response envelope
     */
    public function handle(array $payload): array
    {
        $customerId = 0;
        if (isset($payload['customer']['id']) && is_scalar($payload['customer']['id'])) {
            $customerId = (int) $payload['customer']['id'];
        }

        $orderNumber = self::field($payload, 'order_number');
        $email = self::field($payload, 'email');

        // The email proves the order unless a verified customer stands in for it.
        $missing = [];
        if ($orderNumber === '') {
            $missing[] = 'order_number';
        }
        if ($email === '' && $customerId <= 0) {
            $missing[] = 'email';
        }
        if ($missing) {
            return ['status' => 'rejected', 'ask' => $missing, 'message_code' => 'missing_field'];
        }
        if (!preg_match(self::ORDER_NUMBER_PATTERN, $orderNumber)
            || ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false)
        ) {
            return ['status' => 'rejected', 'message_code' => 'invalid_field'];
        }

        $order = $this->findOrder($orderNumber, $email, $customerId);
        if ($order === null) {
            return ['status' => 'not_found'];
        }

        // Filled first, so an observer can change any key and add its own
        // fields under `extra` (README, "Order status rule"):
        //   $data = $observer->getTransport()->getData('data');
        //   $data['extra']['gift_wrap'] = (bool) $observer->getOrder()->getGiftMessageId();
        //   $observer->getTransport()->setData('data', $data);
        // Emporiqa keeps `extra` to 30 keys, 3 levels deep and 500 characters per string.
        $transport = new DataObject(['data' => $this->buildData($order) + $this->orderDetails->build($order)]);
        $this->eventManager->dispatch('emporiqa_order_status_data', ['order' => $order, 'transport' => $transport]);
        $data = $transport->getData('data');

        return ['status' => 'found', 'data' => is_array($data) ? $data : []];
    }

    /**
     * Increment IDs default to 9 zero-padded digits, so "1042" also tries
     * "000001042". Only orders of the store views this module syncs count.
     */
    public function findOrder(string $orderNumber, string $email, int $customerId): ?Order
    {
        $storeIds = $this->config->getEnabledStoreViewIds();
        if (!$storeIds) {
            return null;
        }
        $numbers = [$orderNumber];
        if (ctype_digit($orderNumber) && strlen($orderNumber) < 9) {
            $numbers[] = str_pad($orderNumber, 9, '0', STR_PAD_LEFT);
        }

        $collection = $this->orderCollectionFactory->create();
        $collection->addFieldToFilter('increment_id', ['in' => $numbers]);
        $collection->addFieldToFilter('store_id', ['in' => $storeIds]);
        $collection->setOrder('entity_id', 'DESC');

        foreach ($collection->getItems() as $order) {
            if ($order instanceof Order && $this->ownedBy($order, $email, $customerId)) {
                return $order;
            }
        }

        return null;
    }

    /**
     * With an email, the order's email must match it, whoever is signed in:
     * a signed-in shopper looking up a guest order they placed proves it the
     * same way as when signed out. Without one, the verified customer must
     * be the order's customer.
     */
    private function ownedBy(Order $order, string $email, int $customerId): bool
    {
        if ($email === '') {
            return $customerId > 0
                && !$order->getCustomerIsGuest()
                && (int) $order->getCustomerId() === $customerId;
        }

        return self::emailMatches($order, $email);
    }

    /**
     * The proof an email gives: the order's email, case aside, exactly.
     *
     * The orders_by_email action lists only orders that pass it, so each opens here.
     * ASCII case only: a request email is ASCII once validated, and
     * mb_strtolower would make the Kelvin sign equal to "k".
     *
     * @param Order $order
     * @param string $email
     * @return bool
     */
    public static function emailMatches(Order $order, string $email): bool
    {
        $orderEmail = (string) $order->getCustomerEmail();

        return $orderEmail !== '' && $email !== ''
            && hash_equals(strtolower($orderEmail), strtolower($email));
    }

    /**
     * The store's wording for the order's status, in the order's store view.
     */
    public static function statusLabel(Order $order): string
    {
        $label = method_exists($order, 'getFrontendStatusLabel')
            ? $order->getFrontendStatusLabel()
            : $order->getStatusLabel();

        return (string) $label;
    }

    /**
     * When the order was placed, ISO 8601 with offset; '' when unknown.
     */
    public static function placedAt(Order $order): string
    {
        $createdAt = (string) $order->getCreatedAt();
        if ($createdAt === '') {
            return '';
        }

        // Magento stores created_at in UTC.
        return (new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);
    }

    /**
     * `data` per the catalog schema: status_code, status_label, placed_at,
     * tracking. OrderDetails adds the order's contents.
     *
     * @return array<string, mixed>
     */
    private function buildData(Order $order): array
    {
        $data = [
            'status_code' => self::statusCode($order),
            'status_label' => self::statusLabel($order),
            'tracking' => [],
        ];
        $placedAt = self::placedAt($order);
        if ($placedAt !== '') {
            $data['placed_at'] = $placedAt;
        }

        $seen = [];
        foreach ($order->getTracksCollection() as $track) {
            $number = trim((string) $track->getTrackNumber());
            if ($number === '' || isset($seen[$number]) || count($data['tracking']) >= self::MAX_TRACKING) {
                continue;
            }
            $seen[$number] = true;
            $entry = ['carrier' => (string) $track->getTitle(), 'number' => $number];
            // Magento keeps no carrier link; its own tracking page on the shop is the native one.
            $url = (string) $this->shippingHelper->getTrackingPopupUrlBySalesModel($track);
            if (stripos($url, 'https://') === 0) {
                $entry['url'] = $url;
            }
            $data['tracking'][] = $entry;
        }

        return $data;
    }

    /**
     * The contract's status_code for an order (design §5.6); customer_info
     * maps the same way.
     */
    public static function statusCode(Order $order): string
    {
        switch ($order->getState()) {
            case Order::STATE_NEW:
                return 'pending';
            case Order::STATE_PENDING_PAYMENT:
                return 'pending_payment';
            case Order::STATE_HOLDED:
            case Order::STATE_PAYMENT_REVIEW:
                return 'on_hold';
            case Order::STATE_CANCELED:
                return 'cancelled';
            case Order::STATE_CLOSED:
                return 'refunded';
            case Order::STATE_COMPLETE:
                // Invoiced and shipped; Magento has no delivered state.
                return $order->getIsVirtual() ? 'completed' : 'shipped';
            case Order::STATE_PROCESSING:
                if ($order->hasShipments()) {
                    return $order->canShip() ? 'partially_shipped' : 'shipped';
                }
                return 'processing';
            default:
                return 'processing';
        }
    }
}
