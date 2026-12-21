// node _dev/page.test.mjs <folder with jsdom in node_modules> <php executable>
// The payment form's script in jsdom, with a stand-in for the SDK. Not shipped.
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';

const { JSDOM } = createRequire(process.argv[2] + '/')('jsdom');
const html = (theme) => execFileSync(process.argv[3] || 'php', [fileURLToPath(new URL('./page.php', import.meta.url)), theme], { encoding: 'utf8' });
const wait = (ms = 20) => new Promise((r) => setTimeout(r, ms));

/** The page as FOSSBilling's theme makes it: the HTML is put in and its scripts are run. */
function page(theme, { sdk = true, storage = true } = {}) {
  const went = [];
  const mounted = [];
  const dom = new JSDOM('<!doctype html><body><div id="host"></div></body>', {
    runScripts: 'dangerously',
    url: 'https://billing.example/invoice/abc',
    beforeParse(w) {
      if (sdk) w.SecurePay = (key) => ({ mount: (el, o) => mounted.push({ key, el, o }) });
      if (!storage) Object.defineProperty(w, 'sessionStorage', { get() { throw new Error('blocked'); } });
      // jsdom cannot navigate; the address the script asks for is recorded instead.
      w.__went = went;
    },
  });
  const w = dom.window;
  // As jQuery's .html() does it: the markup goes in, then each script is run.
  const host = w.document.getElementById('host');
  host.innerHTML = html(theme).replace(/window\.location\.href = c\.back/g, 'window.__went.push(c.back)').replace(/window\.location\.reload\(\)/g, 'window.__went.push("reload")');
  for (const old of [...host.querySelectorAll('script')]) {
    const run = w.document.createElement('script');
    run.textContent = old.textContent;
    old.replaceWith(run);
  }
  return { w, went, mounted, note: () => w.document.querySelector('[data-sp-note]').textContent };
}

let n = 0;
async function test(name, fn) {
  await fn();
  n++;
}

await test('mounts the form with the client key and the secret', async () => {
  const p = page('light');
  assert.equal(p.mounted.length, 1);
  assert.equal(p.mounted[0].key, 'sp_client_test');
  assert.equal(p.mounted[0].o.clientSecret, 'cs_test');
  assert.equal(p.mounted[0].o.theme, undefined);
  assert.ok(p.mounted[0].el.hasAttribute('data-sp-form'));
  assert.equal(page('dark').mounted[0].o.theme, 'dark');
});

await test('success sends the browser to FOSSBilling with the id this page was given', async () => {
  const p = page('light');
  p.mounted[0].o.onSuccess({ intentId: 'somebodyelses', status: 'succeeded' });
  assert.deepEqual(p.went, ['https://billing.example/ipn.php?gateway_id=7&invoice_id=1&invoice_hash=abc&redirect=1&sp_intent=intent000000000000000001']);
  assert.equal(p.note(), 'Confirming your payment...');
  // Nothing said after that changes the page.
  p.mounted[0].o.onError({ message: 'late' });
  assert.equal(p.note(), 'Confirming your payment...');
});

await test('a decline shows the message as text', async () => {
  const p = page('light');
  p.mounted[0].o.onError({ message: 'Your card was declined. <b>x</b>' });
  assert.equal(p.note(), 'Your card was declined. <b>x</b>');
  assert.equal(p.w.document.querySelector('[data-sp-note] b'), null);
  p.mounted[0].o.onError({});
  assert.equal(p.note(), 'The payment did not go through. Please try again.');
  assert.deepEqual(p.went, []);
});

await test('a payment that can no longer be used reloads once, then stops', async () => {
  const p = page('light');
  p.mounted[0].o.onError({ code: 'intent_not_payable', message: 'This payment session has expired.' });
  await wait(1600);
  assert.deepEqual(p.went, ['reload']);
  p.mounted[0].o.onError({ code: 'intent_not_payable' });
  await wait(1600);
  assert.deepEqual(p.went, ['reload']);
  assert.match(p.note(), /do not pay again/);
  // Where the browser gives no storage, it does not reload at all.
  const q = page('light', { storage: false });
  q.mounted[0].o.onError({ code: 'intent_not_payable' });
  await wait(1600);
  assert.deepEqual(q.went, []);
});

await test('without the SDK on the page it loads it, and says so when it cannot', async () => {
  const p = page('light', { sdk: false });
  const tag = p.w.document.head.querySelector('script[src]');
  assert.equal(tag.src, 'https://checkout.securepayapi.com/sdk/v1/securepay.js');
  assert.equal(p.mounted.length, 0);
  tag.onerror();
  assert.equal(p.note(), 'Card payment is not available right now. Please try again later.');
  // It arrives later.
  const q = page('light', { sdk: false });
  q.w.SecurePay = (key) => ({ mount: (el, o) => q.mounted.push({ key, el, o }) });
  q.w.document.head.querySelector('script[src]').onload();
  assert.equal(q.mounted.length, 1);
});

console.log(`${n} page tests passed`);
