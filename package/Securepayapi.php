<?php

declare(strict_types=1);

/**
 * securepayAPI payment gateway for FOSSBilling (https://fossbilling.org).
 *
 * Card payments, Apple Pay and Google Pay on FOSSBilling invoices. The card
 * form is an iframe served by securepayAPI, so card numbers never reach the
 * FOSSBilling server.
 *
 * How a payment is settled: the browser and the notification are hints only.
 * The invoice is credited after this adapter has read the payment back from
 * securepayAPI with the secret key, by the id it stored itself when the
 * payment was opened.
 *
 * FOSSBilling's cron job does not call a gateway about payments still open, and
 * a gateway cannot add a cron task of its own. So each time this adapter runs
 * (a payment page, a callback) it also looks at a few payments of its own that
 * were left open: see sweep().
 *
 * @copyright securepayAPI (Lumiria LLC), https://securepayapi.com
 * @license   MIT
 */
class Payment_Adapter_Securepayapi implements FOSSBilling\InjectionAwareInterface
{
    public const VERSION = '1.0.0';

    private const API = 'https://checkout.securepayapi.com';
    private const SDK = 'https://checkout.securepayapi.com/sdk/v1/securepay.js';
    private const CURRENCY = 'USD';
    private const SOURCE = 'securepayapi';

    /** The same payment is handed to the same invoice again for this long. */
    private const REUSE_SECONDS = 43200;
    /** A payment nobody completed is closed after this long, unless securepayAPI says so sooner. */
    private const GIVE_UP_SECONDS = 691200;
    /** After a wallet reported "pending", nobody is asked to pay again for this long. */
    private const WALLET_PENDING_SECONDS = 1800;
    /** New payments one invoice may open in an hour. */
    private const OPEN_PER_HOUR = 10;
    /** How many earlier payments of an invoice are looked at before a new one is opened. */
    private const LOOK_BACK = 5;
    /** An open payment is looked at again by sweep() no sooner than this. */
    private const SWEEP_AFTER_SECONDS = 600;

    /**
     * Replaces the HTTP call in tests: fn(string $method, string $url, array $headers, ?string $body): array{int, string}.
     *
     * @var callable|null
     */
    public static $transport;

    protected ?Pimple\Container $di = null;
    private string $clientKey;
    private string $secretKey;
    private string $mode;

    public function __construct(private array $config)
    {
        $this->clientKey = trim((string) ($config['client_key'] ?? ''));
        $this->secretKey = trim((string) ($config['secret_key'] ?? ''));
        $this->mode = FOSSBilling\Tools::normalizeBoolean($config['test_mode'] ?? false) ? 'sandbox' : 'live';

        if (!str_starts_with($this->clientKey, 'sp_client_') || !str_starts_with($this->secretKey, 'sp_secret_')) {
            throw new Payment_Exception('Enter the client key (sp_client_...) and the secret key (sp_secret_...) from the securepayAPI dashboard.', null, 4001);
        }
    }

    public function setDi(Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?Pimple\Container
    {
        return $this->di;
    }

    public static function getConfig(): array
    {
        return [
            'supports_one_time_payments' => true,
            'supports_subscriptions' => false,
            'can_load_in_iframe' => false,
            'description' => 'Card payments, Apple Pay and Google Pay through securepayAPI. Payments are taken in USD. '
                . 'Keys: https://app.securepayapi.com. Turn on "Test mode" to use the sandbox with the same keys. '
                . 'The domain FOSSBilling runs on must be registered for your securepayAPI account.',
            'logo' => [
                'logo' => 'Securepayapi/Securepayapi.png',
                'height' => '50px',
                'width' => '50px',
            ],
            'form' => [
                'client_key' => ['text', [
                    'label' => 'Client key (sp_client_...)',
                ]],
                'secret_key' => ['password', [
                    'label' => 'Secret key (sp_secret_...)',
                    'secret' => true,
                ]],
                'theme' => ['select', [
                    'label' => 'Payment form colours',
                    'multiOptions' => ['light' => 'Light', 'dark' => 'Dark'],
                ]],
            ],
        ];
    }

    // ------------------------------------------------------------------
    // The invoice page
    // ------------------------------------------------------------------

    /**
     * What the customer sees after choosing this gateway on an invoice.
     */
    public function getHtml($api_admin, int $invoice_id, bool $subscription): string
    {
        $invoice = $this->di['db']->getExistingModelById('Invoice', $invoice_id);
        $invoiceService = $this->di['mod_service']('Invoice');

        if ($invoice->status === Model_Invoice::STATUS_PAID) {
            return $this->paidHtml();
        }
        $cents = (int) round(((float) $invoiceService->getTotalWithTax($invoice)) * 100);
        if ($invoice->status !== Model_Invoice::STATUS_UNPAID || $cents <= 0) {
            return $this->notice('This invoice has nothing to pay by card.');
        }
        // The amount is credited to the client's balance, so the balance must
        // be in US dollars as well: found out here, before any money is taken.
        $client = $this->di['db']->getExistingModelById('Client', (int) $invoice->client_id);
        if ($invoice->currency !== self::CURRENCY || $client->currency !== self::CURRENCY) {
            return $this->notice('Card payment is available for invoices in US dollars only.');
        }

        // Before a new payment is opened, the ones already opened for this
        // invoice are looked at: one may have gone through without this
        // installation hearing of it, or may still be in flight. A customer is
        // never asked to pay again while that is unknown.
        $reuse = null;
        foreach ($this->openedFor($invoice_id) as $tx) {
            try {
                $state = $this->settle($tx);
            } catch (Throwable $e) {
                // Something broke while a captured payment was being credited.
                // Unknown is not unpaid.
                $this->di['logger']->error('securepayAPI transaction #%s could not be settled: %s', $tx->id, $e->getMessage());
                $state = 'pending';
            }
            if ($state === 'paid') {
                return $this->paidHtml();
            }
            if ($state === 'pending') {
                return $this->notice('A payment for this invoice is being confirmed. Please do not pay again. If it does not complete shortly, contact us.');
            }
            if ($state === 'unknown') {
                // securepayAPI did not answer: whether this one was paid is
                // not known, so no other payment is opened next to it.
                return $this->notice('Card payment is not available right now. Please try again later.');
            }
            if ($state === 'unpaid' && $reuse === null) {
                $opened = $this->opened($tx);
                $secret = $this->unseal((string) ($opened['secret'] ?? ''));
                $fresh = time() - (int) ($opened['opened_at'] ?? 0) < self::REUSE_SECONDS;
                if ($secret !== '' && $fresh && (int) ($opened['amount'] ?? 0) === $cents && ($opened['mode'] ?? '') === $this->mode) {
                    $reuse = [(string) $tx->txn_id, $secret];
                }
            }
        }
        // Captured a moment ago, with the invoice not marked paid yet (it is said
        // on the transaction why): the money is on the client's balance, and a
        // second payment would be a second charge.
        $captured = $this->di['db']->findOne(
            'Transaction',
            'invoice_id = ? AND gateway_id = ? AND txn_id IS NOT NULL AND status = ? AND txn_status = ? AND updated_at > ?',
            [$invoice_id, $this->gatewayId(), Model_Transaction::STATUS_PROCESSED, 'succeeded', date('Y-m-d H:i:s', time() - 86400)]
        );
        if ($captured instanceof Model_Transaction) {
            return $this->notice('A payment for this invoice has been received and is being applied. Please do not pay again. If the invoice still shows unpaid, contact us.');
        }
        // Other invoices' payments that were left open, a few at a time.
        $this->sweep(2);

        if ($reuse !== null) {
            return $this->formHtml($reuse[0], $reuse[1]);
        }

        $recent = $this->di['db']->find(
            'Transaction',
            'invoice_id = ? AND gateway_id = ? AND txn_id IS NOT NULL AND created_at > ?',
            [$invoice_id, $this->gatewayId(), date('Y-m-d H:i:s', time() - 3600)]
        );
        if (count($recent) >= self::OPEN_PER_HOUR) {
            return $this->notice('Too many attempts. Please try again in an hour.');
        }

        $number = trim((string) $invoice->serie . ($invoice->nr ? sprintf('%05d', $invoice->nr) : (string) $invoice->id));
        $body = [
            'amount' => $cents,
            'currency' => self::CURRENCY,
            'reference' => 'Invoice ' . substr((string) preg_replace('/[^\x20-\x7E]/', '', $number), 0, 100),
            'externalid' => 'fossbilling-' . $this->gatewayId() . '-' . $invoice_id,
            'metadata' => ['fossbilling_invoice' => (string) $invoice_id, 'module' => 'fossbilling/' . self::VERSION],
            'mode' => $this->mode,
        ];
        if (($this->config['theme'] ?? 'light') === 'dark') {
            $body['theme'] = 'dark';
        }
        $notify = (string) ($this->config['notify_url'] ?? '');
        if (str_starts_with($notify, 'https://')) {
            $body['notify_url'] = $notify;
        }

        $created = $this->api('POST', '/api/v1/payment-intents', $body);
        // securepayAPI refuses the whole payment over a notification address it
        // does not accept. A payment is worth more than a notification: once
        // more without it (the browser's return still settles the invoice).
        if (!$created['ok'] && isset($body['notify_url']) && ($created['body']['error']['code'] ?? '') === 'notify_url_invalid') {
            unset($body['notify_url']);
            $created = $this->api('POST', '/api/v1/payment-intents', $body);
        }
        $id = $created['ok'] ? (string) ($created['body']['id'] ?? '') : '';
        $secret = $created['ok'] ? (string) ($created['body']['client_secret'] ?? '') : '';
        if (!$this->isIntentId($id) || $secret === '') {
            $this->di['logger']->error('securepayAPI: could not open a payment for invoice #%s (HTTP %s %s)', $invoice_id, $created['status'], $created['message']);

            return $this->notice('Card payment is not available right now. Please try again later.');
        }

        // Remembered before the browser gets anything it could pay with: an
        // ordinary FOSSBilling transaction in the state "received". It is what
        // a callback is matched against, what sweep() goes through, and what
        // "Process all received transactions" in the admin panel hands back
        // to this adapter.
        $this->di['mod_service']('Invoice', 'Transaction')->create([
            'gateway_id' => $this->gatewayId(),
            'invoice_id' => $invoice_id,
            'txn_id' => $id,
            'source' => self::SOURCE,
            'post' => [
                'id' => $id,
                'amount' => $cents,
                'mode' => $this->mode,
                'opened_at' => time(),
                // Lets a browser pay this one payment and nothing else; kept
                // encrypted, to hand the same payment to the same invoice again.
                'secret' => $this->seal($secret),
            ],
        ]);

        return $this->formHtml($id, $secret);
    }

    // ------------------------------------------------------------------
    // Notifications, the browser's return and payments left open
    // ------------------------------------------------------------------

    /**
     * Called by FOSSBilling for a transaction of this gateway: a notification
     * from securepayAPI, the browser coming back after the form, or the record
     * made when a payment was opened (when an administrator processes received
     * transactions).
     *
     * None of them is believed: each only names a payment, which is then read
     * back from securepayAPI.
     */
    public function processTransaction($api_admin, int $id, array $data, int $gateway_id): bool
    {
        $db = $this->di['db'];
        $tx = $db->getExistingModelById('Transaction', $id);

        $own = $this->isIntentId((string) ($tx->txn_id ?? ''));
        $intentId = $own ? (string) $tx->txn_id : $this->namedIntent($data);
        if (!$this->isIntentId($intentId)) {
            throw new Payment_Exception('The securepayAPI callback names no payment.', null, 400);
        }

        // Only a payment this installation opened itself is settled: any
        // succeeded payment of the same amount would pass the other checks.
        $opened = $own ? $tx : $db->findOne('Transaction', 'txn_id = ? AND gateway_id = ?', [$intentId, $gateway_id]);
        if (!$opened instanceof Model_Transaction || (int) $opened->gateway_id !== $gateway_id) {
            throw new Payment_Exception('The securepayAPI callback names a payment this installation did not open.', null, 400);
        }
        if (!$own && !empty($tx->invoice_id) && (int) $tx->invoice_id !== (int) $opened->invoice_id) {
            throw new Payment_Exception('The securepayAPI callback does not match the invoice of its payment.', null, 400);
        }

        // A payment this adapter closed as not paid is named again: it is read
        // once more instead of being taken at its own earlier word (a clock
        // that runs ahead, API keys that were changed and changed back).
        if (!$own && $this->closedUnpaid($opened)) {
            $opened->status = Model_Transaction::STATUS_RECEIVED;
            $opened->updated_at = date('Y-m-d H:i:s');
            $db->store($opened);
        }

        try {
            $state = $this->settle($opened);
        } catch (Throwable $e) {
            // Thrown on, FOSSBilling would mark this transaction as failed and
            // stop a whole batch. The record stays as it is and is tried again.
            $this->di['logger']->error('securepayAPI transaction #%s could not be settled: %s', $opened->id, $e->getMessage());
            $state = 'pending';
        }

        if (!$own) {
            // A browser is waiting on its way back to the invoice: one there,
            // more elsewhere. Not for a record of its own: FOSSBilling hands
            // those over one by one, each of them read here already.
            $this->sweep(isset($data['get']['redirect']) ? 1 : 3, (int) $opened->id);

            // A messenger, not a payment: it is closed at once and points at
            // the record that carries the money.
            $tx->status = Model_Transaction::STATUS_PROCESSED;
            $tx->txn_status = $state;
            $tx->note = 'securepayAPI callback for transaction #' . $opened->id . '.';
            $tx->error = null;
            $tx->error_code = null;
            $tx->updated_at = date('Y-m-d H:i:s');
            $db->store($tx);
        }

        return true;
    }

    /**
     * Read one opened payment back and act on what securepayAPI says.
     *
     * @return string paid | pending (money may have moved) | unknown (no answer) | unpaid (still payable) | dead
     */
    private function settle(Model_Transaction $tx): string
    {
        if ($tx->status === Model_Transaction::STATUS_PROCESSED) {
            return $tx->txn_status === 'succeeded' ? 'paid' : 'dead';
        }
        if ($tx->status === Model_Transaction::STATUS_ERROR) {
            return 'dead';
        }

        $opened = $this->opened($tx);
        $read = $this->api('GET', '/api/v1/payment-intents/' . rawurlencode((string) $tx->txn_id));
        if (!$read['ok']) {
            if ($read['status'] === 404 && ($read['body']['error']['code'] ?? '') === 'intent_not_found') {
                // Not this account's: the keys were changed since it was opened.
                $this->close($tx, Model_Transaction::STATUS_ERROR, 'not_found', 'securepayAPI does not know this payment under the current API keys. If the keys were changed, check it in the dashboard of the account that opened it.');

                return 'dead';
            }

            // Unknown is not unpaid.
            return 'unknown';
        }
        $intent = $read['body'];
        $status = (string) ($intent['status'] ?? '');

        if ($status === 'succeeded') {
            return $this->credit($tx, $intent, $opened);
        }
        if ($status === 'processing') {
            return 'pending';
        }
        // "failed" is a declined card: nothing was taken, and the payment
        // stays payable with another card until it expires.
        if ($status === 'requires_payment' || $status === 'failed') {
            $last = is_array($intent['last_attempt'] ?? null) ? $intent['last_attempt'] : [];
            $lastAt = isset($last['at']) ? (int) strtotime((string) $last['at']) : 0;
            if (($last['outcome'] ?? '') === 'pending' && time() - $lastAt < self::WALLET_PENDING_SECONDS) {
                return 'pending';
            }
            $expires = isset($intent['expires_at']) ? (int) strtotime((string) $intent['expires_at']) : 0;
            $age = time() - (int) ($opened['opened_at'] ?? 0);
            // Written down as closed an hour past the end only, for a server
            // clock that runs ahead.
            if (($expires > 0 && $expires + 3600 <= time()) || $age > self::GIVE_UP_SECONDS) {
                $this->close($tx, Model_Transaction::STATUS_PROCESSED, 'expired', 'Not paid: the customer did not complete this payment.');

                return 'dead';
            }
            if ($expires > 0 && $expires <= time()) {
                return 'dead';
            }

            return 'unpaid';
        }

        // A status this version does not know: nothing is concluded from it.
        return 'unknown';
    }

    /** Closed by this adapter as not paid (expired, or not found under the keys of that moment). */
    private function closedUnpaid(Model_Transaction $tx): bool
    {
        if ($this->opened($tx) === []) {
            return false;
        }

        return ($tx->status === Model_Transaction::STATUS_PROCESSED && $tx->txn_status === 'expired')
            || ($tx->status === Model_Transaction::STATUS_ERROR && $tx->txn_status === 'not_found');
    }

    /**
     * The payment was captured. The money is credited exactly once, whoever
     * arrives first: the browser, the notification or a later look.
     */
    private function credit(Model_Transaction $tx, array $intent, array $opened): string
    {
        $db = $this->di['db'];
        $reference = (string) ($intent['transaction_reference'] ?? '');

        // Rules of confirmation: the amount, the currency and the mode are the
        // ones this installation asked for.
        $problem = '';
        if ((int) ($intent['amount'] ?? -1) !== (int) ($opened['amount'] ?? 0) || ($intent['currency'] ?? '') !== self::CURRENCY) {
            $problem = 'securepayAPI reports an amount or currency other than the one this payment was opened with. Reconcile it manually.';
        } elseif (($intent['mode'] ?? '') !== ($opened['mode'] ?? '')) {
            $problem = 'securepayAPI reports this payment in another mode (live or sandbox) than it was opened in. Reconcile it manually.';
        } elseif (($intent['mode'] ?? '') !== 'live' && $this->mode === 'live') {
            // Opened while test mode was on, paid after it was turned off.
            $problem = 'This is a sandbox payment, which moved no money, and test mode is off. Nothing was credited.';
        } elseif (($intent['metadata']['fossbilling_invoice'] ?? '') !== (string) $tx->invoice_id) {
            $problem = 'securepayAPI reports this payment for another invoice. Reconcile it manually.';
        }

        // One caller wins this; the others see it being settled.
        if (!$this->di['mod_service']('Invoice', 'Transaction')->claimForProcessing((int) $tx->id)) {
            $now = $db->getExistingModelById('Transaction', (int) $tx->id);

            return $now->status === Model_Transaction::STATUS_PROCESSED && $now->txn_status === 'succeeded' ? 'paid' : 'pending';
        }
        $tx = $db->getExistingModelById('Transaction', (int) $tx->id);

        if ($problem !== '') {
            $this->close($tx, Model_Transaction::STATUS_ERROR, 'succeeded', $problem);
            $this->di['logger']->error('securepayAPI transaction #%s: %s', $tx->id, $problem);

            return 'dead';
        }

        $invoice = $db->getExistingModelById('Invoice', (int) $tx->invoice_id);
        $client = $db->getExistingModelById('Client', (int) $invoice->client_id);
        if ($client->currency !== self::CURRENCY) {
            $this->close($tx, Model_Transaction::STATUS_ERROR, 'succeeded', 'The payment was captured in USD, but the client\'s balance is kept in another currency. Reconcile it manually.');

            return 'dead';
        }

        $amount = number_format(((int) $intent['amount']) / 100, 2, '.', '');
        $description = 'securepayAPI transaction ' . ($reference !== '' ? $reference : (string) $tx->txn_id);

        // The money goes onto the client's balance, as FOSSBilling's own card
        // gateway does it; the invoice is then paid from that balance. A second
        // run after a crash finds the balance entry and does not add another.
        $already = $db->findOne('ClientBalance', 'type = ? AND rel_id = ?', ['transaction', (string) $tx->id]);
        if (!$already) {
            $this->di['mod_service']('Client')->addFunds($client, $amount, $description, [
                'amount' => $amount,
                'description' => $description,
                'type' => 'transaction',
                'rel_id' => $tx->id,
            ]);
        }

        $tx->status = Model_Transaction::STATUS_PROCESSED;
        $tx->type = Payment_Transaction::TXTYPE_PAYMENT;
        $tx->txn_status = 'succeeded';
        $tx->amount = $amount;
        $tx->currency = self::CURRENCY;
        $tx->note = $description;
        $tx->error = null;
        $tx->error_code = null;
        $tx->updated_at = date('Y-m-d H:i:s');
        $db->store($tx);

        // The money is safe on the balance from here on. What follows only
        // applies it to the invoice; a failure there is said, not hidden.
        try {
            $invoiceService = $this->di['mod_service']('Invoice');
            if ($invoice->status !== Model_Invoice::STATUS_UNPAID) {
                $tx->note = $description . '. The invoice was no longer unpaid: the amount stays on the client\'s balance.';
                $db->store($tx);
            } elseif ($invoiceService->isInvoiceTypeDeposit($invoice)) {
                // A deposit is the money itself: the invoice is marked paid
                // without charging the balance (charging would take the
                // deposit straight back off), and its item is closed.
                $invoiceService->markAsPaid($invoice, false, true);
            } else {
                if (!$invoice->approved) {
                    $invoiceService->approveInvoice($invoice, ['use_credits' => false]);
                }
                $invoiceService->payInvoiceWithCredits($invoice);
                if ($invoice->status !== Model_Invoice::STATUS_PAID) {
                    // FOSSBilling pays an invoice from the balance only when the
                    // balance covers it (a client who owed something already).
                    $tx->note = $description . '. The amount is on the client\'s balance, but the balance does not cover the invoice, so it is still unpaid.';
                    $db->store($tx);
                }
            }
        } catch (Throwable $e) {
            $tx->note = $description . '. The amount is on the client\'s balance, but the invoice could not be marked paid: ' . $e->getMessage();
            $db->store($tx);
            $this->di['logger']->error('securepayAPI transaction #%s: credited, but invoice #%s was not marked paid: %s', $tx->id, $invoice->id, $e->getMessage());
        }

        return 'paid';
    }

    /**
     * Payments of this gateway that were opened and then heard nothing of: the
     * tab was closed and the notification did not arrive. A few of the ones
     * looked at longest ago are read back, so that with any activity on the
     * gateway each of them is settled or closed in the end.
     */
    private function sweep(int $limit, int $except = 0): void
    {
        try {
            $rows = $this->di['db']->find(
                'Transaction',
                'gateway_id = ? AND txn_id IS NOT NULL AND status IN (?, ?) AND updated_at < ? ORDER BY updated_at ASC LIMIT ' . $limit,
                [$this->gatewayId(), Model_Transaction::STATUS_RECEIVED, Model_Transaction::STATUS_PROCESSING, date('Y-m-d H:i:s', time() - self::SWEEP_AFTER_SECONDS)]
            );
            // Whoever is waiting for this request is not kept for long.
            $until = microtime(true) + 6.0;
            foreach ($rows as $tx) {
                if (microtime(true) > $until) {
                    break;
                }
                if ((int) $tx->id === $except || !$this->isIntentId((string) $tx->txn_id) || $this->opened($tx) === []) {
                    continue;
                }
                $this->settle($tx);
                // Still open: it goes to the back of the queue.
                $now = $this->di['db']->getExistingModelById('Transaction', (int) $tx->id);
                if ($now->status === Model_Transaction::STATUS_RECEIVED) {
                    $now->updated_at = date('Y-m-d H:i:s');
                    $this->di['db']->store($now);
                }
            }
        } catch (Throwable $e) {
            // Never in the way of the payment that is being served.
            $this->di['logger']->error('securepayAPI: looking at open payments failed: %s', $e->getMessage());
        }
    }

    private function close(Model_Transaction $tx, string $status, string $txnStatus, string $note): void
    {
        $tx->status = $status;
        $tx->txn_status = $txnStatus;
        if ($status === Model_Transaction::STATUS_ERROR) {
            $tx->error = $note;
        } else {
            $tx->note = $note;
        }
        $tx->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($tx);
    }

    // ------------------------------------------------------------------
    // Records
    // ------------------------------------------------------------------

    /**
     * The payments this gateway opened for an invoice that are not settled yet, newest first.
     *
     * @return Model_Transaction[]
     */
    private function openedFor(int $invoiceId): array
    {
        $rows = $this->di['db']->find(
            'Transaction',
            'invoice_id = ? AND gateway_id = ? AND txn_id IS NOT NULL AND status IN (?, ?) ORDER BY id DESC LIMIT ' . self::LOOK_BACK,
            [$invoiceId, $this->gatewayId(), Model_Transaction::STATUS_RECEIVED, Model_Transaction::STATUS_PROCESSING]
        );

        return array_values(array_filter($rows, fn ($tx): bool => $this->isIntentId((string) $tx->txn_id)));
    }

    /** What was written down when the payment was opened. */
    private function opened(Model_Transaction $tx): array
    {
        $ipn = json_decode((string) ($tx->ipn ?? ''), true);
        $post = is_array($ipn) && is_array($ipn['post'] ?? null) ? $ipn['post'] : [];

        return is_array($ipn) && ($ipn['source'] ?? '') === self::SOURCE ? $post : [];
    }

    /** The payment a notification or a returning browser speaks of. */
    private function namedIntent(array $data): string
    {
        $fromBrowser = $data['get']['sp_intent'] ?? null;
        if (is_string($fromBrowser) && $fromBrowser !== '') {
            return $fromBrowser;
        }
        $raw = $data['http_raw_post_data'] ?? null;
        $body = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (is_array($body) && is_string($body['id'] ?? null)) {
            return $body['id'];
        }

        return is_string($data['post']['id'] ?? null) ? $data['post']['id'] : '';
    }

    private function isIntentId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9]{8,64}\z/', $id) === 1;
    }

    private function gatewayId(): int
    {
        return (int) ($this->config['gateway_id'] ?? 0);
    }

    private function seal(string $secret): string
    {
        if (!function_exists('openssl_encrypt')) {
            return '';
        }
        $iv = random_bytes(12);
        $tag = '';
        $sealed = openssl_encrypt($secret, 'aes-256-gcm', $this->sealKey(), OPENSSL_RAW_DATA, $iv, $tag);

        return $sealed === false ? '' : 'v1:' . base64_encode($iv . $tag . $sealed);
    }

    private function unseal(string $stored): string
    {
        if (!str_starts_with($stored, 'v1:') || !function_exists('openssl_decrypt')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return '';
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->sealKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return $plain === false ? '' : $plain;
    }

    private function sealKey(): string
    {
        return hash('sha256', 'fossbilling-securepayapi|' . $this->secretKey, true);
    }

    // ------------------------------------------------------------------
    // securepayAPI
    // ------------------------------------------------------------------

    /**
     * @return array{ok: bool, status: int, body: ?array, message: string}
     */
    private function api(string $method, string $path, ?array $body = null): array
    {
        $headers = [
            'Authorization: Bearer ' . $this->secretKey,
            'Accept: application/json',
            'User-Agent: securepayAPI-FOSSBilling/' . self::VERSION,
        ];
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
        }

        [$status, $answer] = self::$transport
            ? (self::$transport)($method, self::API . $path, $headers, $payload)
            : $this->curl($method, self::API . $path, $headers, $payload);
        if ($status === 0) {
            return ['ok' => false, 'status' => 0, 'body' => null, 'message' => $answer];
        }
        $decoded = json_decode($answer, true);
        if ($status >= 200 && $status < 300) {
            return is_array($decoded)
                ? ['ok' => true, 'status' => $status, 'body' => $decoded, 'message' => '']
                : ['ok' => false, 'status' => $status, 'body' => null, 'message' => 'Unreadable response.'];
        }

        return [
            'ok' => false,
            'status' => $status,
            'body' => is_array($decoded) ? $decoded : null,
            'message' => is_array($decoded) && is_string($decoded['error']['message'] ?? null) ? $decoded['error']['message'] : '',
        ];
    }

    /**
     * @return array{int, string} the HTTP status (0 when nothing answered) and the body or the reason
     */
    private function curl(string $method, string $url, array $headers, ?string $body): array
    {
        if (!function_exists('curl_init')) {
            return [0, 'The PHP curl extension is missing.'];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $answer = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        return $answer === false ? [0, $error !== '' ? $error : 'No answer.'] : [$status, (string) $answer];
    }

    // ------------------------------------------------------------------
    // What the page shows
    // ------------------------------------------------------------------

    private function notice(string $text): string
    {
        return '<div class="alert alert-info securepayapi-notice" role="status">' . htmlspecialchars(__trans($text), ENT_QUOTES, 'UTF-8') . '</div>';
    }

    private function paidHtml(): string
    {
        $url = (string) ($this->config['invoice_url'] ?? '');
        $go = $url !== '' ? '<script>setTimeout(function () { window.location.href = ' . $this->js($url) . '; }, 1500);</script>' : '';

        return '<div class="alert alert-success securepayapi-notice" role="status">' . htmlspecialchars(__trans('This invoice is paid. Thank you.'), ENT_QUOTES, 'UTF-8') . '</div>' . $go;
    }

    private function formHtml(string $intentId, string $clientSecret): string
    {
        $back = (string) ($this->config['redirect_url'] ?? '');
        $settings = [
            'sdk' => self::SDK,
            'key' => $this->clientKey,
            'intent' => $intentId,
            'secret' => $clientSecret,
            'theme' => ($this->config['theme'] ?? 'light') === 'dark' ? 'dark' : '',
            // FOSSBilling's own address for a gateway's callback, with a
            // redirect back to the invoice: the payment is read back there.
            'back' => $back . (str_contains($back, '?') ? '&' : '?') . 'sp_intent=' . rawurlencode($intentId),
            'text' => [
                'confirming' => __trans('Confirming your payment...'),
                'unavailable' => __trans('Card payment is not available right now. Please try again later.'),
                'slow' => __trans('The payment form is taking long to load. If it does not appear, reload the page or contact us.'),
                'failed' => __trans('The payment did not go through. Please try again.'),
                'stale' => __trans('This payment can no longer be used. Reloading...'),
                'again' => __trans('Please reload the page to try again. If you have already paid, do not pay again: contact us.'),
            ],
        ];
        $box = 'securepayapi-' . bin2hex(random_bytes(4));

        return '<div id="' . $box . '" class="securepayapi-pay" style="max-width:480px;margin:0 auto;text-align:left">'
            . '<div data-sp-note role="status" aria-live="polite" style="margin:0 0 12px"></div>'
            . '<div data-sp-form></div>'
            . '</div>'
            . '<script>(function () {'
            . 'var c = ' . $this->js($settings) . ';'
            . 'var box = document.getElementById(' . $this->js($box) . ');'
            . 'if (!box) { return; }'
            . 'var noteEl = box.querySelector("[data-sp-note]");'
            . 'var formEl = box.querySelector("[data-sp-form]");'
            . 'var ready = false, leaving = false;'
            . 'function note(t) { noteEl.textContent = t || ""; }'
            . 'function start() {'
            . '  if (typeof window.SecurePay !== "function") { note(c.text.unavailable); return; }'
            . '  var o = {'
            . '    clientSecret: c.secret,'
            . '    onReady: function () { ready = true; if (!leaving) { note(""); } },'
            // The id sent back is the one this page was given, not one a message carried.
            . '    onSuccess: function () { leaving = true; note(c.text.confirming); window.location.href = c.back; },'
            . '    onError: function (e) {'
            . '      if (leaving) { return; }'
            . '      if (e && e.code === "intent_not_payable") {'
            // The server knows why: reload once so that it looks the payment up.
            . '        var k = "securepayapi-reloaded-" + c.intent, seen = false;'
            . '        try { seen = window.sessionStorage.getItem(k) === "1"; window.sessionStorage.setItem(k, "1"); } catch (x) { seen = true; }'
            . '        if (seen) { note(c.text.again); return; }'
            . '        note(c.text.stale); setTimeout(function () { window.location.reload(); }, 1500); return;'
            . '      }'
            . '      note(e && e.message ? String(e.message) : c.text.failed);'
            . '    }'
            . '  };'
            . '  if (c.theme) { o.theme = c.theme; }'
            . '  try { window.SecurePay(c.key).mount(formEl, o); } catch (x) { note(c.text.unavailable); return; }'
            . '  setTimeout(function () { if (!ready && !leaving && !noteEl.textContent) { note(c.text.slow); } }, 15000);'
            . '}'
            . 'if (typeof window.SecurePay === "function") { start(); return; }'
            . 'var s = document.createElement("script");'
            . 's.src = c.sdk; s.async = true; s.onload = start; s.onerror = function () { note(c.text.unavailable); };'
            . 'document.head.appendChild(s);'
            . '})();</script>';
    }

    /** A value written into a script on the page. */
    private function js(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
    }
}
