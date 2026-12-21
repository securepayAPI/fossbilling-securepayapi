# securepayAPI gateway for FOSSBilling

Card payments, Apple Pay and Google Pay on FOSSBilling invoices through
[securepayAPI](https://securepayapi.com). The customer chooses securepayAPI on
the invoice and pays in a card form on the payment page. The form is an iframe
served by securepayAPI, so card numbers never reach the FOSSBilling server.
3-D Secure runs inside the form.

Version 1.0.0: one payment per invoice, started by the customer. Subscriptions
and refunds from inside FOSSBilling are not in this version.

Requires FOSSBilling 0.8.9 or later.

## Install

From the FOSSBilling admin panel: **Extensions**, find securepayAPI, install.

By hand: copy the contents of this archive into
`library/Payment/Adapter/Securepayapi/`, so that the folder holds
`Securepayapi.php` and `Securepayapi.png`.

## Set up

1. **System → Payment gateways → New payment gateway**: install
   **Securepayapi**.
2. Paste the client key (`sp_client_...`) and the secret key (`sp_secret_...`)
   from the securepayAPI dashboard, https://app.securepayapi.com. No account
   yet: https://app.securepayapi.com/join
3. Enable the gateway and one-time payments, and allow it for USD.
4. The domain FOSSBilling runs on must be the website of your securepayAPI
   account or a subdomain of it. Otherwise the payment form does not load: ask
   support@securepayapi.com to add the domain.
5. Leave **Test mode** on and pay a test invoice with a test card: cardholder
   `Jonathan Suit` (required), any future expiry such as `03/30`, CVC `737`.
   - `4111 1111 1111 1111` approves straight through
   - `5201 2815 0512 9736` frictionless 3-D Secure
   - `4212 3456 7891 0006` forces a 3-D Secure challenge
   - CVC `736` instead of `737`: a declined card

   The full list: https://doc.securepayapi.com/sandbox#test-cards
6. Turn **Test mode** off to take real payments. The keys are the same.

## What to know

- Payments are taken in USD. On an invoice in another currency, or for a
  client whose balance is kept in another currency, the gateway says so and
  opens no payment.
- Customers see the gateway under the title set in its settings
  ("Securepayapi" after installation). Change it there, for example to
  "Card".
- Apple Pay is offered only after the domain has been added for Apple Pay in
  the securepayAPI dashboard (**Settings**).
- An invoice is marked paid when the customer's browser returns from the form,
  or when securepayAPI's notification arrives (10 seconds after the payment,
  with two more tries), whichever comes first.
- If both are lost (the tab was closed and the notification did not get
  through), the payment is found the next time the gateway is used: on every
  payment page and callback it also checks a few payments that were left
  open. On a quiet installation, press **Process all received transactions**
  under **Transactions** to check them at once. FOSSBilling's cron job does
  not do this for a gateway.
- An installation on plain `http://`, or one securepayAPI cannot reach from
  the internet, gets no notifications; the rest still works.
- Every payment the gateway opens is an entry under **Transactions**:
  - `received`: opened, not paid yet. It is closed by itself when the payment
    expires.
  - `processed` with an amount: the payment. Its note holds the securepayAPI
    payment reference.
  - `processed` without an amount and a note "securepayAPI callback for
    transaction #N": a notification or the browser's return, kept as
    FOSSBilling records it. The money is on transaction #N.
  - `error`: something to look at by hand; the reason is on the transaction.

## How a payment is confirmed

Neither the browser nor a notification is believed. Each only names a payment;
the gateway then reads that payment back from securepayAPI with the secret key
and credits the invoice only when all of this holds:

- the payment is one this installation opened itself, for this invoice;
- securepayAPI reports it `succeeded`;
- the amount, the currency and the mode (live or sandbox) are the ones it was
  opened with.

The amount is added to the client's balance and the invoice is paid from it, as
FOSSBilling's own card gateway does. It is credited once, whichever arrives
first.

While a payment is being processed the customer is shown "a payment is being
confirmed" and is not offered the form again. While securepayAPI cannot be
reached, no second payment is opened next to one already open.

A declined card leaves the same payment open: the customer can try another
card. A sandbox payment is never credited while test mode is off.

If a payment is captured but the invoice can no longer take it (paid another
way meanwhile, cancelled), the amount stays on the client's balance and the
transaction's note says so.

## Support

support@securepayapi.com · https://doc.securepayapi.com

## Development

`package/` is the extension exactly as it is zipped for the FOSSBilling
extension directory. `_dev/` is not shipped.

    php _dev/test.php                                   the adapter, against _dev/stub.php
    node _dev/page.test.mjs <folder with jsdom> <php>   the payment form's script
    node _dev/build.mjs                                 writes securepayapi-fossbilling-<version>.zip

`_dev/stub.php` is a stand-in for FOSSBilling written from its source (0.8.9).

### How 1.0.0 was checked

On FOSSBilling 0.8.9 with PHP 8.3 and MariaDB, with securepayAPI itself
replaced by a stand-in: installing and enabling the gateway, the payment page,
the browser's return and the notification through `ipn.php`, "Process all
received transactions", payments left open, deposit invoices, an unapproved
invoice, a wrong amount, a declined card followed by another card, an expired
payment, forged and foreign callbacks, and invoices or clients not in USD.

Not covered by that run: two callbacks at the very same instant (the adapter
relies on FOSSBilling's atomic claim of a transaction), and installation
through FOSSBilling's extension manager.

## Licence

MIT. See [LICENSE](LICENSE).
