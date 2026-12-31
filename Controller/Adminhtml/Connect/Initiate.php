<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Connect;

use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ModuleVersion;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\UrlInterface;

/**
 * One-click connect — step 3 of the handshake spec.
 *
 * Mints a state token + PKCE verifier, persists the nonce, then 302s to
 * emporiqa.com/connect/start with a no-referrer policy so the admin URL
 * (with form key) doesn't leak.
 *
 * Mirrors PrestaShop's AdminEmporiqaConnectController::handleInitiate.
 */
class Initiate extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::connect';

    public function __construct(
        Context $context,
        private ConnectService $connectService,
        private UrlInterface $urlBuilder,
    ) {
        // $this->messageManager is inherited from the parent Action via
        // $context — declaring a private property of the same name collides
        // with the parent's protected one (PHP cannot narrow visibility).
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        // Emporiqa only calls https:// addresses, so the order lookup could never work.
        if ($this->connectService->actionsBaseUrl() === '') {
            $message = (string) __(
                'Magento builds this store\'s links with http://, and Emporiqa only calls https:// addresses. Set the Secure Base URL and Use Secure URLs on Storefront under Stores > Configuration > General > Web, then click Connect again.'
            );
            $this->connectService->setLastError('actions_url_not_https: ' . $message);
            $this->messageManager->addErrorMessage($message);
            return $this->redirectToSettings();
        }

        if ($this->connectService->areCredentialsLocked()) {
            $message = (string) __(
                'The Emporiqa Store ID or Connection Secret is fixed in app/etc/config.php, app/etc/env.php or an environment variable, so Magento would ignore a new connection. Remove store_id and webhook_secret under emporiqa > general there, run bin/magento app:config:import and bin/magento cache:flush, then click Connect again.'
            );
            $this->connectService->setLastError('credentials_locked: ' . $message);
            $this->messageManager->addErrorMessage($message);
            return $this->redirectToSettings();
        }

        $params = $this->connectService->mintHandshake();
        if ($params === null) {
            $this->connectService->setLastError('persist_failed');
            $this->messageManager->addErrorMessage(
                (string) __('Could not start the connect handshake. Please try again.')
            );
            return $this->redirectToSettings();
        }

        $shopOrigin = $this->connectService->shopOrigin();
        $callbackPath = $this->callbackPath();

        $query = http_build_query([
            'platform' => 'magento',
            'plugin_version' => ModuleVersion::VERSION,
            'shop_origin' => $shopOrigin,
            'return_path' => $callbackPath,
            'code_challenge' => $params['challenge'],
            'code_challenge_method' => 'S256',
            'state' => $params['state'],
            'shop_name' => $this->shopName(),
        ]);

        $target = rtrim($this->connectService->baseUrl(), '/') . '/connect/start?' . $query;

        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        // Don't leak the admin URL (with form key) to emporiqa.com.
        $redirect->setHeader('Referrer-Policy', 'no-referrer', true);
        $redirect->setUrl($target);
        return $redirect;
    }

    private function redirectToSettings(): Redirect
    {
        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        // On persist failure, land back on the dashboard. With no Store ID
        // saved yet, the dashboard renders the welcome hero where the Connect
        // button lives and the error reads naturally inline.
        $redirect->setPath('emporiqa/sync/index');
        return $redirect;
    }

    /**
     * Build the relative `return_path` for the callback URL. Django's
     * RETURN_PATH_ALLOWLIST for magento expects `/<admin>/emporiqa/connect/callback`.
     */
    private function callbackPath(): string
    {
        $absolute = $this->urlBuilder->getUrl('emporiqa/connect/callback');
        $parts = parse_url($absolute);
        $path = $parts['path'] ?? '/';
        // Trim any per-instance prefix Magento adds (rare; defensive).
        return $path;
    }

    private function shopName(): string
    {
        try {
            return (string) $this->_objectManager
                ->get(\Magento\Store\Model\StoreManagerInterface::class)
                ->getStore()
                ->getFrontendName();
        } catch (\Throwable $e) {
            return '';
        }
    }
}
