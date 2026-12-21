<?php

// php _dev/test.php
// The adapter against a stand-in for FOSSBilling (stub.php). Not shipped.

declare(strict_types=1);

require __DIR__ . '/stub.php';
require __DIR__ . '/../package/Securepayapi.php';

const CLIENT_KEY = 'sp_client_test';
const SECRET_KEY = 'sp_secret_do_not_print';
const GATEWAY = 7;

$passed = 0;
$failed = [];

function check(bool $ok, string $what): void
{
    global $passed, $failed, $current;
    if ($ok) {
        ++$passed;
    } else {
        $failed[] = "$current: $what";
    }
}

/** A fresh installation: one client, one unpaid $20 invoice, and securepayAPI answering from $world->intents. */
function world(array $invoice = [], array $config = []): stdClass
{
    $w = new stdClass();
    $w->db = new FakeDb();
    $w->db->add('Client', ['currency' => 'USD']);
    $w->invoice = $w->db->add('Invoice', $invoice + ['client_id' => 1, 'status' => 'unpaid', 'total' => 20.0, 'currency' => 'USD', 'serie' => 'FB', 'nr' => 12, 'hash' => 'abc', 'approved' => true]);
    $w->invoices = new FakeInvoiceService($w->db);
    $w->transactions = new FakeTransactionService($w->db);
    $w->clients = new FakeClientService($w->db);
    $w->logger = new FakeLogger();
    $w->calls = [];
    $w->intents = [];
    $w->down = false;
    $w->refuseNotify = false;

    $di = new Pimple\Container();
    $di['db'] = $w->db;
    $di['logger'] = $w->logger;
    $di['mod_service'] = function (string $mod, string $sub = '') use ($w) {
        return match (strtolower($mod . '/' . $sub)) {
            'invoice/' => $w->invoices,
            'invoice/transaction' => $w->transactions,
            'client/' => $w->clients,
        };
    };

    Payment_Adapter_Securepayapi::$transport = function (string $method, string $url, array $headers, ?string $body) use ($w) {
        $w->calls[] = [$method, $url, $headers, $body];
        if ($w->down) {
            return [0, 'timed out'];
        }
        if ($method === 'POST') {
            $asked = json_decode((string) $body, true);
            if ($w->refuseNotify && isset($asked['notify_url'])) {
                return [400, json_encode(['error' => ['code' => 'notify_url_invalid', 'message' => 'no']])];
            }
            $id = 'intent' . str_pad((string) (count($w->intents) + 1), 18, '0', STR_PAD_LEFT);
            $w->intents[$id] = ['id' => $id, 'status' => 'requires_payment', 'amount' => $asked['amount'], 'currency' => $asked['currency'], 'mode' => $asked['mode'], 'metadata' => $asked['metadata'], 'transaction_reference' => null, 'last_attempt' => null, 'expires_at' => gmdate('c', time() + 600000), 'asked' => $asked];

            return [200, json_encode(['id' => $id, 'client_secret' => $id . '_secret_xyz'])];
        }
        $id = basename($url);

        return isset($w->intents[$id]) ? [200, json_encode($w->intents[$id])] : [404, json_encode(['error' => ['code' => 'intent_not_found']])];
    };

    $w->config = $config;
    $w->adapter = function () use ($di, $w) {
        $a = new Payment_Adapter_Securepayapi($w->config + [
            'client_key' => CLIENT_KEY,
            'secret_key' => SECRET_KEY,
            'gateway_id' => GATEWAY,
            'test_mode' => false,
            'notify_url' => 'https://billing.example/ipn.php?gateway_id=7&invoice_id=1',
            'redirect_url' => 'https://billing.example/ipn.php?gateway_id=7&invoice_id=1&invoice_hash=abc&redirect=1',
            'invoice_url' => 'https://billing.example/invoice/abc',
        ]);
        $a->setDi($di);

        return $a;
    };

    return $w;
}

function posts(stdClass $w): int
{
    return count(array_filter($w->calls, fn ($c) => $c[0] === 'POST'));
}

/** A callback as FOSSBilling's ipn.php records it, then handed to the adapter. */
function callback(stdClass $w, array $ipn, int $invoiceId = 1): Row
{
    $id = $w->transactions->create(['gateway_id' => GATEWAY, 'invoice_id' => $invoiceId, 'source' => 'ipn'] + $ipn);
    ($w->adapter)()->processTransaction(null, $id, json_decode($w->db->tables['Transaction'][$id]->ipn, true), GATEWAY);

    return $w->db->tables['Transaction'][$id];
}

function pay(stdClass $w, string $id, array $more = []): void
{
    $w->intents[$id] = array_merge($w->intents[$id], ['status' => 'succeeded', 'transaction_reference' => 'LU1TEST'], $more);
}

function balance(stdClass $w): float
{
    return array_sum(array_map(fn ($r) => (float) $r->amount, $w->db->tables['ClientBalance']));
}

$tests = [
    'the keys are checked when the gateway is built' => function () {
        foreach ([['client_key' => '', 'secret_key' => SECRET_KEY], ['client_key' => SECRET_KEY, 'secret_key' => CLIENT_KEY]] as $bad) {
            try {
                new Payment_Adapter_Securepayapi($bad);
                check(false, 'wrong keys were accepted');
            } catch (Payment_Exception $e) {
                check($e->getCode() === 4001, 'the code FOSSBilling shows as "not configured"');
            }
        }
        $c = Payment_Adapter_Securepayapi::getConfig();
        check($c['supports_one_time_payments'] === true && $c['supports_subscriptions'] === false, 'one-time payments only');
        check(isset($c['form']['client_key'], $c['form']['secret_key']) && ($c['form']['secret_key'][1]['secret'] ?? false) === true, 'the secret key is a secret field');
    },

    'opening a payment: what is asked, what is kept, what the page gets' => function () {
        $w = world();
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(posts($w) === 1, 'one payment opened');
        $asked = $w->intents['intent000000000000000001']['asked'];
        check($asked['amount'] === 2000 && $asked['currency'] === 'USD' && $asked['mode'] === 'live', 'amount in cents, USD, live');
        check($asked['metadata']['fossbilling_invoice'] === '1' && $asked['reference'] === 'Invoice FB00012', 'names the invoice');
        check($asked['notify_url'] === 'https://billing.example/ipn.php?gateway_id=7&invoice_id=1', 'notification address is FOSSBilling\'s own');
        check(in_array('Authorization: Bearer ' . SECRET_KEY, $w->calls[0][2], true), 'the secret key authorizes the call');
        $tx = $w->db->tables['Transaction'][1];
        check($tx->status === 'received' && $tx->txn_id === 'intent000000000000000001' && (int) $tx->invoice_id === 1, 'kept as a received transaction');
        check(!str_contains($tx->ipn, '_secret_xyz') && !str_contains($tx->ipn, SECRET_KEY), 'the client secret is kept encrypted');
        check(str_contains($html, 'intent000000000000000001_secret_xyz') && str_contains($html, CLIENT_KEY), 'the page can mount the form');
        check(!str_contains($html, SECRET_KEY), 'the secret key never reaches the page');
        // ("&" is written as \\u0026 inside the page's script.)
        check(str_contains($html, 'redirect=1\\u0026sp_intent=intent000000000000000001'), 'the browser returns through FOSSBilling\'s callback address');
    },

    'sandbox follows FOSSBilling\'s test mode; an http installation asks for no notification' => function () {
        $w = world([], ['test_mode' => true, 'notify_url' => 'http://billing.example/ipn.php?gateway_id=7', 'theme' => 'dark']);
        ($w->adapter)()->getHtml(null, 1, false);
        $asked = $w->intents['intent000000000000000001']['asked'];
        check($asked['mode'] === 'sandbox' && !isset($asked['notify_url']) && $asked['theme'] === 'dark', 'sandbox, no notify_url, dark');
    },

    'a notification address securepayAPI refuses does not cost the payment' => function () {
        $w = world();
        $w->refuseNotify = true;
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(posts($w) === 2 && count($w->intents) === 1 && str_contains($html, '_secret_xyz'), 'opened without it on the second try');
    },

    'the same invoice gets the same payment again' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(posts($w) === 1 && count($w->db->tables['Transaction']) === 1, 'no second payment, no second record');
        check(str_contains($html, 'intent000000000000000001_secret_xyz'), 'the stored secret was read back');
        $w->invoice->total = 25.0;
        ($w->adapter)()->getHtml(null, 1, false);
        check(posts($w) === 2 && $w->intents['intent000000000000000002']['asked']['amount'] === 2500, 'a changed total opens a new one');
    },

    'the browser comes back: the invoice is paid once' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $messenger = callback($w, ['get' => ['sp_intent' => 'intent000000000000000001', 'redirect' => '1']]);
        $tx = $w->db->tables['Transaction'][1];
        check($w->invoice->status === 'paid', 'invoice paid');
        check($tx->status === 'processed' && $tx->txn_status === 'succeeded' && $tx->amount === '20.00' && $tx->currency === 'USD' && $tx->type === 'payment', 'the opened record carries the money');
        check(str_contains((string) $tx->note, 'LU1TEST'), 'the payment reference is kept');
        check($messenger->status === 'processed' && $messenger->amount === null && str_contains($messenger->note, '#1'), 'the callback is closed and points at it');
        check($w->clients->added === 1 && abs(balance($w)) < 0.001, 'credited once, then spent on the invoice');

        // The notification arrives after, and the cron job runs after that.
        callback($w, ['http_raw_post_data' => json_encode(['id' => 'intent000000000000000001', 'status' => 'succeeded', 'externalid' => 'fossbilling-7-1'])]);
        ($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY);
        check($w->clients->added === 1 && abs(balance($w)) < 0.001, 'still credited once');
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'This invoice is paid'), 'the page says paid');
    },

    'an administrator processing received transactions settles a payment' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $tx = $w->db->tables['Transaction'][1];
        ($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY);
        check($tx->status === 'received' && $w->invoice->status === 'unpaid', 'not paid yet: left for the next run');
        pay($w, 'intent000000000000000001');
        ($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY);
        check($tx->status === 'processed' && $w->invoice->status === 'paid', 'paid on the run after the capture');
    },

    'a payment whose tab was closed is found when the gateway is used again' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $old = $w->db->tables['Transaction'][1];
        $old->updated_at = date('Y-m-d H:i:s', time() - 3600);
        // Another client opens another invoice with this gateway.
        $w->db->add('Client', ['currency' => 'USD']);
        $w->db->add('Invoice', ['client_id' => 2, 'status' => 'unpaid', 'total' => 5.0, 'currency' => 'USD', 'approved' => true]);
        ($w->adapter)()->getHtml(null, 2, false);
        check($w->invoice->status === 'paid' && $old->status === 'processed' && $w->clients->added === 1, 'the first invoice was settled on the way');

        // One still unpaid goes to the back of the queue instead of being asked about every time.
        $second = $w->db->tables['Transaction'][2];
        $second->updated_at = date('Y-m-d H:i:s', time() - 3600);
        $before = count($w->calls);
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check(count($w->calls) === $before + 1 && $second->status === 'received' && $second->updated_at > date('Y-m-d H:i:s', time() - 60), 'looked at once and put back');
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check(count($w->calls) === $before + 1, 'not again within ten minutes');

        // A failure while looking at them never costs the payment being served.
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->db->tables['Transaction'][1]->updated_at = date('Y-m-d H:i:s', time() - 3600);
        $w->db->add('Invoice', ['client_id' => 1, 'status' => 'unpaid', 'total' => 5.0, 'currency' => 'USD', 'approved' => true]);
        $w->clients->fail = true;
        $html = ($w->adapter)()->getHtml(null, 2, false);
        check(str_contains($html, '_secret_xyz') && count($w->logger->lines) === 1, 'the form is still served, and the failure is logged');
    },

    'a failure while crediting leaves the payment to be tried again' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->clients->fail = true;
        $tx = $w->db->tables['Transaction'][1];
        // Nothing is thrown at FOSSBilling: it would mark the record failed and stop a batch.
        check(($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY) === true, 'no exception');
        check($tx->status === 'processing' && $w->invoice->status === 'unpaid' && count($w->logger->lines) === 1, 'left claimed, and logged');
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(str_contains($html, 'being confirmed') && posts($w) === 1, 'the customer is not asked to pay again meanwhile');
        // Later, when the claim has gone stale and the database is back.
        $w->clients->fail = false;
        $tx->updated_at = date('Y-m-d H:i:s', time() - 3600);
        callback($w, ['http_raw_post_data' => json_encode(['id' => 'intent000000000000000001'])]);
        check($tx->status === 'processed' && $w->invoice->status === 'paid' && $w->clients->added === 1, 'credited once on the next try');
    },

    'a client who already owed something' => function () {
        $w = world();
        $w->db->add('ClientBalance', ['client_id' => 1, 'type' => 'gift', 'amount' => '-5.00']);
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        $tx = $w->db->tables['Transaction'][1];
        check($w->invoice->status === 'unpaid' && abs(balance($w) - 15.0) < 0.001, 'the amount is on the balance; FOSSBilling does not pay the invoice from it');
        check($tx->status === 'processed' && str_contains((string) $tx->note, 'does not cover'), 'and the transaction says why');
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'has been received'), 'the customer is not asked to pay again');
    },

    'a callback is not believed' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        // "succeeded" in the body, but securepayAPI says it is not paid.
        callback($w, ['http_raw_post_data' => json_encode(['id' => 'intent000000000000000001', 'status' => 'succeeded'])]);
        check($w->invoice->status === 'unpaid' && $w->clients->added === 0, 'nothing credited on its word');

        // A paid payment of the same amount that this installation did not open.
        $w->intents['strangerintent0000000001'] = ['id' => 'strangerintent0000000001', 'status' => 'succeeded', 'amount' => 2000, 'currency' => 'USD', 'mode' => 'live', 'metadata' => ['fossbilling_invoice' => '1']];
        foreach ([['get' => ['sp_intent' => 'strangerintent0000000001']], ['get' => ['sp_intent' => '../../etc']], []] as $ipn) {
            try {
                callback($w, $ipn);
                check(false, 'accepted: ' . json_encode($ipn));
            } catch (Payment_Exception $e) {
                check($e->getCode() === 400, 'refused');
            }
        }
        check($w->invoice->status === 'unpaid' && $w->clients->added === 0, 'still nothing credited');

        // The right payment, sent for another invoice.
        $w->db->add('Invoice', ['client_id' => 1, 'status' => 'unpaid', 'total' => 20.0, 'currency' => 'USD']);
        pay($w, 'intent000000000000000001');
        try {
            callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']], 2);
            check(false, 'a payment was applied to another invoice');
        } catch (Payment_Exception $e) {
            check($w->db->tables['Invoice'][2]->status === 'unpaid', 'the other invoice stays unpaid');
        }
    },

    'what securepayAPI reports must be what was opened' => function () {
        foreach ([['amount' => 100], ['currency' => 'EUR'], ['mode' => 'sandbox'], ['metadata' => ['fossbilling_invoice' => '9']]] as $changed) {
            $w = world();
            ($w->adapter)()->getHtml(null, 1, false);
            pay($w, 'intent000000000000000001', $changed);
            callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
            $tx = $w->db->tables['Transaction'][1];
            check($w->invoice->status === 'unpaid' && $w->clients->added === 0, 'not credited: ' . json_encode($changed));
            check($tx->status === 'error' && str_contains((string) $tx->error, 'Reconcile'), 'said on the transaction: ' . json_encode($changed));
        }
    },

    'while the outcome is unknown nobody is asked to pay again' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $w->intents['intent000000000000000001']['status'] = 'processing';
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(str_contains($html, 'being confirmed') && !str_contains($html, '_secret_') && posts($w) === 1, 'processing: no form, no new payment');

        $w->intents['intent000000000000000001']['status'] = 'requires_payment';
        $w->intents['intent000000000000000001']['last_attempt'] = ['outcome' => 'pending', 'at' => gmdate('c', time() - 60)];
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'being confirmed'), 'a wallet attempt still open: no form');
        $w->intents['intent000000000000000001']['last_attempt']['at'] = gmdate('c', time() - 7200);
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), '_secret_xyz'), 'long after it: the form again');

        $w->down = true;
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(str_contains($html, 'not available right now') && !str_contains($html, '_secret_') && posts($w) === 1, 'securepayAPI unreachable: unknown is not unpaid, and nobody is told a payment is under way');
        $tx = $w->db->tables['Transaction'][1];
        ($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY);
        check($tx->status === 'received', 'and the record waits for the next run');
    },

    'a payment nobody completed is closed, and a new one can be opened' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $w->intents['intent000000000000000001']['expires_at'] = gmdate('c', time() - 10);
        $html = ($w->adapter)()->getHtml(null, 1, false);
        $tx = $w->db->tables['Transaction'][1];
        check(posts($w) === 2 && str_contains($html, 'intent000000000000000002_secret_xyz'), 'a new payment for the same invoice');
        check($tx->status === 'received', 'just past its end it is not written off yet: this server\'s clock may run ahead');
        $w->intents['intent000000000000000001']['expires_at'] = gmdate('c', time() - 7200);
        ($w->adapter)()->getHtml(null, 1, false);
        check($tx->status === 'processed' && $tx->txn_status === 'expired' && $tx->amount === null, 'an hour past it: closed without money');

        // It turns out paid after all, and a callback names it: read again, not taken at its own word.
        pay($w, 'intent000000000000000001');
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check($tx->status === 'processed' && $tx->txn_status === 'succeeded' && $w->invoice->status === 'paid' && $w->clients->added === 1, 'credited');
    },

    'a declined card leaves the payment open for another card' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $w->intents['intent000000000000000001']['status'] = 'failed';
        $tx = $w->db->tables['Transaction'][1];
        // Everything that may look at it meanwhile: the page, a callback, the administrator's button.
        $html = ($w->adapter)()->getHtml(null, 1, false);
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        ($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY);
        check($tx->status === 'received' && posts($w) === 1 && str_contains($html, 'intent000000000000000001_secret_xyz'), 'still open, the same payment on the page');
        pay($w, 'intent000000000000000001');
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check($w->invoice->status === 'paid' && $w->clients->added === 1, 'the second card is credited');
    },

    'a status this version does not know concludes nothing' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $w->intents['intent000000000000000001']['status'] = 'requires_review';
        $html = ($w->adapter)()->getHtml(null, 1, false);
        $tx = $w->db->tables['Transaction'][1];
        check($tx->status === 'received' && posts($w) === 1 && !str_contains($html, '_secret_'), 'not closed, and no second payment next to it');
    },

    'a sandbox payment is not credited once test mode is off' => function () {
        $w = world([], ['test_mode' => true]);
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->config['test_mode'] = false;
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        $tx = $w->db->tables['Transaction'][1];
        check($w->invoice->status === 'unpaid' && $w->clients->added === 0 && $tx->status === 'error' && str_contains((string) $tx->error, 'sandbox'), 'nothing credited, and said why');
    },

    'a client whose balance is not in US dollars' => function () {
        $w = world();
        $w->db->tables['Client'][1]->currency = 'EUR';
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(str_contains($html, 'US dollars only') && posts($w) === 0, 'said before any payment is opened');
        $w->db->tables['Client'][1]->currency = null;
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'US dollars only') && posts($w) === 0, 'the same for a client without a currency');
    },

    'keys changed since the payment was opened' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        $w->intents = [];
        $html = ($w->adapter)()->getHtml(null, 1, false);
        $tx = $w->db->tables['Transaction'][1];
        check($tx->status === 'error' && str_contains((string) $tx->error, 'current API keys'), 'the old record says why');
        check(str_contains($html, '_secret_xyz'), 'the invoice can be paid with the new keys');
    },

    'two arrivals at once credit once' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->transactions->refuseClaim = true;
        $messenger = callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check($w->clients->added === 0 && $messenger->txn_status === 'pending', 'the one that lost the claim credits nothing');
        $w->transactions->refuseClaim = false;
        callback($w, ['http_raw_post_data' => json_encode(['id' => 'intent000000000000000001'])]);
        check($w->clients->added === 1 && $w->invoice->status === 'paid', 'the one that won it does');
    },

    'a crash between the credit and the record does not credit twice' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $tx = $w->db->tables['Transaction'][1];
        // As left by a run that died right after adding the funds.
        $tx->status = 'processing';
        $tx->updated_at = date('Y-m-d H:i:s', time() - 3600);
        $w->db->add('ClientBalance', ['client_id' => 1, 'type' => 'transaction', 'rel_id' => '1', 'amount' => '20.00']);
        ($w->adapter)()->processTransaction(null, 1, json_decode($tx->ipn, true), GATEWAY);
        check($w->clients->added === 0 && $tx->status === 'processed' && $w->invoice->status === 'paid' && abs(balance($w)) < 0.001, 'finished from where it stopped');
    },

    'money captured is never lost when the invoice cannot take it' => function () {
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->invoices->failPaying = true;
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        $tx = $w->db->tables['Transaction'][1];
        check($tx->status === 'processed' && abs(balance($w) - 20.0) < 0.001, 'the amount is on the client\'s balance');
        check(str_contains((string) $tx->note, 'could not be marked paid') && count($w->logger->lines) === 1, 'and it is said');
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(!str_contains($html, '_secret_') && str_contains($html, 'has been received') && posts($w) === 1, 'the customer is not asked to pay again');

        // The invoice was paid another way before the capture arrived.
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->invoice->status = 'paid';
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check(abs(balance($w) - 20.0) < 0.001 && str_contains((string) $w->db->tables['Transaction'][1]->note, 'stays on the client'), 'kept on the balance, with a note');

        // A client whose balance is not in USD.
        $w = world();
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        $w->db->tables['Client'][1]->currency = 'EUR';
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check($w->clients->added === 0 && $w->db->tables['Transaction'][1]->status === 'error', 'not mixed into another currency: flagged');
    },

    'deposit invoices and unapproved invoices' => function () {
        $w = world(['deposit' => true]);
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check($w->invoice->status === 'paid' && abs(balance($w) - 20.0) < 0.001 && $w->invoice->executed === true, 'a deposit stays on the balance, and its item is closed');

        $w = world(['approved' => false]);
        ($w->adapter)()->getHtml(null, 1, false);
        pay($w, 'intent000000000000000001');
        callback($w, ['get' => ['sp_intent' => 'intent000000000000000001']]);
        check($w->invoice->status === 'paid' && $w->invoice->approved === true, 'approved, then paid');
    },

    'invoices this gateway does not take' => function () {
        $w = world(['currency' => 'EUR']);
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'US dollars only') && posts($w) === 0, 'another currency');
        $w = world(['total' => 0.0]);
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'nothing to pay') && posts($w) === 0, 'nothing to pay');
        $w = world(['status' => 'refunded']);
        check(str_contains(($w->adapter)()->getHtml(null, 1, false), 'nothing to pay') && posts($w) === 0, 'not unpaid');
        $w = world();
        $w->down = true;
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(str_contains($html, 'not available right now') && count($w->db->tables['Transaction']) === 0 && count($w->logger->lines) === 1, 'securepayAPI unreachable: said, logged, nothing kept');
        check(!str_contains(implode(' ', $w->logger->lines), SECRET_KEY), 'the log has no key');
    },

    'no more than ten payments an hour for one invoice' => function () {
        $w = world();
        for ($i = 0; $i < 12; ++$i) {
            $html = ($w->adapter)()->getHtml(null, 1, false);
            // Each one is given up at once, so that the next view opens another.
            foreach ($w->intents as $id => $intent) {
                $w->intents[$id]['expires_at'] = gmdate('c', time() - 7200);
            }
        }
        check(posts($w) === 10 && str_contains($html, 'Too many attempts'), 'stopped at ten');
    },

    'what is written into the page cannot break out of it' => function () {
        $w = world([], ['redirect_url' => 'https://billing.example/ipn.php?x=</script><script>alert(1)</script>&a="b\'c', 'invoice_url' => 'https://billing.example/</script><img src=x onerror=alert(1)>']);
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(substr_count($html, '<script>') === 1 && substr_count($html, '</script>') === 1 && !str_contains($html, '<img'), 'the form\'s script stays one script');
        $w->invoice->status = 'paid';
        $html = ($w->adapter)()->getHtml(null, 1, false);
        check(substr_count($html, '</script>') === 1 && !str_contains($html, '<img'), 'and so does the paid notice');
    },
];

foreach ($tests as $current => $test) {
    try {
        $test();
    } catch (Throwable $e) {
        $failed[] = "$current: threw " . get_class($e) . ': ' . $e->getMessage() . ' at line ' . $e->getLine() . ' of ' . basename($e->getFile());
    }
}

echo count($tests) . " tests, $passed checks passed, " . count($failed) . " failed\n";
foreach ($failed as $line) {
    echo "FAILED  $line\n";
}
exit($failed ? 1 : 0);
