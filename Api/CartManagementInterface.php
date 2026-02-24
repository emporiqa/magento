<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Api;

interface CartManagementInterface
{
    /**
     * Get the current cart contents.
     *
     * @return mixed[]
     */
    public function getCart(): array;

    /**
     * Add items to cart.
     *
     * @return mixed[]
     */
    public function addItems(): array;

    /**
     * Update an item quantity in the cart.
     *
     * @return mixed[]
     */
    public function updateItem(): array;

    /**
     * Remove an item from the cart.
     *
     * @return mixed[]
     */
    public function removeItem(): array;

    /**
     * Clear all items from cart.
     *
     * @return mixed[]
     */
    public function clearCart(): array;

    /**
     * Get the checkout URL.
     *
     * @return mixed[]
     */
    public function getCheckoutUrl(): array;
}
