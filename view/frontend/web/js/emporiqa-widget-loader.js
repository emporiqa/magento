/**
 * Emporiqa widget loader for Magento 2.
 *
 * Plain script, so it works on every storefront theme:
 * - Luma and other RequireJS themes: reads the "emporiqa" customer-data
 *   section through Magento_Customer/js/customer-data.
 * - Hyvä (no RequireJS): reads the same section from the
 *   `private-content-loaded` event the theme dispatches.
 *
 * The section carries the signed customer token (refreshed on login/logout).
 * The configuration comes from the script tag's data-emporiqa-config
 * attribute, so the page needs no inline JavaScript (friendly to strict CSP).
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

  var widgetLoaded = false;

  function loadWidget(uid) {
    if (widgetLoaded) {
      return;
    }
    widgetLoaded = true;

    var params = {
      store_id: config.storeId,
      language: config.language || 'en',
    };
    if (config.currency) {
      params.currency = config.currency;
    }
    params.channel = config.channel || '';
    if (uid) {
      params.user_id = uid;
    }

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
  }

  // Load as a guest if the customer section never arrives.
  var fallback = setTimeout(function () {
    loadWidget(null);
  }, 3000);

  function loadForSection(section) {
    clearTimeout(fallback);
    loadWidget(section && section.user_id ? section.user_id : null);
  }

  // Hyvä dispatches this once the customer sections are available.
  window.addEventListener(
    'private-content-loaded',
    function (event) {
      var data = event.detail && event.detail.data;
      loadForSection(data ? data.emporiqa : null);
    },
    { once: true },
  );

  if (typeof window.require === 'function' && typeof window.define === 'function') {
    window.require(['Magento_Customer/js/customer-data'], function (customerData) {
      var section = customerData.get('emporiqa');
      var data = section();

      if (data && (data.user_id || data.data_id)) {
        // Section already loaded (data_id without user_id means a guest).
        loadForSection(data);
        return;
      }

      section.subscribe(function (newData) {
        loadForSection(newData);
      });
    });
  }
})();
