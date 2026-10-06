<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\StorefrontCheck;
use Emporiqa\ChatAssistant\Model\StorefrontUrl;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\DataObject;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Framework\HTTP\Client\CurlFactory;
use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A headless Magento answers 404 on its own address for every storefront
 * page; the check must say so, and must stay quiet for anything it cannot
 * be sure of (a timeout, a 503, a password-protected staging site).
 */
class StorefrontCheckTest extends TestCase
{
    /** @var array<string, array{0: int, 1: string}|\Throwable> URL => [status, body] */
    private array $answers = [];
    /** @var string[] */
    private array $requested = [];
    private ?string $storefrontBase = null;
    private CacheInterface&MockObject $cache;
    private StorefrontCheck $check;

    protected function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('getEnabledStoreViewIds')->willReturn([1]);

        $collection = $this->createMock(Collection::class);
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn(new DataObject(['id' => 7]));
        $collections = $this->createMock(CollectionFactory::class);
        $collections->method('create')->willReturn($collection);

        $product = $this->createMock(Product::class);
        $repository = $this->createMock(ProductRepositoryInterface::class);
        $repository->method('getById')->willReturn($product);

        $storefrontUrl = $this->createMock(StorefrontUrl::class);
        $storefrontUrl->method('productUrl')->willReturnCallback(
            fn () => ($this->storefrontBase ?? 'https://m2.shop.test/') . 'blue-chair'
        );
        $storefrontUrl->method('storefrontBaseUrl')->willReturnCallback(fn () => $this->storefrontBase);

        $connect = $this->createMock(ConnectService::class);
        $connect->method('actionsBaseUrl')->willReturn('https://m2.shop.test/rest/V1/emporiqa/action/');

        $curls = $this->createMock(CurlFactory::class);
        $curls->method('create')->willReturnCallback(function () {
            $curl = $this->createMock(Curl::class);
            $answer = null;
            $curl->method('get')->willReturnCallback(function (string $url) use (&$answer) {
                $this->requested[] = $url;
                $answer = $this->answers[$url] ?? [200, '<html></html>'];
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }
            });
            $curl->method('getStatus')->willReturnCallback(function () use (&$answer) {
                return $answer[0];
            });
            $curl->method('getBody')->willReturnCallback(function () use (&$answer) {
                return $answer[1];
            });
            return $curl;
        });

        $this->cache = $this->createMock(CacheInterface::class);

        $this->check = new StorefrontCheck(
            $config,
            $collections,
            $repository,
            $storefrontUrl,
            $connect,
            $curls,
            $this->cache,
            new Json(),
            $this->createMock(LoggerInterface::class),
        );
    }

    private const VERIFY = 'https://m2.shop.test/rest/V1/emporiqa/action/verify';
    private const MODULE_ANSWER = [405, '{"status":"error","message_code":"invalid_field"}'];

    public function testAStorefrontMagentoServesWarnsNobody(): void
    {
        $this->answers[self::VERIFY] = self::MODULE_ANSWER;

        $result = $this->check->run();

        $this->assertSame(StorefrontCheck::OK, $result['products'][0]['status']);
        $this->assertSame(StorefrontCheck::OK, $result['actions']['status']);
        $this->assertSame([], $this->check->warnings($result));
    }

    /**
     * The live case: Magento on m2., storefront router off, everything 404.
     * The product warning points at the Storefront base URL and the embed
     * docs; the action warning says the Order status rule cannot work.
     */
    public function testAHeadlessMagentoWarnsAboutLinksAndOrderStatus(): void
    {
        $this->answers['https://m2.shop.test/blue-chair'] = [404, 'There has been an error processing your request'];
        $this->answers[self::VERIFY] = [404, ''];

        $warnings = $this->check->warnings($this->check->run());

        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('https://m2.shop.test/blue-chair answers 404', $warnings[0]);
        $this->assertStringContainsString('Storefront address', $warnings[0]);
        $this->assertStringContainsString('https://emporiqa.com/docs/widget-embedding/', $warnings[0]);
        $this->assertStringContainsString('Order status rule', $warnings[1]);
    }

    /**
     * With a Storefront base URL the product link is checked on it; a 404
     * there says the paths do not match, not "set a base URL".
     */
    public function testADeadLinkOnTheStorefrontBaseUrlSaysCheckThePaths(): void
    {
        $this->storefrontBase = 'https://www.shop.test/';
        $this->answers['https://www.shop.test/blue-chair'] = [404, ''];
        $this->answers[self::VERIFY] = self::MODULE_ANSWER;

        $warnings = $this->check->warnings($this->check->run());

        $this->assertContains('https://www.shop.test/blue-chair', $this->requested);
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('Check the Storefront base URL', $warnings[0]);
    }

    /**
     * @dataProvider uncertainAnswers
     */
    public function testAnUncertainAnswerWarnsNobody(array|\Throwable $answer): void
    {
        $this->answers['https://m2.shop.test/blue-chair'] = $answer;
        $this->answers[self::VERIFY] = $answer;

        $result = $this->check->run();

        $this->assertSame(StorefrontCheck::UNKNOWN, $result['products'][0]['status']);
        $this->assertSame(StorefrontCheck::UNKNOWN, $result['actions']['status']);
        $this->assertSame([], $this->check->warnings($result));
    }

    public static function uncertainAnswers(): array
    {
        return [
            'timeout' => [new \Exception('Operation timed out')],
            'maintenance' => [[503, '']],
            'protected staging' => [[401, '']],
            'some other 405 on the action' => [[405, '<html>Method not allowed</html>']],
        ];
    }

    public function testACachedResultIsUsedWithoutRequests(): void
    {
        $cached = ['products' => [['url' => 'https://m2.shop.test/x', 'status' => 'dead', 'code' => 404, 'base_set' => false]], 'actions' => null];
        $this->cache->method('load')->with(StorefrontCheck::CACHE_KEY)->willReturn(json_encode($cached));

        $this->assertSame($cached, $this->check->result());
        $this->assertSame([], $this->requested);
    }

    public function testAFreshResultIsCachedUnderTheConfigTag(): void
    {
        $this->cache->expects($this->once())->method('save')
            ->with($this->isType('string'), StorefrontCheck::CACHE_KEY, ['CONFIG'], 86400);

        $this->check->result();
    }
}
