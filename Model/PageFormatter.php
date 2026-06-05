<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Template\FilterProvider;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class PageFormatter
{
    public function __construct(
        private Config $config,
        private StoreManagerInterface $storeManager,
        private PageRepositoryInterface $pageRepository,
        private Emulation $emulation,
        private FilterProvider $filterProvider,
        private LoggerInterface $logger,
    ) {}

    /**
     * Format a CMS page as a single consolidated event with nested translations.
     *
     * @return array<int, array<string, mixed>>
     */
    public function format(PageInterface $page, bool $isNew = false): array
    {
        $enabledStoreViews = $this->config->getEnabledStoreViewIds();
        if (empty($enabledStoreViews)) {
            return [];
        }

        $pageStoreIds = $page->getStoreId();
        if (!is_array($pageStoreIds)) {
            $pageStoreIds = [$pageStoreIds];
        }
        $isAllStores = in_array(0, $pageStoreIds, false);

        // Group enabled store views by channel
        $channelGroups = [];
        foreach ($enabledStoreViews as $storeId) {
            if (!$isAllStores && !in_array($storeId, $pageStoreIds, false)) {
                continue;
            }
            $channel = $this->config->getChannel($storeId);
            $channelGroups[$channel][] = $storeId;
        }

        if (empty($channelGroups)) {
            return [];
        }

        $channels = array_keys($channelGroups);
        $pageId = (int) $page->getId();
        $allTitles = [];
        $allContents = [];
        $allLinks = [];

        foreach ($channelGroups as $channel => $storeViewIds) {
            $channel = (string) $channel;
            $titles = [];
            $contents = [];
            $links = [];

            foreach ($storeViewIds as $storeId) {
                $language = $this->config->getLanguageCode($storeId);

                $this->emulation->startEnvironmentEmulation($storeId, \Magento\Framework\App\Area::AREA_FRONTEND, true);

                try {
                    $storePage = $this->pageRepository->getById($pageId);

                    $titles[$language] = $storePage->getTitle();

                    // Resolve {{block}}, {{widget}}, {{store}}, {{media}} directives
                    $rawContent = $storePage->getContent() ?? '';
                    $renderedContent = $this->filterProvider->getPageFilter()->filter($rawContent);
                    $contents[$language] = $this->stripHtmlForText($renderedContent);

                    $store = $this->storeManager->getStore($storeId);
                    $baseUrl = rtrim($store->getBaseUrl(), '/');
                    $identifier = $storePage->getIdentifier();
                    $links[$language] = $baseUrl . '/' . ltrim($identifier, '/');
                } catch (\Throwable $e) {
                    $this->logger->error('Failed to format page for store view', [
                        'page_id' => $pageId,
                        'store_id' => $storeId,
                        'error' => $e->getMessage(),
                    ]);
                } finally {
                    $this->emulation->stopEnvironmentEmulation();
                }
            }

            if (empty($titles)) {
                continue;
            }

            $allTitles[$channel] = $titles;
            $allContents[$channel] = $contents;
            $allLinks[$channel] = $links;
        }

        if (empty($allTitles)) {
            return [];
        }

        return [
            [
                'type' => $isNew ? 'page.created' : 'page.updated',
                'data' => [
                    'identification_number' => 'page-' . $pageId,
                    'channels' => $channels,
                    'titles' => $allTitles,
                    'contents' => $allContents,
                    'links' => $allLinks,
                ],
            ],
        ];
    }

    /**
     * Format page deletion event.
     *
     * @return array<int, array<string, mixed>>
     */
    public function formatForDeletion(PageInterface $page): array
    {
        return [
            [
                'type' => 'page.deleted',
                'data' => ['identification_number' => 'page-' . $page->getId()],
            ],
        ];
    }

    /**
     * Strip Magento-specific noise (`<style>` / `<script>` / `<noscript>` /
     * HTML comments) from raw page HTML and forward the rest to Emporiqa
     * as-is. Mirrors ProductFormatter — see the docblock there for the
     * full rationale.
     */
    private function stripHtmlForText(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $cleaned = preg_replace('#<(style|script|noscript)\b[^>]*>.*?</\1>#is', '', $html);
        $cleaned = preg_replace('#<!--.*?-->#s', '', (string) $cleaned);
        return trim((string) $cleaned);
    }
}
