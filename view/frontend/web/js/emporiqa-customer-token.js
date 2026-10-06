/**
 * Emporiqa customer token for Magento 2.
 *
 * Hands the signed customer token to the Emporiqa widget without ever
 * putting it in the page HTML or a URL (page caches would serve it to
 * someone else, logs would keep it), and without broadcasting it to the
 * other scripts on the page.
 *
 * When the chat opens, embed.js creates a MessageChannel and asks with
 *   window.postMessage({type: 'EMPORIQA_TOKEN_REQUEST', reply: 'port'}, location.origin, [port])
 * and this script answers ONLY on that port: first
 *   {type: 'EMPORIQA_TOKEN_PENDING'}
 * so the widget holds the shopper's first message for the token, then
 *   {type: 'EMPORIQA_CUSTOMER_TOKEN', token: '<token>' | ''}
 * ('' for a guest).
 *
 * A guest (the "emporiqa" customer-data section says logged_in: false) is
 * answered '' at once, with no request. Otherwise one uncached POST to
 * /emporiqa/token; the answer is reused for at most five minutes, so a tab
 * left open never hands the widget an expired token or one of a session
 * that has since signed out. A failed answer is never reused.
 */
(function () {
  'use strict';

  var config = window.emporiqaConfig || {};
  if (!config.tokenUrl || !window.fetch) {
    return;
  }

  var origin = window.location.origin;
  var MAX_AGE_MS = 5 * 60 * 1000;
  var loggedIn = null;
  var answer = null;
  var answeredAt = 0;

  function readSection(section) {
    if (section && typeof section.logged_in === 'boolean') {
      if (loggedIn !== section.logged_in) {
        answer = null;
      }
      loggedIn = section.logged_in;
    }
  }

  // Hyvä dispatches this once the customer sections are available.
  window.addEventListener('private-content-loaded', function (event) {
    var data = event.detail && event.detail.data;
    readSection(data ? data.emporiqa : null);
  });

  if (typeof window.require === 'function' && typeof window.define === 'function') {
    window.require(['Magento_Customer/js/customer-data'], function (customerData) {
      var section = customerData.get('emporiqa');
      readSection(section());
      section.subscribe(readSection);
    });
  }

  function fetchToken() {
    if (loggedIn === false) {
      return Promise.resolve('');
    }
    if (answer && Date.now() - answeredAt < MAX_AGE_MS) {
      return answer;
    }
    answeredAt = Date.now();
    answer = fetch(config.tokenUrl, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
    })
      .then(function (response) {
        if (!response.ok) {
          throw new Error('token request failed: ' + response.status);
        }
        return response.json();
      })
      .then(function (data) {
        return data && typeof data.token === 'string' ? data.token : '';
      })
      .catch(function () {
        // Not reused, so the next request tries again.
        answer = null;
        return '';
      });
    return answer;
  }

  window.addEventListener('message', function (event) {
    if (event.source !== window || event.origin !== origin) {
      return;
    }
    var data = event.data;
    if (!data || data.type !== 'EMPORIQA_TOKEN_REQUEST') {
      return;
    }
    var port = event.ports && event.ports[0];
    var reply = port
      ? function (message) {
          port.postMessage(message);
        }
      : // Legacy: an embed.js from before the MessageChannel handshake sends
        // no port and listens on the window. Remove when cached copies of
        // the old embed.js have expired.
        function (message) {
          window.postMessage(message, origin);
        };
    reply({ type: 'EMPORIQA_TOKEN_PENDING' });
    fetchToken().then(function (token) {
      reply({ type: 'EMPORIQA_CUSTOMER_TOKEN', token: token });
    });
  });
})();
