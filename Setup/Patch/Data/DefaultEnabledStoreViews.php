<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Setup\Patch\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface as ConfigWriter;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\Store\Model\Store;

/**
 * Default the "Enabled Store Views" config to every active, non-admin
 * store view, so the merchant can connect immediately without having to
 * pick views first. Only applied if the value is still empty: never
 * overrides a deliberate selection.
 *
 * Mirrors the PrestaShop default-all-shops behavior on install.
 */
class DefaultEnabledStoreViews implements DataPatchInterface
{
    private const XML_PATH_ENABLED_STORE_VIEWS = 'emporiqa/general/enabled_store_views';

    public function __construct(
        private ConfigWriter $configWriter,
        private ScopeConfigInterface $scopeConfig,
        private StoreRepositoryInterface $storeRepository,
    ) {}

    public function apply(): self
    {
        $current = (string) $this->scopeConfig->getValue(self::XML_PATH_ENABLED_STORE_VIEWS);
        if ($current !== '') {
            return $this;
        }

        $ids = [];
        foreach ($this->storeRepository->getList() as $store) {
            $id = (int) $store->getId();
            if ($id === Store::DEFAULT_STORE_ID) {
                continue;
            }
            if (!$store->getIsActive()) {
                continue;
            }
            $ids[] = $id;
        }

        if (empty($ids)) {
            return $this;
        }

        $this->configWriter->save(self::XML_PATH_ENABLED_STORE_VIEWS, implode(',', $ids));

        return $this;
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }
}
