<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\Exception\NoSuchEntityException;
use Psr\Log\LoggerInterface;

/**
 * Turns queued IDs into webhook events at processing time.
 *
 * Every build returns ['events' => [...], 'failed' => [identification_number => reason]].
 * An item that fails to format is reported rather than silently dropped, so
 * the caller can keep a full sync from being finalized without it.
 */
class EventBuilder
{
    public function __construct(
        private ProductCollectionFactory $productCollectionFactory,
        private ProductRepositoryInterface $productRepository,
        private ProductFormatter $productFormatter,
        private Configurable $configurableType,
        private PageCollectionFactory $pageCollectionFactory,
        private PageRepositoryInterface $pageRepository,
        private PageFormatter $pageFormatter,
        private LoggerInterface $logger,
        // Wired in di.xml; without it no variation save is coalesced.
        private ?RunTracker $runTracker = null,
    ) {}

    /**
     * Events for one full-sync chunk. Items that stopped qualifying since the
     * sync started (disabled, hidden, deactivated, deleted) are left out, and
     * Emporiqa removes them when the session completes.
     *
     * @param int[] $ids
     * @return array{events: array<int, array<string, mixed>>, failed: array<string, string>}
     */
    public function buildForFullSync(string $entity, array $ids): array
    {
        return $entity === SyncMessage::ENTITY_PAGES
            ? $this->buildPages($ids, true, false)
            : $this->buildProductsForFullSync($ids);
    }

    /**
     * Events for changed items: an update for each item that still exists
     * and is enabled, a delete for each one that doesn't.
     *
     * @param int[] $ids
     * @return array{events: array<int, array<string, mixed>>, failed: array<string, string>}
     */
    public function buildForLive(string $entity, array $ids, bool $created): array
    {
        return $entity === SyncMessage::ENTITY_PAGES
            ? $this->buildPages($ids, false, $created)
            : $this->buildProductsForLive($ids, $created);
    }

    /**
     * Events for variations taken off a configurable product or added to one.
     *
     * Not a parameter of buildForLive(): a shop that updates the module still
     * has the generated Proxy of the old version, and a changed signature
     * would stop every bin/magento command, setup:upgrade included.
     *
     * @param int[] $ids
     * @return array{events: array<int, array<string, mixed>>, failed: array<string, string>}
     */
    public function buildForMovedVariations(array $ids): array
    {
        return $this->buildProductsForLive($ids, false, true);
    }

    /**
     * The products these events bring to Emporiqa that no longer exist in Magento.
     *
     * @param array<int, array<string, mixed>> $events
     * @return int[]
     */
    public function findDeletedProductIds(array $events): array
    {
        $ids = $this->getIds(array_filter($events, static fn (array $event) => $event['type'] !== 'product.deleted'));
        if (empty($ids)) {
            return [];
        }

        // The table itself: an extension can hide products from collections.
        /** @var \Magento\Catalog\Model\ResourceModel\Product $resource */
        $resource = $this->productCollectionFactory->create()->getEntity();
        $rows = $resource->getProductsSku($ids);

        return array_values(array_diff($ids, array_map('intval', array_column($rows, 'entity_id'))));
    }

    /**
     * The Magento IDs of the products, variations or pages these events are about.
     *
     * @param array<int, array<string, mixed>> $events
     * @return int[]
     */
    public function getIds(array $events): array
    {
        $ids = [];
        foreach ($events as $event) {
            $number = (string) ($event['data']['identification_number'] ?? '');
            if (preg_match('/^(?:product|variation|page)-(\d+)$/', $number, $match) === 1) {
                $ids[] = (int) $match[1];
            }
        }

        return $ids;
    }

    /**
     * @param int[] $ids
     * @return array{events: array<int, array<string, mixed>>, failed: array<string, string>}
     */
    private function buildProductsForFullSync(array $ids): array
    {
        $events = [];
        $failed = [];
        if (empty($ids)) {
            return ['events' => $events, 'failed' => $failed];
        }

        // No status/visibility filter here: status is website-scoped, and the
        // formatter keeps exactly the store views where the product is enabled.
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect(['entity_id', 'type_id', 'sku', 'status', 'visibility']);
        $collection->addFieldToFilter('entity_id', ['in' => $ids]);

        foreach ($collection as $product) {
            try {
                array_push($events, ...$this->formatProduct($product, false));
            } catch (\Throwable $e) {
                $failed['product-' . $product->getId()] = $e->getMessage();
                $this->logFailure('product', (int) $product->getId(), $e);
            }
        }
        $collection->clear();

        return ['events' => $events, 'failed' => $failed];
    }

    /**
     * @param int[] $ids
     * @return array{events: array<int, array<string, mixed>>, failed: array<string, string>}
     */
    private function buildProductsForLive(array $ids, bool $created, bool $moved = false): array
    {
        $events = [];
        $failed = [];
        // Configurable parents whose whole family this build sends or a later
        // message will send (see coversVariation()).
        $familiesSent = [];

        foreach ($ids as $id) {
            try {
                /** @var Product $product */
                $product = $this->productRepository->getById($id, false, null, true);
            } catch (NoSuchEntityException $e) {
                // Deleted outside of Magento's delete event (e.g. an import).
                // We can't tell whether it was a standalone product or a
                // variation any more, so remove both; an unknown ID is a no-op.
                $events[] = ['type' => 'product.deleted', 'data' => ['identification_number' => 'product-' . $id]];
                $events[] = ['type' => 'product.deleted', 'data' => ['identification_number' => 'variation-' . $id]];
                continue;
            }

            try {
                $parentIds = $this->productFormatter->getParentIds($product);
                if ($moved) {
                    // Emporiqa holds it under the number of its former role.
                    $formerNumber = (empty($parentIds) ? 'variation-' : 'product-') . $id;
                    $events[] = ['type' => 'product.deleted', 'data' => ['identification_number' => $formerNumber]];
                }
                if ($this->coversVariation($product, $parentIds, $ids, $familiesSent)) {
                    continue;
                }
                array_push($events, ...$this->formatLiveProduct($product, $created, $parentIds));
                foreach ($parentIds ?: [(int) $id] as $familyId) {
                    $familiesSent[$familyId] = true;
                }
            } catch (\Throwable $e) {
                $failed['product-' . $id] = $e->getMessage();
                $this->logFailure('product', (int) $id, $e);
            }
        }

        return ['events' => $events, 'failed' => $failed];
    }

    /**
     * Whether an enabled variation's change already goes out with its
     * parents' families: they were formatted earlier in this build, come
     * later in this message, or are waiting in the queue untouched (so they
     * will be formatted after this change). Creating a configurable saves
     * every new child and then the parent; without this each child sent the
     * whole family once more. A disabled variation is never skipped: only its
     * own message sends its delete.
     *
     * @param Product $product The changed product
     * @param int[] $parentIds Its configurable parents
     * @param int[] $messageIds Every ID of the message being built
     * @param array $familiesSent Parent ID => true for each family this build already sent
     * @return bool
     */
    private function coversVariation(Product $product, array $parentIds, array $messageIds, array $familiesSent): bool
    {
        if (empty($parentIds) || (int) $product->getStatus() !== Status::STATUS_ENABLED) {
            return false;
        }

        $open = array_diff($parentIds, array_keys($familiesSent), array_map('intval', $messageIds));
        if (empty($open)) {
            return true;
        }
        if ($this->runTracker === null) {
            return false;
        }

        try {
            return empty(array_diff($open, $this->runTracker->findWaitingLiveProductIds($open)));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The current state of a changed product. The formatter leaves out store
     * views where the product is disabled (status is website-scoped), and
     * returns a configurable variation inside its parent's events. Whatever
     * is visible in no enabled store view any more is deleted.
     *
     * @param Product $product
     * @param bool $created
     * @param int[] $parentIds The product's configurable parents
     * @return array<int, array<string, mixed>>
     */
    private function formatLiveProduct(Product $product, bool $created, array $parentIds): array
    {
        $id = (int) $product->getId();

        if (!empty($parentIds)) {
            $events = $this->formatProduct($product, false);
            foreach ($events as $event) {
                if (($event['data']['identification_number'] ?? null) === 'variation-' . $id) {
                    return $events;
                }
            }
            // No parent shows it any more: remove the variation, keep the parents' refresh.
            array_unshift($events, [
                'type' => 'product.deleted',
                'data' => ['identification_number' => 'variation-' . $id],
            ]);

            return $events;
        }

        $events = $this->formatProduct($product, $created);
        $isShown = !empty($events);
        if (!$isShown) {
            $events = $this->productFormatter->formatForDeletion($product);
        }
        if ($product->getTypeId() !== Configurable::TYPE_CODE) {
            return $events;
        }

        // Variations that are visible themselves belong to a configurable
        // product only while it is shown (ProductFormatter::getParentIds()).
        $childIds = [];
        /** @var Product $child */
        foreach ($this->configurableType->getUsedProducts($product) as $child) {
            $childIds[] = (int) $child->getId();
            if ((int) $child->getVisibility() === Visibility::VISIBILITY_NOT_VISIBLE) {
                continue;
            }
            if ($isShown) {
                $events[] = [
                    'type' => 'product.deleted',
                    'data' => ['identification_number' => 'product-' . $child->getId()],
                ];
            } elseif (empty($this->productFormatter->getParentIds($child))) {
                array_push($events, ...$this->formatProduct($child, false));
            }
        }
        if ($isShown) {
            return $events;
        }

        // The deletes above also removed the variations it shares with other
        // configurable products: those send them again.
        $otherParentIds = array_diff($this->configurableType->getParentIdsByChild($childIds), [$id]);
        foreach (array_unique($otherParentIds) as $otherId) {
            try {
                /** @var Product $other */
                $other = $this->productRepository->getById((int) $otherId, false, null, true);
                array_push($events, ...$this->formatProduct($other, false));
            } catch (\Throwable $e) {
                $this->logFailure('product', (int) $otherId, $e);
            }
        }

        return $events;
    }

    /**
     * @param int[] $ids
     * @return array{events: array<int, array<string, mixed>>, failed: array<string, string>}
     */
    private function buildPages(array $ids, bool $fullSync, bool $created): array
    {
        $events = [];
        $failed = [];
        if (empty($ids)) {
            return ['events' => $events, 'failed' => $failed];
        }

        if ($fullSync) {
            $collection = $this->pageCollectionFactory->create();
            $collection->addFieldToFilter('is_active', 1);
            $collection->addFieldToFilter('main_table.page_id', ['in' => $ids]);

            foreach ($collection as $page) {
                try {
                    array_push($events, ...$this->formatPage($page, false));
                } catch (\Throwable $e) {
                    $failed['page-' . $page->getId()] = $e->getMessage();
                    $this->logFailure('page', (int) $page->getId(), $e);
                }
            }

            return ['events' => $events, 'failed' => $failed];
        }

        foreach ($ids as $id) {
            try {
                $page = $this->pageRepository->getById($id);
            } catch (NoSuchEntityException $e) {
                $events[] = ['type' => 'page.deleted', 'data' => ['identification_number' => 'page-' . $id]];
                continue;
            }

            try {
                $formatted = $page->isActive() ? $this->formatPage($page, $created) : [];
                // Inactive, or left out of every enabled store view (a 404 or
                // "Enable Cookies" page, no text, no synced store view):
                // removed from Emporiqa in case an earlier version sent it.
                if (empty($formatted)) {
                    $formatted = $this->pageFormatter->formatForDeletion($page);
                }
                array_push($events, ...$formatted);
            } catch (\Throwable $e) {
                $failed['page-' . $id] = $e->getMessage();
                $this->logFailure('page', (int) $id, $e);
            }
        }

        return ['events' => $events, 'failed' => $failed];
    }

    /**
     * The formatter logs and skips a store view that throws, and returns
     * nothing when all of them failed. Such a product must count as failed,
     * not as left out on purpose: in a full sync, a product that is left out
     * gets deleted from Emporiqa when the session completes.
     *
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException When formatting failed in every store view
     */
    private function formatProduct(Product $product, bool $created): array
    {
        $errorsBefore = $this->productFormatter->getFormatErrorCount();
        $events = $this->productFormatter->format($product, $created);
        if (empty($events) && $this->productFormatter->getFormatErrorCount() > $errorsBefore) {
            throw new \RuntimeException('Formatting failed for every store view (see var/log/system.log)');
        }

        return $events;
    }

    /**
     * @return array<int, array<string, mixed>>
     * @throws \RuntimeException When formatting failed in every store view
     */
    private function formatPage(PageInterface $page, bool $created): array
    {
        $errorsBefore = $this->pageFormatter->getFormatErrorCount();
        $events = $this->pageFormatter->format($page, $created);
        if (empty($events) && $this->pageFormatter->getFormatErrorCount() > $errorsBefore) {
            throw new \RuntimeException('Formatting failed for every store view (see var/log/system.log)');
        }

        return $events;
    }

    private function logFailure(string $type, int $id, \Throwable $e): void
    {
        $this->logger->error('Emporiqa: failed to format ' . $type . ' for sync', [
            $type . '_id' => $id,
            'error' => $e->getMessage(),
        ]);
    }
}
