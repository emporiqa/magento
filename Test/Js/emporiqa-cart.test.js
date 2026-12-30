/**
 * Runs view/frontend/web/js/emporiqa-cart.js in a bare window.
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
  path.join(__dirname, '../../view/frontend/web/js/emporiqa-cart.js'),
  'utf8',
);

function handler() {
  const sent = [];
  const window = { location: { protocol: 'https:' }, dispatchEvent: () => {} };
  vm.runInNewContext(SCRIPT, {
    window,
    document: { cookie: 'form_key=abc123' },
    CustomEvent: class {},
    fetch: async (url, options) => {
      sent.push([url.split('/').pop(), JSON.parse(options.body)]);
      return { ok: true, json: async () => [true, null, null] };
    },
  });
  return { call: window.EmporiqaCartHandler, sent };
}

// The module tells a configurable product's line from the same variation added on its own by the product.
test('an update and a removal name the product and the variation', async () => {
  const { call, sent } = handler();
  const item = { product_id: 'product-20', variation_id: 'variation-21', quantity: 3 };

  await call({ action: 'update', items: [item] });
  await call({ action: 'remove', items: [item] });

  assert.deepEqual(sent, [
    ['update', { variation_id: 'variation-21', product_id: 'product-20', quantity: 3 }],
    ['remove', { variation_id: 'variation-21', product_id: 'product-20' }],
  ]);
});

test('a product without a variation is named once as both', async () => {
  const { call, sent } = handler();

  await call({ action: 'remove', items: [{ product_id: 'product-10' }] });

  assert.deepEqual(sent, [['remove', { variation_id: 'product-10', product_id: 'product-10' }]]);
});
