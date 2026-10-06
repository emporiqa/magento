<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;

/**
 * Runs one action key through ActionEndpoint for the storefront controllers
 * under /emporiqa/action/ and sends its answer as-is, uncached.
 */
class HttpAnswer
{
    public function __construct(
        private HttpRequest $request,
        private RawFactory $rawFactory,
        private ActionEndpoint $endpoint,
    ) {}

    public function answer(string $key): Raw
    {
        [$code, $body, $headers] = $this->endpoint->handle(
            $key,
            (string) $this->request->getMethod(),
            (string) $this->request->getContent(),
            (string) $this->request->getHeader('X-Emporiqa-Action-Signature'),
        );

        $result = $this->rawFactory->create();
        $result->setHttpResponseCode($code);
        $result->setHeader('Content-Type', 'application/json', true);
        $result->setHeader('Cache-Control', 'no-store', true);
        foreach ($headers as $name => $value) {
            $result->setHeader($name, $value, true);
        }

        return $result->setContents($body);
    }
}
