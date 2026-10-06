<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Template\FilterProvider;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

class PageFormatter
{
    /** Store views that failed to format, counted across this instance's lifetime. */
    private int $formatErrorCount = 0;

    public function __construct(
        private Config $config,
        private StoreManagerInterface $storeManager,
        private PageRepositoryInterface $pageRepository,
        private Emulation $emulation,
        private FilterProvider $filterProvider,
        private LoggerInterface $logger,
        private State $appState,
        private StorefrontUrl $storefrontUrl,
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

                    $renderedContent = $this->renderAsStorefront((string) ($storePage->getContent() ?? ''));
                    $contents[$language] = $this->stripHtmlForText($renderedContent);

                    $store = $this->storeManager->getStore($storeId);
                    $baseUrl = rtrim($store->getBaseUrl(), '/');
                    $identifier = $storePage->getIdentifier();
                    $link = $this->storefrontUrl->guard(
                        $baseUrl . '/' . ltrim($identifier, '/'),
                        ['page_id' => $pageId, 'store_id' => $storeId],
                    );
                    if ($link !== null) {
                        $links[$language] = $link;
                    }
                } catch (\Throwable $e) {
                    $this->formatErrorCount++;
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
            $allLinks[$channel] = $links ?: (object) [];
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
     * Render {{widget}}, {{block}}, {{store}}, {{media}} directives and Page
     * Builder content the way the storefront does.
     *
     * Widget templates exist only in the frontend area. Rendered from the
     * admin, the CLI or a queue consumer, a widget can't find its template,
     * and Magento's filter then replaces the page's WHOLE content with an
     * error message (developer mode) or "We're sorry, an error has occurred
     * while generating this content." (production). So render in the
     * frontend area, and treat that error output as a failure rather than
     * sending it as the page content.
     *
     * @throws \RuntimeException When the content could not be rendered
     */
    private function renderAsStorefront(string $content): string
    {
        if ($content === '') {
            return '';
        }

        $render = fn (): string => (string) $this->filterProvider->getPageFilter()->filter($content);
        try {
            $area = $this->appState->getAreaCode();
        } catch (LocalizedException $e) {
            $area = null;
        }
        $rendered = $area === Area::AREA_FRONTEND
            ? $render()
            : $this->appState->emulateAreaCode(Area::AREA_FRONTEND, $render);

        if (str_starts_with($rendered, 'Error filtering template')
            || $rendered === (string) __("We're sorry, an error has occurred while generating this content.")
        ) {
            throw new \RuntimeException('Rendering the page content failed: ' . mb_substr($rendered, 0, 300));
        }

        return $rendered;
    }

    /**
     * How many store-view formatting errors this instance has swallowed so
     * far; see ProductFormatter::getFormatErrorCount().
     */
    public function getFormatErrorCount(): int
    {
        return $this->formatErrorCount;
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
