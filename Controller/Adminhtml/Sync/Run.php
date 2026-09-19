<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Sync;

use Emporiqa\ChatAssistant\Model\Sync\FullSyncService;
use Emporiqa\ChatAssistant\Model\Sync\QueueDrainer;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;

/**
 * Dashboard sync endpoint.
 *
 * - step=start:  queue a full sync (FullSyncService)
 * - step=status: report progress; with drain=1 it first processes one queued
 *                chunk in this request, so the dashboard moves the sync
 *                forward even where the cron queue consumers aren't running
 * - step=cancel: cancel the running sync
 */
class Run extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::sync';

    /** Keep one dashboard request well under typical proxy timeouts. */
    private const DRAIN_BUDGET_SECONDS = 20;
    private const FINISH_WAIT_SECONDS = 2;

    public function __construct(
        Context $context,
        private FullSyncService $fullSyncService,
        private QueueDrainer $queueDrainer,
        private JsonFactory $jsonFactory,
    ) {
        parent::__construct($context);
    }

    public function execute()
    {
        $request = $this->getRequest();
        $step = (string) $request->getParam('step', 'status');
        $entity = (string) $request->getParam('entity', SyncMessage::ENTITY_PRODUCTS);

        if (!in_array($entity, [SyncMessage::ENTITY_PRODUCTS, SyncMessage::ENTITY_PAGES], true)) {
            return $this->respond(['success' => false, 'error' => 'Invalid entity']);
        }

        try {
            switch ($step) {
                case 'start':
                    return $this->respond(['success' => true, 'status' => $this->fullSyncService->start($entity)]);
                case 'cancel':
                    return $this->respond(['success' => true, 'status' => $this->fullSyncService->cancel($entity)]);
                case 'status':
                    return $this->handleStatus($entity, (bool) $request->getParam('drain', false));
                default:
                    return $this->respond(['success' => false, 'error' => 'Invalid step']);
            }
        } catch (LocalizedException $e) {
            return $this->respond(['success' => false, 'error' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return $this->respond(['success' => false, 'error' => 'Sync request failed: ' . $e->getMessage()]);
        }
    }

    private function handleStatus(string $entity, bool $drain): Json
    {
        $processed = false;
        $retryAfter = null;
        $error = null;

        if ($drain) {
            $result = $this->queueDrainer->processOne(
                RunTracker::FULL_QUEUE,
                self::DRAIN_BUDGET_SECONDS,
                self::FINISH_WAIT_SECONDS
            );
            $processed = $result['processed'];
            $retryAfter = $result['retry_after'];
            $error = $result['error'];
        }

        return $this->respond([
            'success' => true,
            'status' => $this->fullSyncService->getStatus($entity),
            'processed' => $processed,
            'retry_after' => $retryAfter,
            'chunk_error' => $error,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function respond(array $data): Json
    {
        return $this->jsonFactory->create()->setData($data);
    }
}
