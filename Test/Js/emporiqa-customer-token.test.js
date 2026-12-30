/**
 * Runs view/frontend/web/js/emporiqa-customer-token.js in a bare window.
 * No packages needed (Node 18 or newer):
 *   node --test Test/Js/*.test.js
 */
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const SCRIPT = fs.readFileSync(
  path.join(__dirname, '../../view/frontend/web/js/emporiqa-customer-token.js'),
  'utf8',
);
const ORIGIN = 'https://www.example.com';
const TOKEN_URL = '/api/emporiqa-token';
const MAGENTO_CONFIG = { storeId: 'st_1', tokenUrl: '/emporiqa/token' };

function page({ config = { tokenUrl: TOKEN_URL }, globals = {} } = {}) {
  const listeners = {};
  const requests = [];
  const clock = { now: 1000000 };
  const window = {
    location: { origin: ORIGIN },
    emporiqaConfig: config,
    addEventListener: (type, listener) => (listeners[type] = listeners[type] || []).push(listener),
    fetch: (url, options) =>
      new Promise((resolve, reject) => {
        requests.push({
          url,
          options,
          answer: (token) => resolve({ ok: true, json: async () => ({ token }) }),
          refuse: (status) => resolve({ ok: false, status }),
          fail: () => reject(new Error('offline')),
        });
      }),
    ...globals,
  };
  vm.runInNewContext(SCRIPT, {
    window,
    fetch: window.fetch,
    Date: { now: () => clock.now },
    Promise,
    Error,
  });

  const dispatch = (type, event = {}) =>
    (listeners[type] || []).forEach((listener) => listener(event));

  return {
    window,
    requests,
    clock,
    dispatch,
    /** embed.js opens the chat: a new port each time. Returns what the port gets. */
    openChat() {
      const received = [];
      dispatch('message', {
        source: window,
        origin: ORIGIN,
        data: { type: 'EMPORIQA_TOKEN_REQUEST', reply: 'port' },
        ports: [{ postMessage: (message) => received.push(message) }],
      });
      return received;
    },
    customerChanged: () => dispatch('emporiqa:customer-changed'),
  };
}

const settle = () => new Promise((resolve) => setImmediate(resolve));
const tokens = (received) =>
  received.filter((m) => m.type === 'EMPORIQA_CUSTOMER_TOKEN').map((m) => m.token);

/** Luma: RequireJS and the "emporiqa" customer section. */
function luma(section) {
  const asked = [];
  let subscriber = null;
  const observable = () => section;
  observable.subscribe = (callback) => (subscriber = callback);
  const shop = page({
    config: MAGENTO_CONFIG,
    globals: {
      define: () => {},
      require: (modules, callback) => {
        asked.push(...modules);
        callback({ get: () => observable });
      },
    },
  });
  return { ...shop, asked, update: (next) => subscriber(next) };
}

test('no Magento page: only tokenUrl is needed', async () => {
  const shop = page();
  const received = shop.openChat();
  assert.equal(received[0].type, 'EMPORIQA_TOKEN_PENDING');
  assert.equal(shop.requests.length, 1);
  assert.equal(shop.requests[0].url, TOKEN_URL);
  assert.equal(shop.requests[0].options.method, 'POST');
  assert.equal(shop.requests[0].options.credentials, 'same-origin');

  shop.requests[0].answer('anna');
  await settle();
  assert.deepEqual(tokens(received), ['anna']);
});

test('no Magento page: another module loader is not asked for Magento files', async () => {
  const asked = [];
  const shop = page({
    globals: { define: () => {}, require: (modules) => asked.push(...modules) },
  });
  shop.openChat();
  assert.deepEqual(asked, []);
  assert.equal(shop.requests.length, 1);
});

test('no Magento page: a refused or failed request is a guest, and is asked again', async () => {
  const shop = page();
  const first = shop.openChat();
  shop.requests[0].refuse(401);
  await settle();
  const second = shop.openChat();
  shop.requests[1].fail();
  await settle();
  const third = shop.openChat();
  shop.requests[2].answer('anna');
  await settle();
  assert.deepEqual([tokens(first), tokens(second), tokens(third)], [[''], [''], ['anna']]);
});

test('a request from another window or address gets no answer', () => {
  const shop = page();
  const received = [];
  const ask = (event) =>
    shop.dispatch('message', {
      source: shop.window,
      origin: ORIGIN,
      data: { type: 'EMPORIQA_TOKEN_REQUEST', reply: 'port' },
      ports: [{ postMessage: (message) => received.push(message) }],
      ...event,
    });
  ask({ source: {} });
  ask({ origin: 'https://other.example' });
  assert.deepEqual([received, shop.requests.length], [[], 0]);
});

test('the window gets the token only for an old embed without a port, on this address only', async () => {
  const posted = [];
  const shop = page({
    globals: { postMessage: (message, target) => posted.push([message.type, target]) },
  });
  shop.openChat();
  shop.requests[0].answer('anna');
  await settle();
  assert.deepEqual(posted, []);

  shop.dispatch('message', {
    source: shop.window,
    origin: ORIGIN,
    data: { type: 'EMPORIQA_TOKEN_REQUEST' },
    ports: [],
  });
  await settle();
  assert.deepEqual(posted, [
    ['EMPORIQA_TOKEN_PENDING', ORIGIN],
    ['EMPORIQA_CUSTOMER_TOKEN', ORIGIN],
  ]);
});

test('without a token address the script does nothing', () => {
  assert.deepEqual(page({ config: {} }).openChat(), []);
  assert.deepEqual(page({ config: null }).openChat(), []);
});

test('sign-out: the open chat gets an empty token at once, before the new answer', async () => {
  const shop = page();
  const received = shop.openChat();
  shop.requests[0].answer('anna');
  await settle();

  shop.customerChanged();
  assert.deepEqual(tokens(received), ['anna', '']);
  assert.equal(shop.requests.length, 2);
  shop.requests[1].answer('');
  await settle();
  assert.deepEqual(tokens(received), ['anna', '', '']);
});

test('sign-out: a second change does not repeat the empty token', async () => {
  const shop = page();
  const received = shop.openChat();
  shop.requests[0].answer('anna');
  await settle();

  shop.customerChanged();
  shop.customerChanged();
  assert.deepEqual(tokens(received), ['anna', '']);
});

test('sign-out: the old customer is dropped when the new request fails', async () => {
  const shop = page();
  const received = shop.openChat();
  shop.requests[0].answer('anna');
  await settle();

  shop.customerChanged();
  shop.requests[1].fail();
  await settle();
  assert.deepEqual(tokens(received), ['anna', '', '']);
});

test('sign-in and change of customer: the newest port gets each new token', async () => {
  const shop = page();
  const closed = shop.openChat();
  shop.requests[0].answer('');
  await settle();
  const received = shop.openChat();
  await settle();

  shop.customerChanged();
  shop.requests[1].answer('anna');
  await settle();
  shop.customerChanged();
  shop.requests[2].answer('boris');
  await settle();
  assert.deepEqual(tokens(closed), ['']);
  assert.deepEqual(tokens(received), ['', 'anna', '', 'boris']);
});

test('a change while the chat was never opened asks nothing until it opens', async () => {
  const shop = page();
  shop.customerChanged();
  assert.equal(shop.requests.length, 0);
  shop.openChat();
  assert.equal(shop.requests.length, 1);
});

test('late answer: a request from before the sign-out does not bring the customer back', async () => {
  const shop = page();
  const received = shop.openChat();
  shop.customerChanged();
  shop.requests[1].answer('');
  await settle();
  shop.requests[0].answer('anna');
  await settle();
  assert.deepEqual(tokens(received), ['']);

  const reopened = shop.openChat();
  await settle();
  assert.deepEqual(tokens(reopened), ['']);
  assert.equal(shop.requests.length, 2);
});

test('late answer: it is dropped while the new request is still running', async () => {
  const shop = page();
  const received = shop.openChat();
  shop.customerChanged();
  shop.requests[0].answer('anna');
  await settle();
  assert.deepEqual(tokens(received), []);
  shop.requests[1].answer('boris');
  await settle();
  assert.deepEqual(tokens(received), ['boris']);
});

test('the event also overrides a customer section Magento has not refreshed yet', async () => {
  const shop = luma({ logged_in: false });
  const received = shop.openChat();
  await settle();
  shop.customerChanged();
  assert.equal(shop.requests.length, 1);
  shop.requests[0].answer('anna');
  await settle();
  assert.deepEqual(tokens(received), ['', 'anna']);
});

test('Luma: a guest is answered from the customer section, with no request', async () => {
  const shop = luma({ logged_in: false });
  const received = shop.openChat();
  await settle();
  assert.deepEqual(shop.asked, ['Magento_Customer/js/customer-data']);
  assert.deepEqual(tokens(received), ['']);
  assert.equal(shop.requests.length, 0);
});

test('Luma: a signed-in customer is asked once per five minutes and after a sign-in', async () => {
  const shop = luma({ logged_in: true });
  shop.openChat();
  shop.requests[0].answer('anna');
  await settle();
  const again = shop.openChat();
  await settle();
  assert.equal(shop.requests[0].url, '/emporiqa/token');
  assert.equal(shop.requests.length, 1);
  assert.deepEqual(tokens(again), ['anna']);

  shop.clock.now += 5 * 60 * 1000;
  shop.openChat();
  assert.equal(shop.requests.length, 2);

  shop.update({ logged_in: false });
  shop.update({ logged_in: true });
  shop.openChat();
  assert.equal(shop.requests.length, 3);
});

test('Hyvä: the section comes from the private-content-loaded event', async () => {
  const shop = page({ config: MAGENTO_CONFIG });
  shop.dispatch('private-content-loaded', { detail: { data: { emporiqa: { logged_in: false } } } });
  const guest = shop.openChat();
  await settle();
  assert.deepEqual(tokens(guest), ['']);
  assert.equal(shop.requests.length, 0);

  shop.dispatch('private-content-loaded', { detail: { data: { emporiqa: { logged_in: true } } } });
  const customer = shop.openChat();
  shop.requests[0].answer('anna');
  await settle();
  assert.deepEqual(tokens(customer), ['anna']);
});
