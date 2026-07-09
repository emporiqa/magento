<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory as PageCollectionFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;

class Run extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::sync';

    private const LOCK_TTL = 600;

    /**
     * Per-session batch counters must outlive the whole sync run (large
     * catalogs can take a while between init and complete), but not leak
     * forever when a run is abandoned mid-way.
     */
    private const SESSION_STATS_TTL = 3600;

    public function __construct(
        Context $context,
        private Config $config,
        private WebhookClient $webhookClient,
        private ProductFormatter $productFormatter,
        private PageFormatter $pageFormatter,
        private ProductCollectionFactory $productCollectionFactory,
        private PageCollectionFactory $pageCollectionFactory,
        private JsonFactory $jsonFactory,
        private CacheInterface $cache,
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $step = $request->getParam('step', 'init');
        $entity = $request->getParam('entity', 'products');
        $sessionId = $request->getParam('session_id');
        $offset = (int) $request->getParam('offset', 0);
        $batchSize = $this->config->getBatchSize();

        try {
            switch ($step) {
                case 'init':
                    return $this->handleInit($entity, $batchSize);
                case 'batch':
                    return $this->handleBatch($entity, $sessionId, $offset, $batchSize);
                case 'complete':
                    return $this->handleComplete($entity, $sessionId);
                default:
                    return $this->jsonFactory->create()->setData([
                        'success' => false,
                        'error' => 'Invalid step',
                    ]);
            }
        } catch (\Throwable $e) {
            // A batch that dies with an exception (formatter error, DB
            // hiccup) is still a failed batch — record it against the
            // session so handleComplete refuses to finalize.
            if ($step === 'batch' && $sessionId) {
                $this->bumpSessionCounter($sessionId, 'errors', 1);
            }
            return $this->jsonFactory->create()->setData([
                'success' => false,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function handleInit(
        string $entity,
        int $batchSize,
    ): \Magento\Framework\Controller\Result\Json {
        $lockKey = 'emporiqa_sync_lock_' . $entity;
        if ($this->cache->load($lockKey)) {
            return $this->jsonFactory->create()->setData([
                'success' => false,
                'error' => 'A sync is already in progress for ' . $entity,
            ]);
        }

        $totalCount = $entity === 'products'
            ? $this->getProductCount()
            : $this->getPageCount();

        $sessionId = $this->webhookClient->startSyncSession($entity);
        if ($sessionId === null) {
            // Session-start round-trip to Emporiqa failed — abort so the operator
            // sees why instead of getting a green "Started" + silent failure.
            $reason = $this->webhookClient->getLastError();
            return $this->jsonFactory->create()->setData([
                'success' => false,
                'error' => 'Failed to start sync session.' . ($reason ? ' ' . $reason : ''),
            ]);
        }

        $this->cache->save('1', $lockKey, [], self::LOCK_TTL);

        return $this->jsonFactory->create()->setData([
            'success' => true,
            'session_id' => $sessionId,
            'total_count' => $totalCount,
            'batch_size' => $batchSize,
        ]);
    }

    private function handleBatch(
        string $entity,
        ?string $sessionId,
        int $offset,
        int $batchSize,
    ): \Magento\Framework\Controller\Result\Json {
        $events = [];

        if ($entity === 'products') {
            $collection = $this->productCollectionFactory->create();
            $collection->addAttributeToSelect(['entity_id', 'type_id', 'sku', 'status', 'visibility']);
            $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
            $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
            $collection->setPageSize($batchSize);
            $collection->setCurPage((int) floor($offset / $batchSize) + 1);

            foreach ($collection as $product) {
                $productEvents = $this->productFormatter->format($product);
                array_push($events, ...$productEvents);
            }
        } else {
            $collection = $this->pageCollectionFactory->create();
            $collection->addFieldToFilter('is_active', 1);
            $collection->setPageSize($batchSize);
            $collection->setCurPage((int) floor($offset / $batchSize) + 1);

            foreach ($collection as $page) {
                $pageEvents = $this->pageFormatter->format($page);
                array_push($events, ...$pageEvents);
            }
        }

        if ($sessionId) {
            foreach ($events as &$event) {
                $event['data']['sync_session_id'] = $sessionId;
            }
            unset($event);
        }

        $success = true;
        if (!empty($events)) {
            $success = $this->webhookClient->sendBatchEvents($events);
        }

        if ($sessionId) {
            if ($success) {
                $this->bumpSessionCounter($sessionId, 'synced', count($events));
            } else {
                $this->bumpSessionCounter($sessionId, 'errors', 1);
            }
        }

        $response = [
            'success' => $success,
            'events_sent' => count($events),
            'offset' => $offset + $batchSize,
        ];
        if (!$success) {
            $response['error'] = $this->webhookClient->getLastError() ?? 'Webhook send failed.';
        }

        return $this->jsonFactory->create()->setData($response);
    }

    private function handleComplete(
        string $entity,
        ?string $sessionId,
    ): \Magento\Framework\Controller\Result\Json {
        $this->cache->remove('emporiqa_sync_lock_' . $entity);

        if (!$sessionId) {
            return $this->jsonFactory->create()->setData(['success' => true]);
        }

        $errors = $this->getSessionCounter($sessionId, 'errors');
        $synced = $this->getSessionCounter($sessionId, 'synced');
        $this->clearSessionCounters($sessionId);

        // sync.complete marks items unseen in this session as deleted on
        // the Emporiqa side, so it must only be sent when every batch
        // succeeded: a single failed batch would otherwise wipe those
        // still-existing items from the remote index. Enforced here (not
        // only in the driving JS) so a bypassed client can't finalize a
        // broken session.
        if ($errors > 0) {
            return $this->jsonFactory->create()->setData([
                'success' => false,
                'completion_skipped' => true,
                'error' => sprintf(
                    'Sync session was not finalized because %d batch(es) failed: '
                    . 'items missing from this sync were NOT removed from Emporiqa. '
                    . 'Re-run the sync after resolving the errors.',
                    $errors
                ),
            ]);
        }

        if ($synced === 0) {
            return $this->jsonFactory->create()->setData([
                'success' => false,
                'completion_skipped' => true,
                'error' => 'Sync session was not finalized because no items were synced.',
            ]);
        }

        $success = $this->webhookClient->completeSyncSession($sessionId, $entity);

        $response = ['success' => $success];
        if (!$success) {
            $response['error'] = $this->webhookClient->getLastError() ?? 'Failed to complete sync session.';
        }

        return $this->jsonFactory->create()->setData($response);
    }

    private function bumpSessionCounter(string $sessionId, string $counter, int $by): void
    {
        $key = $this->sessionCounterKey($sessionId, $counter);
        $value = (int) $this->cache->load($key) + $by;
        $this->cache->save((string) $value, $key, [], self::SESSION_STATS_TTL);
    }

    private function getSessionCounter(string $sessionId, string $counter): int
    {
        return (int) $this->cache->load($this->sessionCounterKey($sessionId, $counter));
    }

    private function clearSessionCounters(string $sessionId): void
    {
        $this->cache->remove($this->sessionCounterKey($sessionId, 'errors'));
        $this->cache->remove($this->sessionCounterKey($sessionId, 'synced'));
    }

    private function sessionCounterKey(string $sessionId, string $counter): string
    {
        // The session id is a request parameter — hash it so it can't
        // inject characters the cache backend treats specially.
        return 'emporiqa_sync_' . $counter . '_' . sha1($sessionId);
    }

    private function getProductCount(): int
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        return $collection->getSize();
    }

    private function getPageCount(): int
    {
        $collection = $this->pageCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);
        return $collection->getSize();
    }
}
