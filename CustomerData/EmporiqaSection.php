<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\CustomerData;

use Emporiqa\ChatAssistant\Model\Config;
use Magento\Customer\CustomerData\SectionSourceInterface;
use Magento\Customer\Model\Session as CustomerSession;

class EmporiqaSection implements SectionSourceInterface
{
    public function __construct(
        private Config $config,
        private CustomerSession $customerSession,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function getSectionData(): array
    {
        $secret = $this->config->getWebhookSecret();
        if (empty($secret) || !$this->customerSession->isLoggedIn()) {
            return ['user_id' => null];
        }

        $userId = (string) $this->customerSession->getCustomerId();

        return ['user_id' => self::generateUserToken($userId, $secret)];
    }

    public static function generateUserToken(string $userId, string $webhookSecret): string
    {
        $payload = json_encode(
            ['uid' => $userId, 'ts' => time()],
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $encodedPayload = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $encodedPayload, $webhookSecret);

        return $encodedPayload . '.' . $signature;
    }
}
