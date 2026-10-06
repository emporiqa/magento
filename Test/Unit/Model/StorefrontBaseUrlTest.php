<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model;

use Emporiqa\ChatAssistant\Model\Config\Backend\StorefrontBaseUrl;
use PHPUnit\Framework\TestCase;

class StorefrontBaseUrlTest extends TestCase
{
    /**
     * @dataProvider values
     */
    public function testNormalize(string $value, ?string $expected): void
    {
        $this->assertSame($expected, StorefrontBaseUrl::normalize($value));
    }

    public static function values(): array
    {
        return [
            'https' => ['https://www.example.com', 'https://www.example.com'],
            'trailing slash dropped' => ['https://www.example.com/', 'https://www.example.com'],
            'with a path' => ['https://www.example.com/us/', 'https://www.example.com/us'],
            'http' => ['http://localhost:3000', 'http://localhost:3000'],
            'no scheme' => ['www.example.com', null],
            'other scheme' => ['ftp://www.example.com', null],
            'query' => ['https://www.example.com/?a=1', null],
            'empty query' => ['https://www.example.com/?', null],
            'fragment' => ['https://www.example.com/#top', null],
            'credentials' => ['https://user:pw@www.example.com', null],
            'space' => ['https://www.example .com', null],
            'javascript' => ['javascript:alert(1)', null],
        ];
    }
}
