<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Config\Backend;

use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * The address the catalog and orders are sent to. Its host also serves the
 * chat's script to the storefront, so it must be Emporiqa's. Any other host
 * is a developer's choice, made on the server (README, "Configuration").
 */
class WebhookUrl extends Value
{
    private const EMPORIQA_URL = '#^https://([a-z0-9-]+\.)*emporiqa\.com(/[^\s?\#]*)?$#iD';

    /**
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        // A value saved earlier must not keep the page's other settings from being saved.
        if ($value !== $this->getOldValue() && preg_match(self::EMPORIQA_URL, $value) !== 1) {
            throw new LocalizedException(__(
                'Webhook URL must start with https:// and be on emporiqa.com, for example https://emporiqa.com/webhooks/sync.'
            ));
        }
        $this->setValue($value);

        return parent::beforeSave();
    }
}
