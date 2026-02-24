/**
 * Emporiqa widget loader for Magento 2 (RequireJS component).
 *
 * Reads the customer uid from the "emporiqa" customer-data section
 * (automatically refreshed on login/logout by Magento's section mechanism)
 * and injects the widget script tag.
 */
define([
  'Magento_Customer/js/customer-data',
], function (customerData) {
  'use strict';

  return function (config) {
    if (!config.widgetBaseUrl || !config.storeId) {
      return;
    }

    var widgetLoaded = false;

    function loadWidget(uid) {
      if (widgetLoaded) return;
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

      var script = document.createElement('script');
      script.src = config.widgetBaseUrl + '?' + query;
      script.async = true;
      script.crossOrigin = 'anonymous';
      document.head.appendChild(script);
    }

    var section = customerData.get('emporiqa');
    var data = section();

    if (data && data.user_id) {
      loadWidget(data.user_id);
    } else if (data && data.data_id) {
      // Section was loaded but no user_id (guest).
      loadWidget(null);
    } else {
      // Section not loaded yet — subscribe and wait,
      // but set a timeout to ensure the widget loads regardless.
      section.subscribe(function (newData) {
        loadWidget(newData && newData.user_id ? newData.user_id : null);
      });
      setTimeout(function () {
        loadWidget(null);
      }, 3000);
    }
  };
});
