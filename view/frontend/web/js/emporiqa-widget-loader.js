/**
 * Emporiqa widget loader for Magento 2.
 *
 * Plain script, so it works on every storefront theme (Luma and other
 * RequireJS themes, Hyvä). The configuration comes from the script tag's
 * data-emporiqa-config attribute, so the page needs no inline JavaScript
 * (friendly to strict CSP).
 *
 * The widget URL never carries the shopper's identity: a URL ends up in
 * server logs and Referer headers. A signed-in shopper's token reaches the
 * widget through emporiqa-customer-token.js when the chat opens.
 */
(function () {
  'use strict';

  var script = document.currentScript;
  var config = {};
  try {
    config = JSON.parse((script && script.getAttribute('data-emporiqa-config')) || '{}');
  } catch (e) {
    config = {};
  }
  window.emporiqaConfig = config;

  if (!config.widgetBaseUrl || !config.storeId) {
    return;
  }

  var params = {
    store_id: config.storeId,
    language: config.language || 'en',
  };
  if (config.currency) {
    params.currency = config.currency;
  }
  params.channel = config.channel || '';

  var query = Object.keys(params)
    .map(function (key) {
      return encodeURIComponent(key) + '=' + encodeURIComponent(params[key]);
    })
    .join('&');

  var widget = document.createElement('script');
  widget.src = config.widgetBaseUrl + '?' + query;
  widget.async = true;
  widget.crossOrigin = 'anonymous';
  document.head.appendChild(widget);
})();
