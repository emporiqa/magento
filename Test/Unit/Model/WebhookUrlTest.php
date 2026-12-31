<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config\Backend\WebhookUrl;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\Context;
use Magento\Framework\Registry;
use PHPUnit\Framework\TestCase;

/**
 * The storefront loads the chat's script from this address, and orders go
 * there: an admin with only the Emporiqa right must not send them elsewhere.
 */
class WebhookUrlTest extends TestCase
{
    /**
     * @dataProvider accepted
     */
    public function testEmporiqasOwnAddressesAreSaved(string $value): void
    {
        $this->assertSame(trim($value), $this->save($value, 'https://emporiqa.com/webhooks/sync'));
    }

    public static function accepted(): array
    {
        return [
            'default' => ['https://emporiqa.com/webhooks/sync'],
            'subdomain, slash' => ['https://test.emporiqa.com/webhooks/sync/'],
            'spaces around' => [' https://emporiqa.com/webhooks/sync '],
            'capitals' => ['https://Emporiqa.com/webhooks/sync'],
        ];
    }

    /**
     * @dataProvider refused
     */
    public function testAnyOtherAddressIsRefused(string $value): void
    {
        $this->expectException(LocalizedException::class);
        $this->save($value, 'https://emporiqa.com/webhooks/sync');
    }

    public static function refused(): array
    {
        return [
            'http' => ['http://emporiqa.com/webhooks/sync'],
            'other host' => ['https://evil.example/webhooks/sync'],
            'host that starts the same' => ['https://emporiqa.com.evil.example/'],
            'host that ends the same' => ['https://notemporiqa.com/'],
            'credentials' => ['https://emporiqa.com@evil.example/'],
            'backslash' => ['https://evil.example\\.emporiqa.com/'],
            'port' => ['https://emporiqa.com:8443/'],
            'second line' => ["https://emporiqa.com/\nhttps://evil.example"],
            'empty' => [''],
        ];
    }

    /** The page is saved as a whole: an unchanged address must not stop its other settings. */
    public function testAnAddressSavedEarlierStays(): void
    {
        $this->assertSame('http://127.0.0.1:8099/sync/', $this->save('http://127.0.0.1:8099/sync/', 'http://127.0.0.1:8099/sync/'));
    }

    private function save(string $value, string $saved): string
    {
        $config = $this->createMock(ScopeConfigInterface::class);
        $config->method('getValue')->willReturn($saved);
        $context = $this->createMock(Context::class);
        $context->method('getEventDispatcher')
            ->willReturn($this->createMock(\Magento\Framework\Event\ManagerInterface::class));
        $model = new WebhookUrl(
            $context,
            $this->createMock(Registry::class),
            $config,
            $this->createMock(TypeListInterface::class)
        );
        $model->setValue($value);
        $model->beforeSave();

        return $model->getValue();
    }
}
