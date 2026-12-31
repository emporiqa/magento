<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\ConnectService;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Connect: the actions base URL goes along (https only), the PKCE verifier
 * outlives the claim until /connect/exchange returns (Emporiqa's origin
 * proof needs it meanwhile), a 409's sentence reaches the merchant, and
 * the rules status Emporiqa answers is kept.
 */
class ConnectServiceTest extends TestCase
{
    private Curl&MockObject $curl;
    private AdapterInterface&MockObject $db;
    private FlagManager&MockObject $flags;
    private ?array $savedFlag = null;
    private string $baseUrl = 'https://shop.example/';
    /** @var string[] */
    private array $deleted = [];
    /** @var string[] Config paths fixed in a file */
    private array $locked = [];

    private function service(int $claimed = 1): ConnectService
    {
        $this->curl = $this->createMock(Curl::class);
        $select = $this->createMock(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $this->db = $this->createMock(AdapterInterface::class);
        $this->db->method('select')->willReturn($select);
        $this->db->method('update')->willReturn($claimed);
        $this->db->method('fetchOne')->willReturn('the-verifier');
        $this->db->method('delete')->willReturnCallback(function ($table, $where) {
            $this->deleted[] = (string) json_encode($where);
            return 1;
        });
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->db);
        $resource->method('getTableName')->willReturnArgument(0);

        $store = $this->createMock(Store::class);
        $store->method('getBaseUrl')->willReturnCallback(
            fn ($type = 'link', $secure = null) => $type === \Magento\Framework\UrlInterface::URL_TYPE_DIRECT_LINK
                ? $this->baseUrl
                : $this->baseUrl . 'default/'
        );
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getDefaultStoreView')->willReturn($store);
        $storeManager->method('getStore')->willReturn($store);

        $this->flags = $this->createMock(FlagManager::class);
        $this->flags->method('saveFlag')->willReturnCallback(function ($code, $data) {
            $this->savedFlag = $data;
            return true;
        });
        $this->flags->method('getFlagData')->willReturnCallback(fn () => $this->savedFlag);

        $encryptor = $this->createMock(EncryptorInterface::class);
        $encryptor->method('encrypt')->willReturnArgument(0);
        $settingChecker = $this->createMock(SettingChecker::class);
        $settingChecker->method('isReadOnly')->willReturnCallback(fn ($path) => in_array($path, $this->locked, true));

        return new ConnectService(
            $resource,
            $this->createMock(WriterInterface::class),
            $this->createMock(ScopeConfigInterface::class),
            $storeManager,
            $this->curl,
            $this->createMock(LoggerInterface::class),
            $this->createMock(DeploymentConfig::class),
            $this->createMock(TypeListInterface::class),
            $this->createMock(ReinitableConfigInterface::class),
            $encryptor,
            $this->flags,
            $settingChecker,
        );
    }

    /**
     * After `app:config:dump` Magento reads them from the file: a new
     * connection would be ignored while Emporiqa already has a new secret.
     */
    public function testALockedStoreIdOrSecretIsNoticed(): void
    {
        $this->assertFalse($this->service()->areCredentialsLocked());

        foreach (['emporiqa/general/store_id', 'emporiqa/general/webhook_secret'] as $path) {
            $this->locked = [$path];
            $this->assertTrue($this->service()->areCredentialsLocked(), $path);
        }

        $this->locked = ['emporiqa/advanced/webhook_url'];
        $this->assertFalse($this->service()->areCredentialsLocked(), 'a developer locks this one on purpose');
    }

    /**
     * config.php is often kept in git, and what it holds overrides the admin's settings.
     */
    public function testTheCredentialsStayOutOfTheSharedConfigFile(): void
    {
        $di = simplexml_load_file(__DIR__ . '/../../../etc/di.xml');
        $names = static fn (string $kind): array => array_map('strval', $di->xpath(
            "type[@name='Magento\\Config\\Model\\Config\\TypePool']/arguments/argument[@name='{$kind}']/item[.='1']/@name"
        ));

        $this->assertSame(['emporiqa/general/webhook_secret'], $names('sensitive'));
        $this->assertSame(
            ['emporiqa/general/store_id', 'emporiqa/advanced/webhook_url', 'emporiqa/advanced/base_url'],
            $names('environment')
        );
    }

    /**
     * The REST base on the direct link base: no store code (the mocked link
     * base adds one, the direct one does not), a subdirectory or index.php
     * kept. REST is what answers on a headless Magento.
     */
    public function testActionsBaseUrlIsTheRestBaseAndHttpsOnly(): void
    {
        $service = $this->service();
        $this->assertSame('https://shop.example/rest/V1/emporiqa/action/', $service->actionsBaseUrl());

        $this->baseUrl = 'https://shop.example/shop/index.php/';
        $this->assertSame('https://shop.example/shop/index.php/rest/V1/emporiqa/action/', $service->actionsBaseUrl());

        $this->baseUrl = 'http://shop.example/';
        $this->assertSame('', $service->actionsBaseUrl());
    }

    public function testExchangeSendsActionsBaseUrlAndKeepsRulesStatus(): void
    {
        $service = $this->service();
        $sent = null;
        $this->curl->method('post')->willReturnCallback(function ($url, $body) use (&$sent) {
            $sent = json_decode($body, true);
            // The proof runs while the exchange waits: the verifier must not be deleted yet.
            $this->assertSame([], $this->deleted);
        });
        $this->curl->method('getStatus')->willReturn(200);
        $this->curl->method('getBody')->willReturn((string) json_encode([
            'store_id' => 'st_1',
            'webhook_secret' => 's3cret',
            'webhook_url' => 'https://emporiqa.com/webhooks/sync/st_1/',
            'rules_available' => true,
            'live_rules' => ['order_status', 'Bad Key!'],
        ]));

        $this->assertTrue($service->exchange('state', 'code', 'https://shop.example'));

        $this->assertSame('the-verifier', $sent['code_verifier']);
        $this->assertSame('https://shop.example/rest/V1/emporiqa/action/', $sent['actions_base_url']);
        $this->assertSame(['available' => true, 'live' => ['order_status']], $service->getRulesStatus());
        $this->assertCount(1, $this->deleted, 'the nonce row is gone once the exchange returned');
    }

    public function testA409SentenceReachesTheMerchant(): void
    {
        $service = $this->service();
        $this->curl->method('getStatus')->willReturn(409);
        $this->curl->method('getBody')->willReturn('{"error":"Check your email. An owner must confirm the move.","status":"owner_confirmation_required"}');

        $this->assertFalse($service->exchange('state', 'code', 'https://shop.example'));
        $this->assertSame('Check your email. An owner must confirm the move.', $service->getMerchantError());
        $this->assertCount(1, $this->deleted);
    }

    public function testAClaimedOrExpiredStateIsRefused(): void
    {
        $service = $this->service(0);
        $this->curl->expects($this->never())->method('post');

        $this->assertFalse($service->exchange('state', 'code', 'https://shop.example'));
    }

    public function testAnAnswerWithoutRulesKeepsTheLastStatus(): void
    {
        $service = $this->service();
        $service->storeRulesStatus(['rules_available' => true, 'live_rules' => []]);
        $service->storeRulesStatus(['status' => 'dry_run']);

        $this->assertSame(['available' => true, 'live' => []], $service->getRulesStatus());

        $service->storeRulesStatus(['rules_available' => false, 'live_rules' => ['order_status']]);
        $this->assertSame(['available' => false, 'live' => []], $service->getRulesStatus());
    }
}
