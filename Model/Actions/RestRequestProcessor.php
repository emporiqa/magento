<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Actions;

use Magento\Framework\Webapi\Rest\Request;
use Magento\Framework\Webapi\Rest\Response;
use Magento\Webapi\Controller\Rest\RequestProcessorInterface;

/**
 * Answers the ready-made rule actions on Magento's REST API, so they work
 * where only /rest is public (a storefront Magento does not render).
 *
 * Magento's own processor would JSON-encode the service's return value and
 * drop custom headers, which breaks the signature Emporiqa checks over the
 * exact body. This processor sits first in the REST processor pool
 * (etc/webapi_rest/di.xml) and sends ActionEndpoint's status, body and
 * headers untouched, like the storefront controllers do. Magento has already
 * matched the route in etc/webapi.xml (anonymous) when it runs.
 */
class RestRequestProcessor implements RequestProcessorInterface
{
    /** REST path (store code already removed) => ActionEndpoint key. */
    private const ROUTES = [
        'verify' => ActionEndpoint::KEY_VERIFY,
        'orderstatus' => ActionEndpoint::KEY_ORDER_STATUS,
        'customerprices' => ActionEndpoint::KEY_CUSTOMER_PRICES,
        'customerinfo' => ActionEndpoint::KEY_CUSTOMER_INFO,
        'ordersbyemail' => ActionEndpoint::KEY_ORDERS_BY_EMAIL,
    ];

    private const PATH_PATTERN =
        '#^/V1/emporiqa/action/(verify|orderstatus|customerprices|customerinfo|ordersbyemail)/?$#';

    public function __construct(
        private ActionEndpoint $endpoint,
        private Response $response,
    ) {}

    public function canProcess(Request $request)
    {
        return preg_match(self::PATH_PATTERN, (string) $request->getPathInfo()) === 1;
    }

    public function process(Request $request)
    {
        preg_match(self::PATH_PATTERN, (string) $request->getPathInfo(), $match);
        [$code, $body, $headers] = $this->endpoint->handle(
            self::ROUTES[$match[1] ?? 'verify'],
            (string) $request->getMethod(),
            (string) $request->getContent(),
            (string) $request->getHeader('X-Emporiqa-Action-Signature'),
        );

        $this->response->setHttpResponseCode($code);
        $this->response->setHeader('Content-Type', 'application/json', true);
        $this->response->setHeader('Cache-Control', 'no-store', true);
        foreach ($headers as $name => $value) {
            $this->response->setHeader($name, $value, true);
        }
        $this->response->setBody($body);
    }
}
