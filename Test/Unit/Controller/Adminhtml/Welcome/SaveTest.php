<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Controller\Adminhtml\Welcome;

use Emporiqa\ChatAssistant\Controller\Adminhtml\Connect\Initiate;
use Emporiqa\ChatAssistant\Controller\Adminhtml\Welcome\Save;
use Emporiqa\ChatAssistant\Model\Source\ProductAttributes;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\ReinitableConfigInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\ObjectManagerInterface;
use PHPUnit\Framework\TestCase;

class SaveTest extends TestCase
{
    /**
     * Any other code, such as cost, would send that attribute's value to the chat as the brand.
     *
     * @dataProvider brands
     */
    public function testOnlyAnOfferedBrandAttributeIsSaved(string $posted, array $saved): void
    {
        $request = $this->createMock(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            fn (string $key, $default = null) => $key === 'brand_attribute' ? $posted : $default
        );
        $attributes = $this->createMock(ProductAttributes::class);
        $attributes->method('toOptionArray')->willReturn([
            ['value' => '', 'label' => 'None'],
            ['value' => 'manufacturer', 'label' => 'Manufacturer'],
        ]);
        $objectManager = $this->createMock(ObjectManagerInterface::class);
        $objectManager->method('get')->with(ProductAttributes::class)->willReturn($attributes);
        $redirect = $this->createMock(Redirect::class);
        $redirect->method('setPath')->willReturnSelf();
        $resultFactory = $this->createMock(ResultFactory::class);
        $resultFactory->method('create')->willReturn($redirect);
        $context = $this->createMock(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getObjectManager')->willReturn($objectManager);
        $context->method('getResultFactory')->willReturn($resultFactory);
        $written = [];
        $writer = $this->createMock(WriterInterface::class);
        $writer->method('save')->willReturnCallback(function ($path, $value) use (&$written): void {
            $written[$path] = $value;
        });

        (new Save(
            $context,
            $writer,
            $this->createMock(TypeListInterface::class),
            $this->createMock(ReinitableConfigInterface::class)
        ))->execute();

        $this->assertSame($saved, $written);
    }

    public static function brands(): array
    {
        return [
            'offered' => ['manufacturer', ['emporiqa/sync/brand_attribute' => 'manufacturer']],
            'none' => ['', ['emporiqa/sync/brand_attribute' => '']],
            'not offered' => ['cost', []],
        ];
    }

    /** The form ends in the connect flow, so it needs the same right. */
    public function testTheFormNeedsTheConnectRight(): void
    {
        $this->assertSame(Initiate::ADMIN_RESOURCE, Save::ADMIN_RESOURCE);
    }
}
