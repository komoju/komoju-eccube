# KOMOJU Payment Plugin for EC-CUBE

The official [KOMOJU](https://komoju.com) payment gateway plugin for [EC-CUBE](https://www.ec-cube.net).

Customers are redirected to KOMOJU's hosted payment page at checkout. Card data never touches your EC-CUBE server (PCI DSS compliant).

## Supported EC-CUBE Versions
4.3.0, 4.3.1, 4.2.0, 4.2.1, 4.2.2, 4.2.3

## Supported Payment Methods

Payment methods available to your KOMOJU account can be synchronized from the plugin settings:

- Credit cards (Visa, Mastercard, JCB, AMEX, Diners, Discover)
- Konbini (convenience store payments)
- Bank transfer
- Pay-easy
- PayPay
- LINE Pay
- Merpay
- Carrier billing
- E-money (WebMoney, BitCash, NET CASH)

## Features

- **Hosted payment page** -- no card data stored on your server
- **Authorize & capture** or **authorize only** (manual capture from admin)
- **Full and partial refunds** from the EC-CUBE order edit page
- **Webhook-driven status sync** -- order statuses update automatically when payments are captured, refunded, cancelled, expired, or failed
- **Admin audit log** with search, CSV export, retention policy, and toggle
- **Order confirmation emails** -- EC-CUBE's configured order email and mail history are generated when KOMOJU first finalizes the order, through either the browser return or a webhook
- **KOMOJU dashboard link** on every order for quick reference

## Installation

1. Download the plugin archive from [Releases](https://github.com/komoju/komoju-eccube/releases) (or archive the repository root yourself).
2. In the EC-CUBE admin panel, go to **Owner's Store > Plugins > Upload and Install** and upload the archive.
3. Enable the plugin and clear the cache (**Content Management > Cache Management**).
4. Go to **KOMOJU Payment > Settings** and enter your API keys from the [KOMOJU dashboard](https://app.komoju.com).
5. Click **Connect to KOMOJU** to sync available payment methods.
6. Register the displayed webhook endpoint URL and secret in your KOMOJU dashboard's webhook settings.
7. Under **Shop Settings > Payment Method**, show the methods you want to offer, and under **Shop Settings > Delivery Method**, assign them to delivery methods. Newly synchronized methods start hidden and unassigned. While checkout has no usable KOMOJU method, KOMOJU settings also shows **Resume payment methods**, which shows several methods in one step and flags any that still need a delivery assignment.

## Updating

Back up the shop files and database and put the shop in maintenance mode. Keep the plugin enabled if it is already enabled. Prefer the command line for production shops.

If the admin uploader reports that the previous version is still loaded, return to the plugin list and upload the same archive once more. This stops the old version from adding default payment methods. If the redirect shows a system error, sign in again and check the plugin list before retrying: EC-CUBE may still be rebuilding its cache. If the update remains incomplete, contact support. Do not uninstall the plugin or run repair.

**On MySQL, use the command line when upgrading from 1.2.0 or 1.3.0.** EC-CUBE can load the old payment table definition during archive upload and reject the foreign key before the plugin can run.

For a command-line update, deploy the new files to `app/Plugin/Komoju42` **before** clearing the cache. From the EC-CUBE root in the shop's environment, run:

```sh
php bin/console cache:clear --no-warmup
php bin/console eccube:plugin:update Komoju42
php bin/console cache:warmup
```

Before reopening checkout, verify the payment methods for each delivery method. An update cannot reconstruct choices already overwritten by an earlier version.

Updates do not add payment methods or change existing payment settings and delivery associations. To refresh the methods available to your account, use **Update payment methods** in KOMOJU settings. Synchronization preserves existing shop settings, adds new methods as hidden and unassigned, and removes methods no longer returned by KOMOJU. An empty or invalid response leaves payment methods unchanged. If one shop payment is linked to different KOMOJU methods, checkout and recovery cannot use it. Contact support to resolve the conflict before synchronizing again.

Disabling and re-enabling this version preserves payment visibility, including repeated lifecycle commands. Older versions hid payments on disable without recording their previous visibility. After upgrading from an older version, the dashboard and plugin list show a notice while no visible KOMOJU method has an enabled delivery assignment. KOMOJU settings then shows **Resume payment methods**, where you select the methods you want to offer. Hidden methods are not preselected; resuming preserves existing names, fees, limits, and delivery associations without synchronizing or repairing historical data, and methods without an enabled delivery assignment are flagged. The section is shown only while checkout has no usable KOMOJU method; otherwise manage visibility under **Shop Settings > Payment Method**. The notice is advisory, not a forced setup step. Use maintenance mode until checkout is verified, and do not uninstall/reinstall as an update shortcut.

The recovery page lists only registered methods currently available in KOMOJU using your saved API credentials, and rechecks availability before resuming your selection. Missing credentials or a failed availability check block resumption without changing payment settings. Save valid credentials and reload the page to retry. These checks do not synchronize methods; updates and disable/enable cycles do not require a KOMOJU API call.

After a reinstall, **Repair historical payment data** restores missing records and credentials first. It only re-links orders when every required payment method is available. If repair is incomplete, refresh the settings page, synchronize available methods, and retry repair. If a required method is no longer available, contact support. Complete recovery before uninstalling again to avoid overwriting the backup. This is separate from resuming payment methods and is not needed for a normal upgrade.

## Webhook Events

| Event | Action |
|---|---|
| `payment.captured` | Order status set to **Paid** |
| `payment.refunded` | Refund recorded, order status set to **Cancelled** |
| `payment.cancelled` | Order cancelled once nothing on its session can still be paid |
| `payment.expired` | Order cancelled once nothing on its session can still be paid |
| `payment.failed` | Logged; the customer may retry on the same session |
| `payment.updated` | Status updated based on payment state |

Webhooks are verified using HMAC-SHA256 signature validation.

Each KOMOJU session is created for the single payment method the customer selected, so changing the method needs a new session. A session also accepts a new payment after an earlier one fails or is cancelled: the order follows the later payment on the same session, and the earlier payment's `payment.cancelled` does not cancel the order while the session can still be paid. A new session is never created while an earlier one for the order can still take money.

## Interrupted Checkout

Returning from KOMOJU before the payment outcome is known first re-checks a still-processing payment for up to 3 seconds. If it is still unsettled, the confirmation page shows the order number and a **ご注文手続きに戻る** (Return to checkout) button. The button requests cancellation of the unfinished payment session; checkout reopens with the cart intact only once cancellation is confirmed. If payment succeeds instead, the customer goes to order completion. The page continues checking every 2 seconds for 30 seconds, then every 10 seconds for up to 10 minutes, including when the customer returns to the tab within that period. Polling never requests cancellation. Only the browser that started the payment can use the button or see the order number; other browsers are directed to contact the shop.

Going back to the cart or checkout during an unresolved payment counts as leaving that payment. A session with nothing paid is cancelled, and checkout reopens with the cart intact once KOMOJU confirms nothing on it can complete, with the message 「お支払いは完了していません。このご注文の料金は請求されません。」; the customer can then change the cart or the payment method normally. A payment still in flight is waited for on the confirmation page, and an accepted payment goes to the completed order. Until then, cart edits and another checkout are blocked for that cart, preserving its items, reserved stock, and points.

Reserved stock and points are restored when the order can no longer be paid:

- **No payment can complete on the session** (it is cancelled, completed, or expired, and its payment is absent, failed, cancelled, or expired): the return or status check restores the reservation and reopens the order for checkout.
- **A payment is still in flight** (for example, a session cancelled while its payment is pending): KOMOJU cancels that payment asynchronously, and the `payment.cancelled`/`payment.expired` webhook restores the reservation.

If a payment is nevertheless captured after its reservation was restored (or a second payment is captured for an already-paid order), the order is not revived and the payment is not applied. The event log on the order page flags the capture for refund, and the shop's order address (基本設定 > 送信元メールアドレス) receives one email per such payment with the order number, KOMOJU payment ID, amount, and a link to the payment, so the shop can refund or contact the customer before the customer asks.

KOMOJU sends no notification when a customer leaves a session without paying and never returns. Schedule the reconciliation command once a minute to release those reservations:

```
* * * * * cd /path/to/ec-cube && php bin/console komoju:payments:reconcile >> var/log/komoju_reconcile.log 2>&1
```

It only reads KOMOJU and never cancels a session. It cancels a 決済処理中 order older than `--min-age` minutes (default 10) only when KOMOJU shows nothing on its session can be paid, checking at most `--limit` orders (default 500) per run. It prints `checked`, `released`, and `failed` counts and exits 1 when any lookup failed; failed orders are retried on the next run. Without the schedule, abandoned orders keep their stock until a shop releases them: the KOMOJU section of the admin order page shows **KOMOJU決済を取消して在庫を戻す**, which cancels the KOMOJU session and applies the same rules (no payment that can complete: restore stock and points and cancel the order; payment in flight: wait for the cancellation webhook; completed payment: change nothing).

## Development

Plugin installation, enabling, and disabling are done through the EC-CUBE admin panel.

## Testing

Use [KOMOJU test cards](https://docs.komoju.com/en/api/overview/#payment_details) in your test environment to verify the payment flow.

Order confirmations use the shop's EC-CUBE mail service when a browser return or webhook first accepts the order, including authorized payments awaiting collection. Repeated callbacks and later capture do not resend. Delivery is not retried automatically; check the mail logs before resending from the admin order. Mail history is not proof of SMTP delivery. Previously completed orders are not emailed retroactively.

Confirmation delivery follows EC-CUBE's normal request transaction: mail can be sent before the outer database commit. A later rollback cannot unsend it, and mail-history database errors can affect that transaction.

CI runs `tests/integration/order_confirmation.php` against fresh EC-CUBE 4.2.3/PHP 7.4 and 4.3.1/PHP 8.1 installations with MailCatcher on `[self-hosted, public-release]` runners. Installation and regression checks run as the isolated non-root build user, with the validation database inside that job's `TMPDIR`. The checks cover actual SMTP delivery, customer and shop Bcc recipients, text/HTML content, duplicate callbacks, authorization followed by capture, rejected amounts, and SMTP failure without automatic retry.

## Security

- HMAC-SHA256 webhook signature verification
- CSRF protection on all admin operations
- No card data passes through EC-CUBE (PCI DSS compliant)
- Pessimistic locking on refund operations to prevent race conditions

## Links

- [KOMOJU Documentation](https://docs.komoju.com)
- [KOMOJU Dashboard](https://app.komoju.com)
- [EC-CUBE Official Site](https://www.ec-cube.net)

## License

See [LICENSE.txt](LICENSE.txt) for license details.
