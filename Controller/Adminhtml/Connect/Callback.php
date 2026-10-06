<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Connect;

use Emporiqa\ChatAssistant\Model\ConnectService;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * One-click connect — step 6 of the handshake spec.
 *
 * Receives the 302 from emporiqa.com with (state, code, iss). The state
 * parameter IS the CSRF nonce: we minted it, persisted it, and consume
 * it atomically below. wp_verify_nonce / Magento form_key do NOT apply
 * because this is a third-party redirect, not a Magento-admin form post.
 *
 * Mirrors PrestaShop's AdminEmporiqaConnectController::handleCallback.
 */
class Callback extends Action implements HttpGetActionInterface, CsrfAwareActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::connect';

    public function __construct(
        Context $context,
        private ConnectService $connectService,
    ) {
        // $this->messageManager is inherited from the parent Action via
        // $context — declaring a private property of the same name collides
        // with the parent's protected one (PHP cannot narrow visibility).
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $iss = (string) $this->getRequest()->getParam('iss');
        $state = (string) $this->getRequest()->getParam('state');
        $code = (string) $this->getRequest()->getParam('code');
        $storeIdHint = (string) $this->getRequest()->getParam('emporiqa_store_id');

        if ($iss !== 'emporiqa.com') {
            $this->connectService->setLastError('invalid_iss: unexpected redirect source');
            $this->messageManager->addErrorMessage((string) __('Unexpected redirect source.'));
            return $this->redirectToWelcome();
        }

        if ($state === '' || $code === '') {
            $this->connectService->setLastError('missing_params');
            $this->messageManager->addErrorMessage((string) __('Callback missing required parameters.'));
            return $this->redirectToWelcome();
        }

        $ok = $this->connectService->exchange(
            $state,
            $code,
            $this->connectService->shopOrigin(),
            $storeIdHint
        );

        if (!$ok) {
            $merchantError = $this->connectService->getMerchantError();
            $this->messageManager->addErrorMessage(
                $merchantError !== ''
                    ? $merchantError
                    : (string) __('Connect failed. Click Connect to try again, or paste credentials manually.')
            );
            return $this->redirectToWelcome();
        }

        $this->messageManager->addSuccessMessage(
            (string) __('Connected to Emporiqa. Use the Sync Dashboard to send your catalog.')
        );
        return $this->redirectToDashboardOnSuccess();
    }

    /**
     * Single landing for both failure and success: the dashboard. When
     * not connected (failure path), the dashboard renders the welcome
     * hero with the Connect button and the inline error. When connected
     * (success path with `emporiqa_connected=1`), the dashboard renders
     * the sync UI with the green welcome card primed.
     */
    private function redirectToWelcome(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $redirect->setPath('emporiqa/sync/index');
        return $redirect;
    }

    private function redirectToDashboardOnSuccess(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        $redirect->setPath('emporiqa/sync/index', ['emporiqa_connected' => 1]);
        return $redirect;
    }

    // -------------------------------------------------------------------------
    // CSRF — disable form_key check; we use the state nonce instead.
    // -------------------------------------------------------------------------

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }
}
