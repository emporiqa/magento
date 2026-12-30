<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Api\CustomerTokenManagementInterface;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\CustomerToken;
use Emporiqa\ChatAssistant\Model\CustomerTokenManagement;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\Api\SimpleDataObjectConverter;
use Magento\Framework\App\State;
use Magento\Framework\Cache\FrontendInterface;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Reflection\DataObjectProcessor;
use Magento\Framework\Reflection\FieldNamer;
use Magento\Framework\Reflection\MethodsMap;
use Magento\Framework\Reflection\TypeCaster;
use Magento\Framework\Reflection\TypeProcessor;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\Webapi\ErrorProcessor;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Framework\Webapi\Rest\Response\RendererFactory;
use Magento\Framework\Webapi\ServiceInputProcessor;
use Magento\Framework\Webapi\ServiceOutputProcessor;
use Magento\Webapi\Controller\Rest\ParamOverriderCustomerId;
use Magento\Webapi\Controller\Rest\ParamsOverrider;
use Magento\Webapi\Model\Config\Converter;
use PHPUnit\Framework\TestCase;

/**
 * POST /V1/emporiqa/token, from the route in etc/webapi.xml to the JSON
 * answer, through Magento's own REST input and output classes: only they show
 * which customer id a request can bring in.
 */
class CustomerTokenManagementTest extends TestCase
{
    private const SECRET = 'test-secret';
    private const STORE = 'st_1';
    private const CUSTOMER = 77;
    private const OTHER_CUSTOMER = 5;

    private ObjectManager $objectManager;
    private Response $response;

    protected function setUp(): void
    {
        $this->objectManager = new ObjectManager($this);
        $this->response = new Response(
            $this->createMock(RendererFactory::class),
            $this->createMock(ErrorProcessor::class),
            $this->createMock(State::class)
        );
    }

    /** @return array<string, mixed> the declared methods of the route */
    private function route(): array
    {
        $dom = new \DOMDocument();
        $dom->load(dirname(__DIR__, 3) . '/etc/webapi.xml');
        $config = $this->objectManager->getObject(Converter::class)->convert($dom);

        return $config[Converter::KEY_ROUTES]['/V1/emporiqa/token'] ?? [];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed> the answer, as Magento encodes it
     */
    private function post(
        ?int $userType,
        ?int $userId,
        array $body = [],
        string $secret = self::SECRET,
        string $storeId = self::STORE,
    ): array {
        $userContext = $this->createMock(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn($userType);
        $userContext->method('getUserId')->willReturn($userId);
        $config = $this->createMock(Config::class);
        $config->method('getWebhookSecret')->willReturn($secret);
        $config->method('getStoreId')->willReturn($storeId);
        $service = new CustomerTokenManagement($userContext, new CustomerToken($config), $this->response);

        $typeProcessor = $this->objectManager->getObject(TypeProcessor::class);
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('load')->willReturn(false);
        $methodsMap = $this->objectManager->getObject(
            MethodsMap::class,
            ['cache' => $cache, 'typeProcessor' => $typeProcessor, 'fieldNamer' => new FieldNamer()]
        );
        $this->objectManager->setBackwardCompatibleProperty($methodsMap, 'serializer', new Json());

        $route = $this->route()['POST'];
        $class = $route[Converter::KEY_SERVICE][Converter::KEY_SERVICE_CLASS];
        $method = $route[Converter::KEY_SERVICE][Converter::KEY_SERVICE_METHOD];
        $overrider = new ParamsOverrider(
            ['%customer_id%' => new ParamOverriderCustomerId($userContext)],
            $this->objectManager->getObject(SimpleDataObjectConverter::class)
        );
        $input = $this->objectManager->getObject(
            ServiceInputProcessor::class,
            ['typeProcessor' => $typeProcessor, 'methodsMap' => $methodsMap]
        )->process($class, $method, $overrider->override($body, $route[Converter::KEY_DATA_PARAMETERS]));

        $output = $this->objectManager->getObject(ServiceOutputProcessor::class, [
            'dataObjectProcessor' => $this->objectManager->getObject(DataObjectProcessor::class, [
                'methodsMapProcessor' => $methodsMap,
                'typeCaster' => new TypeCaster(new Json()),
                'fieldNamer' => new FieldNamer(),
            ]),
            'methodsMapProcessor' => $methodsMap,
            'typeProcessor' => $typeProcessor,
        ]);

        return (array) $output->process($service->{$method}(...$input), $class, $method);
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        [$payload, $signature] = explode('.', $token);
        $this->assertSame(hash_hmac('sha256', $payload, self::SECRET), $signature);

        return json_decode((string) base64_decode(strtr($payload, '-_', '+/')), true);
    }

    public function testTheRouteIsPostOnlyForTheSignedInCustomer(): void
    {
        $route = $this->route();

        $this->assertSame(['POST'], array_keys($route));
        $this->assertSame(
            CustomerTokenManagementInterface::class,
            $route['POST'][Converter::KEY_SERVICE][Converter::KEY_SERVICE_CLASS]
        );
        $this->assertSame(['self' => true], $route['POST'][Converter::KEY_ACL_RESOURCES]);
        $this->assertSame(
            ['customerId' => [Converter::KEY_FORCE => true, Converter::KEY_VALUE => '%customer_id%']],
            $route['POST'][Converter::KEY_DATA_PARAMETERS]
        );
    }

    public function testTheInterfaceHasItsImplementation(): void
    {
        $di = simplexml_load_file(dirname(__DIR__, 3) . '/etc/di.xml');
        $preference = $di->xpath('preference[@for="' . CustomerTokenManagementInterface::class . '"]');

        $this->assertCount(1, $preference);
        $this->assertSame(CustomerTokenManagement::class, (string) $preference[0]['type']);
    }

    public function testASignedInCustomerGetsTheirToken(): void
    {
        $answer = $this->post(UserContextInterface::USER_TYPE_CUSTOMER, self::CUSTOMER);

        $this->assertSame(['token'], array_keys($answer));
        $claims = $this->claims($answer['token']);
        $this->assertSame('77', $claims['uid']);
        $this->assertSame(self::STORE, $claims['aud']);
        $this->assertEqualsWithDelta(time(), $claims['ts'], 5);
        $this->assertSame('no-store, private', $this->response->getHeader('Cache-Control')->getFieldValue());
    }

    /**
     * @dataProvider requestsNamingACustomer
     * @param array<string, mixed> $body
     */
    public function testACustomerIdInTheRequestIsIgnored(array $body): void
    {
        $answer = $this->post(UserContextInterface::USER_TYPE_CUSTOMER, self::CUSTOMER, $body);

        $this->assertSame('77', $this->claims($answer['token'])['uid']);
    }

    /**
     * Magento lets a full-access admin or integration token pass "self".
     *
     * @dataProvider requestsNamingACustomer
     * @param array<string, mixed> $body
     */
    public function testNobodyElseGetsATokenByNamingACustomer(array $body): void
    {
        $others = [
            'admin' => [UserContextInterface::USER_TYPE_ADMIN, self::OTHER_CUSTOMER],
            'integration' => [UserContextInterface::USER_TYPE_INTEGRATION, self::OTHER_CUSTOMER],
            'guest' => [UserContextInterface::USER_TYPE_GUEST, 0],
            'nobody' => [null, null],
        ];
        foreach ($others as $name => [$userType, $userId]) {
            try {
                $answer = $this->post($userType, $userId, $body);
            } catch (InputException $refused) {
                $answer = ['token' => ''];
            }
            $this->assertSame(['token' => ''], $answer, $name);
        }
    }

    /** A caller other than the REST route may not force the id. */
    public function testACustomerGetsNoTokenForAnotherCustomer(): void
    {
        $userContext = $this->createMock(UserContextInterface::class);
        $userContext->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_CUSTOMER);
        $userContext->method('getUserId')->willReturn(self::CUSTOMER);
        $config = $this->createMock(Config::class);
        $config->method('getWebhookSecret')->willReturn(self::SECRET);
        $config->method('getStoreId')->willReturn(self::STORE);
        $service = new CustomerTokenManagement($userContext, new CustomerToken($config), $this->response);

        $this->assertSame('', $service->create(self::OTHER_CUSTOMER)->getToken());
        $this->assertNotSame('', $service->create(self::CUSTOMER)->getToken());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function requestsNamingACustomer(): array
    {
        return [
            'nothing' => [[]],
            'camel case' => [['customerId' => self::OTHER_CUSTOMER]],
            'snake case' => [['customer_id' => self::OTHER_CUSTOMER]],
            'both' => [['customerId' => self::OTHER_CUSTOMER, 'customer_id' => self::OTHER_CUSTOMER]],
        ];
    }

    /** @dataProvider storesThatAreNotConnected */
    public function testAStoreThatIsNotConnectedAnswersAnEmptyToken(string $secret, string $storeId): void
    {
        $answer = $this->post(UserContextInterface::USER_TYPE_CUSTOMER, self::CUSTOMER, [], $secret, $storeId);

        $this->assertSame(['token' => ''], $answer);
        $this->assertSame('no-store, private', $this->response->getHeader('Cache-Control')->getFieldValue());
    }

    /** @return array<string, array{string, string}> */
    public function storesThatAreNotConnected(): array
    {
        return ['no secret' => ['', self::STORE], 'no store id' => [self::SECRET, '']];
    }
}
