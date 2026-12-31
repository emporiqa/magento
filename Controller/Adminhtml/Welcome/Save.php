<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Controller\Adminhtml\Welcome;

use Emporiqa\ChatAssistant\Model\Source\ProductAttributes;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;

/**
 * Pre-Connect setup form handler. The welcome dashboard renders two
 * decision fields (Enabled Store Views, Brand Attribute) ahead of the
 * Connect button so the merchant commits the catalog-shape decisions
 * before the OAuth round-trip. This controller persists the form and
 * hands off to the connect/initiate redirect.
 */
class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Emporiqa_ChatAssistant::connect';

    private const XML_PATH_ENABLED_STORE_VIEWS = 'emporiqa/general/enabled_store_views';
    private const XML_PATH_BRAND_ATTRIBUTE = 'emporiqa/sync/brand_attribute';

    public function __construct(
        Context $context,
        private ConfigWriter $configWriter,
        private TypeListInterface $cacheTypeList,
        private ReinitableConfigInterface $reinitableConfig,
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $request = $this->getRequest();

        $storeViews = $request->getParam('enabled_store_views', []);
        if (!is_array($storeViews)) {
            $storeViews = [];
        }
        $storeViews = array_values(array_unique(array_map('intval', $storeViews)));
        $storeViews = array_filter($storeViews, static fn ($v) => $v > 0);

        $brandAttribute = trim((string) $request->getParam('brand_attribute', ''));

        // Persist. Empty enabled_store_views is allowed (DefaultEnabledStoreViews
        // patch already populated a sensible default at install time; the
        // merchant can intentionally choose nothing here and revisit later).
        if (!empty($storeViews)) {
            $this->configWriter->save(
                self::XML_PATH_ENABLED_STORE_VIEWS,
                implode(',', $storeViews)
            );
        }

        // Brand attribute IS allowed to be empty (some catalogs have no brand).
        // A code the form does not offer (such as cost) would reach the chat.
        $offered = $this->_objectManager->get(ProductAttributes::class)->toOptionArray();
        if (in_array($brandAttribute, array_column($offered, 'value'), true)) {
            $this->configWriter->save(self::XML_PATH_BRAND_ATTRIBUTE, $brandAttribute);
        }

        // Make sure the next request (the Initiate redirect target, which then
        // hands off to emporiqa.com) sees the fresh values — without this the
        // scopeConfig cache can return the pre-save state.
        $this->cacheTypeList->cleanType('config');
        $this->reinitableConfig->reinit();

        // Enabled store views decide where the widget renders; cached
        // storefront pages (and the cached empty widget block) predate
        // this choice, so drop them or the widget stays missing until a
        // manual cache flush.
        $this->cacheTypeList->cleanType('full_page');
        $this->cacheTypeList->cleanType('block_html');

        /** @var Redirect $redirect */
        $redirect = $this->resultFactory->create(ResultFactory::TYPE_REDIRECT);
        return $redirect->setPath('emporiqa/connect/initiate');
    }
}
