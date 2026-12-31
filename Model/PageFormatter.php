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
use Psr\Log\LoggerInterface;

class PageFormatter
{
    /** Store views that failed to format, counted across this instance's lifetime. */
    private int $formatErrorCount = 0;

    public function __construct(
        private Config $config,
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
     * A store view where the page is its 404 or "Enable Cookies" page, or
     * where it has no text, is left out; with none left the page is not sent
     * (a full sync then removes it from Emporiqa, a live update deletes it).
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

        $leftOut = [];
        foreach ($channelGroups as $channel => $storeViewIds) {
            $channel = (string) $channel;
            $titles = [];
            $contents = [];
            $links = [];
            $skipped = 0;

            foreach ($storeViewIds as $storeId) {
                $language = $this->config->getLanguageCode($storeId);

                $this->emulation->startEnvironmentEmulation($storeId, \Magento\Framework\App\Area::AREA_FRONTEND, true);

                try {
                    $storePage = $this->pageRepository->getById($pageId);

                    // The store view's 404 and "Enable Cookies" pages are not
                    // content, and a page without text has nothing to answer from.
                    if ($this->config->isSystemPage((int) $storeId, $pageId, (string) $storePage->getIdentifier())) {
                        $skipped++;
                        continue;
                    }
                    $renderedContent = $this->renderAsStorefront((string) ($storePage->getContent() ?? ''));
                    $content = $this->stripHtmlForText($renderedContent);
                    if (!self::hasText($content)) {
                        $skipped++;
                        continue;
                    }

                    $titles[$language] = $storePage->getTitle();
                    $context = ['page_id' => $pageId, 'store_id' => $storeId];
                    $contents[$language] = $this->storefrontUrl->typedLinks($content, (int) $storeId, $context);

                    $link = $this->storefrontUrl->pageUrl(
                        (int) $storeId,
                        (string) $storePage->getIdentifier(),
                        $context,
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
                if ($skipped === count($storeViewIds)) {
                    $leftOut[] = $channel;
                }
                continue;
            }

            $allTitles[$channel] = $titles;
            $allContents[$channel] = $contents;
            $allLinks[$channel] = $links ?: (object) [];
        }

        if (empty($allTitles)) {
            return [];
        }
        $channels = array_values(array_filter(
            $channels,
            static fn ($channel) => !in_array((string) $channel, $leftOut, true)
        ));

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

        $render = function () use ($content): string {
            try {
                return (string) $this->filterProvider->getPageFilter()->filter($content);
            } catch (\Throwable $e) {
                // Up to Magento 2.4.6 the emulated area below stays set after an \Error.
                throw new \RuntimeException('Rendering the page content failed: ' . $e->getMessage(), 0, $e);
            }
        };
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
    /**
     * Whether stripped page HTML has any visible text (an image or an empty
     * block alone has none).
     */
    private static function hasText(string $html): bool
    {
        // Entities count as blanks: a page of only &nbsp; has no text.
        $text = preg_replace('/&(?:[a-z][a-z0-9]*|#[0-9]+|#x[0-9a-f]+);|[\s\x{00A0}\x{200B}]+/iu', ' ', strip_tags($html));

        return trim((string) $text) !== '';
    }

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
