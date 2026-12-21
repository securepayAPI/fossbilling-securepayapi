<?php
// Prints the payment form's HTML for _dev/page.test.mjs. Not shipped.
declare(strict_types=1);
require __DIR__ . '/stub.php';
require __DIR__ . '/../package/Securepayapi.php';
$db = new FakeDb();
$db->add('Client', ['currency' => 'USD']);
$db->add('Invoice', ['client_id' => 1, 'status' => 'unpaid', 'total' => 20.0, 'currency' => 'USD', 'serie' => 'FB', 'nr' => 1, 'approved' => true]);
$di = new Pimple\Container();
$di['db'] = $db;
$di['logger'] = new FakeLogger();
$tx = new FakeTransactionService($db);
$inv = new FakeInvoiceService($db);
$di['mod_service'] = fn (string $m, string $s = '') => $s === 'Transaction' ? $tx : $inv;
Payment_Adapter_Securepayapi::$transport = fn () => [200, json_encode(['id' => 'intent000000000000000001', 'client_secret' => 'cs_test'])];
$a = new Payment_Adapter_Securepayapi(['client_key' => 'sp_client_test', 'secret_key' => 'sp_secret_x', 'gateway_id' => 7, 'theme' => $argv[1] ?? 'light', 'redirect_url' => 'https://billing.example/ipn.php?gateway_id=7&invoice_id=1&invoice_hash=abc&redirect=1']);
$a->setDi($di);
echo $a->getHtml(null, 1, false);
