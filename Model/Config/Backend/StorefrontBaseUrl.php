<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model\Config\Backend;

use Emporiqa\ChatAssistant\Model\StorefrontCheck;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;

/**
 * The Storefront base URL of a store view: empty, or an absolute http(s)
 * address without a query or fragment, saved without a trailing slash.
 * A change drops the cached storefront check, so the dashboard checks the
 * new address.
 */
class StorefrontBaseUrl extends Value
{
    /**
     * @return $this
     * @throws LocalizedException
     */
    public function beforeSave()
    {
        $value = trim((string) $this->getValue());
        if ($value !== '') {
            $value = self::normalize($value);
            if ($value === null) {
                throw new LocalizedException(__(
                    'Storefront base URL must be a full address starting with https:// or http://, without "?" or "#", for example https://www.example.com.'
                ));
            }
        }
        $this->setValue($value);

        return parent::beforeSave();
    }

    /**
     * @return $this
     */
    public function afterSave()
    {
        if ($this->isValueChanged()) {
            $this->_cacheManager->remove(StorefrontCheck::CACHE_KEY);
        }

        return parent::afterSave();
    }

    /**
     * The address without its trailing slash, or null when it is not one.
     */
    public static function normalize(string $value): ?string
    {
        $parts = parse_url($value);
        if (!is_array($parts)
            || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || (string) ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || strpbrk($value, "?# \t\r\n") !== false
        ) {
            return null;
        }

        return rtrim($value, '/');
    }
}
