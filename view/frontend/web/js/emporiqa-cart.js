/**
 * Emporiqa cart handler for in-chat cart operations (Magento 2).
 *
 * Provides window.EmporiqaCartHandler which the Emporiqa embed script calls
 * when a customer requests cart operations through the chat widget.
 *
 * Uses Magento REST API routes (/rest/V1/emporiqa/cart/*).
 * Same-origin cookies provide session identity.
 */
(function () {
  'use strict';

  var config = window.emporiqaConfig || {};
  var baseUrl = config.cartApiBaseUrl || '/rest/V1/emporiqa/cart';

  function reloadMiniCart() {
    if (typeof window.require === 'function' && typeof window.define === 'function') {
      window.require(['Magento_Customer/js/customer-data'], function (customerData) {
        customerData.reload(['cart'], true);
      });
      return;
    }
    // Hyvä reloads the customer sections (mini cart included) from the server
    // only when this cookie is gone; otherwise the event replays its stored copy.
    if (window.hyva && typeof window.hyva.setCookie === 'function') {
      window.hyva.setCookie('mage-cache-sessid', '', -1, true);
    }
    window.dispatchEvent(new CustomEvent('reload-customer-section-data'));
  }

  function buildResponse(success, extras) {
    return Object.assign({
      success: success,
      error: null,
      checkoutUrl: null,
      cart: null
    }, extras || {});
  }

  /**
   * Magento REST API strips associative keys from mixed[] returns,
   * so {success, checkoutUrl, cart} becomes [bool, url, cart]
   * and {success, error} becomes [bool, string].
   */
  function normalizeResponse(data) {
    if (!Array.isArray(data)) return data;
    var success = data[0];
    if (success) {
      return { success: true, checkoutUrl: data[1] || null, cart: data[2] || null };
    }
    return { success: false, error: data[1] || null };
  }

  function parseServerResponse(raw) {
    var data = normalizeResponse(raw);
    var cart = null;
    if (data.cart) {
      cart = {
        items: (data.cart.items || []).map(function (item) {
          return {
            product_id: item.product_id ? String(item.product_id) : null,
            variation_id: item.variation_id ? String(item.variation_id) : null,
            name: item.name || '',
            quantity: item.quantity || 0,
            unit_price: item.unit_price || 0,
            image_url: item.image_url || null,
            product_url: item.product_url || null
          };
        }),
        item_count: data.cart.item_count || 0,
        total: data.cart.total || 0,
        currency: data.cart.currency || ''
      };
    }

    return buildResponse(data.success, {
      checkoutUrl: data.checkoutUrl || null,
      cart: cart,
      error: data.success ? null : (data.error || data.message || null)
    });
  }

  /**
   * Double-submit CSRF token: the server compares this header against the
   * form_key cookie, which only same-origin code can read. Mirrors
   * Magento's own form-key-provider: mint the cookie client-side when a
   * fully-cached page hasn't set it yet.
   */
  function getFormKey() {
    var match = document.cookie.match(/(?:^|;\s*)form_key=([^;]*)/);
    if (match && match[1]) {
      return decodeURIComponent(match[1]);
    }
    var chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    var key = '';
    for (var i = 0; i < 16; i++) {
      key += chars.charAt(Math.floor(Math.random() * chars.length));
    }
    var secure = window.location.protocol === 'https:' ? '; secure' : '';
    document.cookie = 'form_key=' + key + '; path=/; samesite=lax' + secure;
    return key;
  }

  /**
   * Magento's REST API treats a session cookie as the signed-in customer
   * only on an AJAX request (Magento_Webapi's CustomerSessionUserContext
   * plugin). Without this header the request runs as a guest, and saving a
   * signed-in customer's cart fails with "Invalid state change requested".
   */
  var AJAX_HEADER = { 'X-Requested-With': 'XMLHttpRequest' };

  function getJson(url) {
    return fetch(url, { credentials: 'same-origin', headers: AJAX_HEADER });
  }

  async function postJson(url, body) {
    return fetch(url, {
      method: 'POST',
      headers: Object.assign({
        'Content-Type': 'application/json',
        'X-Emporiqa-Form-Key': getFormKey()
      }, AJAX_HEADER),
      credentials: 'same-origin',
      body: JSON.stringify(body || {})
    });
  }

  async function addToCart(items) {
    if (!items || !items.length) {
      return buildResponse(false, { error: 'No items provided' });
    }

    var payload = [];
    for (var i = 0; i < items.length; i++) {
      var entityId = items[i].variation_id || items[i].product_id;
      if (!entityId) {
        return buildResponse(false, { error: 'Item missing variation_id or product_id' });
      }
      payload.push({
        variation_id: String(entityId),
        quantity: Number(items[i].quantity) || 1
      });
    }

    var response = await postJson(baseUrl + '/add', { items: payload });
    if (!response.ok) {
      var errorText = '';
      try {
        var errorBody = await response.json();
        errorText = errorBody.error || errorBody.message || response.statusText;
      } catch (e) {
        errorText = response.statusText || 'Unknown error';
      }
      return buildResponse(false, { error: 'Failed to add item to cart: ' + errorText });
    }

    var result = parseServerResponse(await response.json());
    if (result.success) reloadMiniCart();
    return result;
  }

  async function updateCartItem(items) {
    if (!items || !items.length) {
      return buildResponse(false, { error: 'No items provided' });
    }

    var targetItem = items[0];
    var variationId = targetItem.variation_id || targetItem.product_id;
    if (!variationId) {
      return buildResponse(false, { error: 'Item missing variation_id or product_id' });
    }

    var response = await postJson(baseUrl + '/update', {
      variation_id: String(variationId),
      product_id: String(targetItem.product_id || ''),
      quantity: Number(targetItem.quantity) || 1
    });

    if (!response.ok) {
      var errorText = '';
      try {
        var errorBody = await response.json();
        errorText = errorBody.error || errorBody.message || response.statusText;
      } catch (e) {
        errorText = response.statusText || 'Unknown error';
      }
      return buildResponse(false, { error: 'Failed to update item: ' + errorText });
    }

    var result = parseServerResponse(await response.json());
    if (result.success) reloadMiniCart();
    return result;
  }

  async function removeFromCart(items) {
    if (!items || !items.length) {
      return buildResponse(false, { error: 'No items provided' });
    }

    var targetItem = items[0];
    var variationId = targetItem.variation_id || targetItem.product_id;
    if (!variationId) {
      return buildResponse(false, { error: 'Item missing variation_id or product_id' });
    }

    var response = await postJson(baseUrl + '/remove', {
      variation_id: String(variationId),
      product_id: String(targetItem.product_id || '')
    });

    if (!response.ok) {
      var errorText = '';
      try {
        var errorBody = await response.json();
        errorText = errorBody.error || errorBody.message || response.statusText;
      } catch (e) {
        errorText = response.statusText || 'Unknown error';
      }
      return buildResponse(false, { error: 'Failed to remove item: ' + errorText });
    }

    var result = parseServerResponse(await response.json());
    if (result.success) reloadMiniCart();
    return result;
  }

  async function clearCart() {
    var response = await postJson(baseUrl + '/clear');
    if (!response.ok) {
      return buildResponse(false, { error: 'Failed to clear cart' });
    }
    var result = parseServerResponse(await response.json());
    if (result.success) reloadMiniCart();
    return result;
  }

  async function viewCart() {
    var response = await getJson(baseUrl);
    if (!response.ok) {
      return buildResponse(false, { error: 'Failed to load cart' });
    }
    return parseServerResponse(await response.json());
  }

  async function goToCheckout() {
    var response = await getJson(baseUrl + '/checkout-url');
    if (!response.ok) {
      return buildResponse(false, { error: 'Cart is empty' });
    }
    var result = parseServerResponse(await response.json());
    if (result.success && result.checkoutUrl) {
      window.location.href = result.checkoutUrl;
    }
    return result;
  }

  window.EmporiqaCartHandler = async function (params) {
    try {
      if (!params || typeof params.action !== 'string') {
        return buildResponse(false, { error: 'Invalid parameters' });
      }
      var action = params.action;
      var items = params.items;
      switch (action) {
        case 'add':
          return await addToCart(items);
        case 'update':
          return await updateCartItem(items);
        case 'remove':
          return await removeFromCart(items);
        case 'clear':
          return await clearCart();
        case 'view':
          return await viewCart();
        case 'checkout':
          return await goToCheckout();
        default:
          return buildResponse(false, { error: 'Unknown action: ' + action });
      }
    } catch (error) {
      return buildResponse(false, { error: error.message || 'Cart operation failed' });
    }
  };
})();
