<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Sync;

use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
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
    private function buildProductsForLive(array $ids, bool $created): array
    {
        $events = [];
        $failed = [];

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
                array_push($events, ...$this->formatLiveProduct($product, $created));
            } catch (\Throwable $e) {
                $failed['product-' . $id] = $e->getMessage();
                $this->logFailure('product', (int) $id, $e);
            }
        }

        return ['events' => $events, 'failed' => $failed];
    }

    /**
     * The current state of a changed product. The formatter leaves out store
     * views where the product is disabled (status is website-scoped), and
     * returns a configurable variation inside its parent's events. Whatever
     * is visible in no enabled store view any more is deleted.
     *
     * @return array<int, array<string, mixed>>
     */
    private function formatLiveProduct(Product $product, bool $created): array
    {
        $id = (int) $product->getId();

        if (!empty($this->configurableType->getParentIdsByChild($id))) {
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

        return !empty($events) ? $events : $this->productFormatter->formatForDeletion($product);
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
                $formatted = $page->isActive()
                    ? $this->formatPage($page, $created)
                    : $this->pageFormatter->formatForDeletion($page);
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
