<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\StorefrontUrl;
use Magento\Backend\App\Area\FrontNameResolver;
use Magento\Catalog\Model\Product\Url as ProductUrl;
use Magento\Cms\Api\Data\PageInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\Template\Filter;
use Magento\Cms\Model\Template\FilterProvider;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class PageFormatterTest extends TestCase
{
    private PageFormatter $formatter;
    private Config&MockObject $config;
    private PageRepositoryInterface&MockObject $pageRepository;

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $this->pageRepository = $this->createMock(PageRepositoryInterface::class);
        $emulation = $this->createMock(Emulation::class);
        $filterProvider = $this->createMock(FilterProvider::class);
        $logger = $this->createMock(LoggerInterface::class);

        $this->config->method('getEnabledStoreViewIds')->willReturn([1]);
        $this->config->method('getLanguageCode')->willReturn('en-us');
        $this->config->method('getChannel')->willReturn('');

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.test/');
        $storeManager->method('getStore')->willReturn($store);

        // FilterProvider returns a filter that passes content through as-is
        $filter = $this->createMock(Filter::class);
        $filter->method('filter')->willReturnArgument(0);
        $filterProvider->method('getPageFilter')->willReturn($filter);

        $this->formatter = new PageFormatter(
            $this->config,
            $this->pageRepository,
            $emulation,
            $filterProvider,
            $logger,
            $this->frontendState(),
            $this->storefrontUrl($storeManager),
        );
    }

    public function testFormatPage(): void
    {
        $page = $this->createPageMock(15, 'About Us', 'about-us', '<p>We are a great company.</p>', [0]);
        $this->pageRepository->method('getById')->with(15)->willReturn($page);

        $events = $this->formatter->format($page);

        $this->assertCount(1, $events);
        $event = $events[0];
        $this->assertEquals('page.updated', $event['type']);
        $this->assertEquals('page-15', $event['data']['identification_number']);
        $this->assertEquals([''], $event['data']['channels']);
        $this->assertEquals(['en-us' => 'About Us'], $event['data']['titles']['']);
        // Content HTML is forwarded as-is — the formatter only strips noise
        // (script/style/noscript/comments), not structural markup.
        $this->assertEquals(['en-us' => '<p>We are a great company.</p>'], $event['data']['contents']['']);
        $this->assertEquals(['en-us' => 'https://shop.test/about-us'], $event['data']['links']['']);
    }

    public function testFormatNewPageUsesCreatedEventType(): void
    {
        $page = $this->createPageMock(20, 'New Page', 'new-page', '<p>Fresh content.</p>', [0]);
        $this->pageRepository->method('getById')->with(20)->willReturn($page);

        $events = $this->formatter->format($page, true);

        $this->assertCount(1, $events);
        $this->assertEquals('page.created', $events[0]['type']);
        $this->assertEquals('page-20', $events[0]['data']['identification_number']);
    }

    public function testFormatStripsNoiseButKeepsMarkup(): void
    {
        // Only script/style/noscript/comments are removed; structural HTML is
        // forwarded as-is (matches ProductFormatter::stripHtmlForText).
        $raw = "<style>.x{color:red}</style><h1>Hello</h1>"
            . "<!-- note --><script>alert(1)</script>"
            . "<p>World <strong>Bold</strong></p>";
        $page = $this->createPageMock(1, 'Test', 'test', $raw, [0]);
        $this->pageRepository->method('getById')->with(1)->willReturn($page);

        $events = $this->formatter->format($page);

        $this->assertEquals(
            '<h1>Hello</h1><p>World <strong>Bold</strong></p>',
            $events[0]['data']['contents']['']['en-us']
        );
    }

    public function testFormatPageRespectStoreAssignment(): void
    {
        $page = $this->createPageMock(5, 'Limited Page', 'limited', 'Content', [2]);

        $events = $this->formatter->format($page);

        $this->assertCount(0, $events);
    }

    public function testTheStoreViews404AndEnableCookiesPagesAreNotSent(): void
    {
        $page = $this->createPageMock(1, '404 Not Found', 'no-route', '<p>The page you requested was not found.</p>', [0]);
        $this->pageRepository->method('getById')->willReturn($page);
        $this->config->method('isSystemPage')->with(1, 1, 'no-route')->willReturn(true);

        $this->assertSame([], $this->formatter->format($page));
        $this->assertSame(0, $this->formatter->getFormatErrorCount(), 'left out on purpose, not a failure');
    }

    /**
     * @dataProvider emptyContents
     */
    public function testAPageWithoutTextIsNotSent(string $content): void
    {
        $page = $this->createPageMock(2, 'Home page', 'home', $content, [0]);
        $this->pageRepository->method('getById')->willReturn($page);

        $this->assertSame([], $this->formatter->format($page));
        $this->assertSame(0, $this->formatter->getFormatErrorCount());
    }

    public static function emptyContents(): array
    {
        return [
            'nothing' => [''],
            'whitespace' => ["  \n\t "],
            'empty markup' => ['<div class="row"><p>&nbsp;</p><p> </p></div>'],
            'an image only' => ['<p><img src="https://shop.test/media/banner.jpg" alt=""></p>'],
            'a script only' => ['<script>var a = 1;</script><style>p{}</style>'],
        ];
    }

    public function testOnlyTheStoreViewsWhereThePageIsContentAreSent(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 2, 3]);
        $config->method('getLanguageCode')->willReturnMap([[1, 'en-us'], [2, 'de-de'], [3, 'fr-fr']]);
        // Store views 1 and 2 on website "base", 3 alone on "eu".
        $config->method('getChannel')->willReturnMap([[1, 'base'], [2, 'base'], [3, 'eu']]);
        // The page is store view 2's 404 page and store view 3's cookie page.
        $config->method('isSystemPage')->willReturnCallback(fn (int $storeId) => $storeId !== 1);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.test/');
        $storeManager->method('getStore')->willReturn($store);
        $filter = $this->createMock(Filter::class);
        $filter->method('filter')->willReturnArgument(0);
        $filterProvider = $this->createMock(FilterProvider::class);
        $filterProvider->method('getPageFilter')->willReturn($filter);
        $formatter = new PageFormatter(
            $config,
            $this->pageRepository,
            $this->createMock(Emulation::class),
            $filterProvider,
            $this->createMock(LoggerInterface::class),
            $this->frontendState(),
            $this->storefrontUrl($storeManager),
        );
        $page = $this->createPageMock(7, 'Help', 'help', '<p>How can we help?</p>', [0]);
        $this->pageRepository->method('getById')->willReturn($page);

        $events = $formatter->format($page);

        $this->assertSame(['base'], $events[0]['data']['channels']);
        $this->assertSame(['base' => ['en-us' => 'Help']], $events[0]['data']['titles']);
        $this->assertSame(['base' => ['en-us' => '<p>How can we help?</p>']], $events[0]['data']['contents']);
    }

    public function testLinksInThePageFollowTheStorefrontBaseUrl(): void
    {
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            fn ($type = 'link') => 'https://shop.test/' . ($type === 'media' ? 'media/' : '')
        );
        $storeManager->method('getStore')->willReturn($store);
        $filter = $this->createMock(Filter::class);
        $filter->method('filter')->willReturnArgument(0);
        $filterProvider = $this->createMock(FilterProvider::class);
        $filterProvider->method('getPageFilter')->willReturn($filter);
        $formatter = new PageFormatter(
            $this->config,
            $this->pageRepository,
            $this->createMock(Emulation::class),
            $filterProvider,
            $this->createMock(LoggerInterface::class),
            $this->frontendState(),
            $this->storefrontUrl($storeManager, [1 => 'https://www.front.test']),
        );
        $page = $this->createPageMock(
            8,
            'Help',
            'help',
            '<p><a href="/returns">Returns</a>, <a href="/media/form.pdf">form</a></p>'
        );
        $this->pageRepository->method('getById')->willReturn($page);

        $this->assertSame(
            '<p><a href="https://www.front.test/returns">Returns</a>,'
            . ' <a href="https://shop.test/media/form.pdf">form</a></p>',
            $formatter->format($page)[0]['data']['contents']['']['en-us']
        );
    }

    public function testFormatForDeletion(): void
    {
        $page = $this->createPageMock(15);

        $events = $this->formatter->formatForDeletion($page);

        $this->assertCount(1, $events);
        $this->assertEquals('page.deleted', $events[0]['type']);
        $this->assertEquals('page-15', $events[0]['data']['identification_number']);
        $this->assertArrayNotHasKey('language', $events[0]['data']);
        $this->assertArrayNotHasKey('channel', $events[0]['data']);
    }

    public function testFormatAllStoresAssignment(): void
    {
        $page = $this->createPageMock(10, 'Global Page', 'global', 'Content for all', [0]);
        $this->pageRepository->method('getById')->with(10)->willReturn($page);

        $events = $this->formatter->format($page);

        $this->assertCount(1, $events);
        $this->assertEquals('page-10', $events[0]['data']['identification_number']);
        $this->assertArrayHasKey('', $events[0]['data']['titles']);
        $this->assertEquals('Global Page', $events[0]['data']['titles']['']['en-us']);
    }

    /**
     * A page link that lands in the admin (a store base URL misconfigured
     * to the backend) is dropped, never sent to shoppers.
     */
    public function testAdminPageLinkIsDropped(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1]);
        $config->method('getLanguageCode')->willReturn('en-us');
        $config->method('getChannel')->willReturn('');
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://shop.test/admin_3k05m86/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $filter = $this->createMock(Filter::class);
        $filter->method('filter')->willReturnArgument(0);
        $filterProvider = $this->createMock(FilterProvider::class);
        $filterProvider->method('getPageFilter')->willReturn($filter);
        $page = $this->createPageMock(15, 'About Us', 'about-us', '<p>Hi</p>', [0]);
        $this->pageRepository->method('getById')->willReturn($page);

        $formatter = new PageFormatter(
            $config,
            $this->pageRepository,
            $this->createMock(Emulation::class),
            $filterProvider,
            $this->createMock(LoggerInterface::class),
            $this->frontendState(),
            $this->storefrontUrl($storeManager),
        );

        $data = $formatter->format($page)[0]['data'];

        $this->assertSame('{}', json_encode($data['links']['']));
    }

    /**
     * A store view whose storefront Magento does not render gets its page
     * links on the Storefront base URL, with the page identifier as the path.
     * Another store view without one keeps Magento's own base.
     */
    public function testPageLinkUsesTheStorefrontBaseUrlOfItsStoreView(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1, 2]);
        $config->method('getLanguageCode')->willReturnCallback(fn ($id) => $id === 1 ? 'en-us' : 'de-de');
        $config->method('getChannel')->willReturn('');
        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturn('https://m2.shop.test/');
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);
        $filter = $this->createMock(Filter::class);
        $filter->method('filter')->willReturnArgument(0);
        $filterProvider = $this->createMock(FilterProvider::class);
        $filterProvider->method('getPageFilter')->willReturn($filter);
        $page = $this->createPageMock(15, 'About Us', 'about-us', '<p>Hi</p>', [0]);
        $this->pageRepository->method('getById')->willReturn($page);

        $formatter = new PageFormatter(
            $config,
            $this->pageRepository,
            $this->createMock(Emulation::class),
            $filterProvider,
            $this->createMock(LoggerInterface::class),
            $this->frontendState(),
            $this->storefrontUrl($storeManager, [1 => 'https://www.shop.test']),
        );

        $links = $formatter->format($page)[0]['data']['links'][''];

        $this->assertSame('https://www.shop.test/about-us', $links['en-us']);
        $this->assertSame('https://m2.shop.test/about-us', $links['de-de']);
    }

    /**
     * @param array<int, string> $storefrontBases Storefront base URL per store view id
     */
    private function storefrontUrl(StoreManagerInterface $storeManager, array $storefrontBases = []): StorefrontUrl
    {
        $frontName = $this->createMock(FrontNameResolver::class);
        $frontName->method('getFrontName')->willReturn('admin_3k05m86');
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            fn ($path, $scope = null, $storeId = null) => $path === StorefrontUrl::XML_PATH_STOREFRONT_BASE_URL
                ? ($storefrontBases[(int) $storeId] ?? null)
                : null
        );

        return new StorefrontUrl(
            $this->createMock(ProductUrl::class),
            $frontName,
            $this->createMock(LoggerInterface::class),
            $scopeConfig,
            $storeManager,
        );
    }

    /** A page is its text: one that breaks is not sent, and Emporiqa keeps the last good one. */
    public function testAPageThatBreaksIsNotSentAndLeavesNoAreaBehind(): void
    {
        $filter = $this->createMock(Filter::class);
        $filter->method('filter')->willThrowException(new \Error('Call to a member function getId() on null'));
        $filterProvider = $this->createMock(FilterProvider::class);
        $filterProvider->method('getPageFilter')->willReturn($filter);
        $appState = $this->createMock(\Magento\Framework\App\State::class);
        $appState->method('getAreaCode')->willReturn('crontab');
        $thrown = null;
        $appState->method('emulateAreaCode')->willReturnCallback(
            function (string $area, callable $callback) use (&$thrown): string {
                try {
                    return $callback();
                } catch (\Throwable $e) {
                    $thrown = $e;
                    throw $e;
                }
            }
        );
        $page = $this->createPageMock(15, 'About Us', 'about-us', '{{block}}');
        $this->pageRepository->method('getById')->willReturn($page);
        $formatter = new PageFormatter(
            $this->config,
            $this->pageRepository,
            $this->createMock(Emulation::class),
            $filterProvider,
            $this->createMock(LoggerInterface::class),
            $appState,
            $this->storefrontUrl($this->createMock(StoreManagerInterface::class)),
        );

        $this->assertSame([], $formatter->format($page));
        $this->assertSame(1, $formatter->getFormatErrorCount());
        // Up to Magento 2.4.6 emulateAreaCode() restores its area after an \Exception only.
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
    }

    private function createPageMock(
        int $id,
        string $title = '',
        string $identifier = '',
        string $content = '',
        array $storeIds = [0],
    ): PageInterface&MockObject {
        $page = $this->getMockBuilder(PageInterface::class)
            ->addMethods(['getStoreId'])
            ->getMockForAbstractClass();
        $page->method('getId')->willReturn($id);
        $page->method('getTitle')->willReturn($title);
        $page->method('getIdentifier')->willReturn($identifier);
        $page->method('getContent')->willReturn($content);
        $page->method('getStoreId')->willReturn($storeIds);

        return $page;
    }

    private function frontendState(): \Magento\Framework\App\State
    {
        $state = $this->createMock(\Magento\Framework\App\State::class);
        $state->method('getAreaCode')->willReturn('frontend');

        return $state;
    }
}
