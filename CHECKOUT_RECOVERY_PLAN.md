# Automatic checkout recovery implementation plan

## Goal and scope

Replace the customer-facing payment recovery menu with normal EC-CUBE checkout/order pages and a passive, automatically updating confirmation state only while the payment outcome is unknown. Preserve the intentional design of one KOMOJU session per selected payment method. Implement on a new local branch using model `anthropic/claude-opus-5.5` (available here through `rumoju-anthropic/anthropic/claude-opus-5.5`). Do not commit, push, refund payments, repair historical order 10, or deploy these changes to the shared ngrok instance without a separate request.

The starting branch is `fix/payment-confirmation-page`. Existing uncommitted changes in SessionReturnController, payment_pending.twig, and the Japanese/English translation files are the earlier UI work; carry them onto the new branch. Replace obsolete recovery UI as part of this change, preserving unrelated wording changes.

## Required behavior and invariants

- A checkout attempt is a session restricted to one selected payment method and an immutable amount/currency snapshot. Different payment methods require different sessions. Retrying payment inside a session can create different payment IDs.
- Do not open a replacement payable session while an earlier session/payment can still collect money. A successful session-cancellation HTTP response alone does not prove that its asynchronously cancelled payment is dead.
- A cancellation/expiry of an individual superseded payment must not cancel the EC-CUBE order. Reconcile the session and its relevant payments before releasing anything.
- Captured payment: finalize once and show normal order confirmation. Authorized offline payment: accept the order and show payment instructions/deadline, without calling it paid. Authorized manual-capture card payment: accept without a misleading instruction to pay again. Never infer a successful payment from session `completed` alone.
- Explicitly returning to edit an unfinished checkout or changing the method uses ordinary checkout controls. Close/retire the old attempt behind that action, preserve cart items, and reopen checkout only when safe. A captured/accepted payment racing the edit takes precedence: stop the replacement and show the accepted order.
- Reloading or polling a status URL must never request cancellation. Browser Back must not cause an automatic redirect loop to hosted payment. Mutating replacement/return intent requires the original browser binding and CSRF protection (or the already-supported authenticated provider return contract where appropriate).
- Unknown outcomes, API failures, malformed responses, and polling timeout preserve reservations and prohibit another payable attempt. Do not label a failed lookup as a successful check.
- Genuine capture after a legitimately released/cancelled order remains a visible merchant-review exception, never automatic resurrection or refund. Record every observed capture, including non-current payments, rather than silently discarding mismatches.
- Keep callback state, browser binding, webhook HMAC, order/session/payment correlation, expected amount/currency checks, and no-store/referrer protections. Preserve legacy order/refund support intentionally; do not weaken identity checks to permit arbitrary payment-ID replacement.
- Stock/points rollback, order acceptance/capture, cart cleanup, and confirmation mail remain idempotent under webhook/browser/worker races. A stale snapshot must not override a newer terminal decision.

## 1. Shared reconciliation and payment identity

Primary files: `Service/WebhookService.php`, `Service/PendingReservationService.php`, `Service/PaymentAttemptTransitionTrait.php`, `Controller/SessionReturnController.php`, `KomojuClient.php`, service registration and related repository/entity code.

Introduce one focused reconciliation service used by browser returns, webhooks, session replacement, and scheduled recovery. Separate provider observation/correlation from locked order transitions. Its explicit outcomes should cover accepted (captured or authorized), needs customer payment action, safe to reopen, unresolved, and merchant review. Keep this a small domain service, not a generic state-machine framework.

Validate webhook events against their session and order; when an event disagrees with the bound/current payment, retrieve authoritative session/payment state instead of treating the first payment ID as immutable. Verify the new payment belongs to that exact session and matches expected financial details before applying it. Do not blindly overwrite the payment ID on every webhook. Retain superseded payment identities and outcomes in durable auditable data using the smallest appropriate schema/log extension; keep the canonical successful payment identity stable for refunds.

Before cancellation/expiry releases a reservation, establish that the session is closed/unpayable and no relevant payment can still complete. A pending session with a failed/cancelled individual payment can still be retried. Provider lookup failure must leave it unresolved and recoverable. Handle both cancellation-then-capture and capture-then-cancellation deliveries safely.

Use existing transaction/locking conventions and refresh/recheck local state before mutation. Avoid holding database locks across avoidable remote requests; ensure any observation used to release stock actually proves terminality, not just a transient pending/failed snapshot.

## 2. Ordinary checkout and method-specific replacement

Primary files: `Service/Method/KomojuPayment.php`, `EventListener/PendingCheckoutListener.php`, `Controller/SessionReturnController.php`, `Resource/template/default/shopping/shopping.twig` and `komoju_payment.twig` as required.

Replace blanket routing to the options page with intent-aware normal checkout/order routing. Allow the customer to see ordinary order review and payment-method controls while protecting cart/order mutations and final submission. A deliberate edit/method change requests retirement of the old checkout attempt through an authenticated, CSRF-protected action; status polling alone cannot do so. Persist retirement intent when necessary so the worker can finish it after the browser closes. Do not replay a captured stale form payload or automatically create a new payment after an order has been accepted.

Keep `payment_types` restricted to the selected configured method. Store immutable method information alongside the existing amount/currency snapshot when necessary for correlation/recovery. Replace `cancelPreviousSessions()`'s current cancel-HTTP-200 shortcut with terminal-state reconciliation. Only create a new session on normal payment submission after retirement has completed. A change of method does not by itself create a new EC-CUBE order.

Separate normal successful provider return from explicit return-to-checkout intent. Keep valid callbacks for in-flight sessions created before this change. Remove the obsolete customer abandon action if no supported caller remains; do not leave unused recovery buttons/endpoints/flags.

## 3. Passive confirmation UI and accepted-order presentation

Primary files: `Resource/template/default/shopping/payment_pending.twig`, both locale files, the return/status controller, and accepted-order presentation where needed.

Remove customer-facing recheck, resume, and cancel recovery choices and their obsolete explanatory text. Use a short accessible confirming-payment state with an aria-live status and clear spacing. Suggested copy:

- JA: `お支払い状況を確認しています` / `確認ができ次第、自動で画面が切り替わります。もう一度お支払いをする必要はありません。`
- EN: `Confirming your payment` / `This page will update automatically. You don’t need to submit another payment.`

Poll a browser-bound read/reconciliation endpoint with a bounded cadence (initial default: every 2 seconds, at most 30 seconds), no overlapping requests, and a total wall-clock timeout even on network errors. On a resolved outcome navigate only to server-selected same-origin checkout/confirmation routes. Do not expose secrets or treat an arbitrary redirect URL as trusted. After the bound expires, stop the spinner and show a truthful delay message, a safe order reference, and a shop-contact link—not payment options or false failure. Support a useful no-JavaScript presentation without a refresh/cancel menu. Do not continuously reload the whole page.

Accepted offline methods must expose their valid instructions and deadline using existing provider/core presentation where available, without labelling awaiting payment as captured. Do not invent payment instructions or expose them to an unbound browser.

## 4. Recovery without an open browser

Add a bounded, registered Symfony console command using the same reconciliation service. It must process unresolved attempts and persisted retirement requests in batches, survive an individual lookup failure, avoid repeatedly processing one stuck first page, and be safe when overlapping with webhooks or another invocation. Do not cancel live accepted/offline orders merely because they are old or the shopper left. Unsubmitted sessions can be released once provider expiry/closure and payment terminality are verified.

Provide exact once-per-minute cron/scheduler setup in README, command exit/log behavior, and a clear deployment requirement: recovery after browser closure needs that schedule installed. Do not claim that creating a command installs a schedule. Exercise the command with isolated fixtures; do not change the shared host's cron or containers. If deployed later, install the schedule as part of deployment rather than relying on page traffic or an in-process web-request timer.

## 5. Merchant exceptions, persistence, and documentation

Surface late/unmatched captured payments prominently on the admin order page with payment identity, amount, and review guidance. Preserve existing protected financial logs. Avoid shopper-facing provider names. No automatic refund, order reinstatement, or new shop-owner email beyond existing confirmation behavior.

If adding persistence, follow existing Doctrine migration/install/update/backup/restore conventions; include every affected path and tests. Maintain PHP 7.4 / EC-CUBE 4.2 and 4.3 compatibility. Update README and CHANGELOG with the new flow, removal of recovery controls, session-per-method invariant, reconciliation command/schedule, and merchant-review handling. Correct documentation that says `payment.failed` cancels orders; the current handler only logs a retryable failure.

## 6. Verification and acceptance

Work statically until edits are complete. Then run only the focused affected test files (and directly affected callers) with the existing PHPUnit 9.6 bootstrap; add behavioral regression tests for uncertain edges. Do not run the entire suite or change CI workflows unnecessarily.

Required regression cases:

1. Session S: payment A cancelled, replacement payment B captured; both webhook orders and browser return converge to one accepted/paid order without restoring stock.
2. Duplicate/stale events, current-payment rotation, foreign session/order/amount/currency, and multiple captured payments cannot corrupt identity or cause duplicate fulfillment.
3. Method switch A -> B creates a B-only session only after A can no longer collect; cancellation HTTP 200 with a pending payment is insufficient.
4. Capture/authorization racing retirement blocks the new session and returns accepted-order presentation. Accepted offline orders retain payment instructions and expiry behavior.
5. Browser Back and ordinary checkout edits preserve items without a redirect loop or a recovery-options menu. Plain status polling cannot cancel, and forged/unbound retirement requests cannot mutate anything.
6. Timeout/API failure/malformed response leaves stock/points held, avoids false success, and prevents another payment. Scheduled reconciliation works without a browser and makes one terminal transition.
7. Genuine late capture after release produces visible merchant review, no automatic refund/reinstatement, and no duplicate mail/cart cleanup.
8. Existing refund/capture and callback compatibility remain intact; update directly affected contract tests rather than pinning old implementation wording.

Visually verify Japanese and English waiting/delayed/accepted states at desktop and mobile widths in an isolated real EC-CUBE runtime where possible, including bounded polling/navigation. Use fresh disposable test orders only. The shared ngrok instance currently points to `eccube-431-pgsql` at port 8432 and contains historical order 10; do not redeploy or mutate that order for verification. If the full runtime cannot be reached, exercise actual Twig rendering/browser behavior with an isolated harness and report the integration limit explicitly. Clean up throwaway fixtures/scripts.

Report branch, implementation model actually used, delivered behavior, exact focused check commands/results, visual verification, and any environment/deployment limitations. Leave changes local and uncommitted.

## Execution record

Implemented on `fix/automatic-checkout-recovery` with the smallest diff that resolves the issue, per the review request to prefer a minimal correct change over a broader rewrite:

- No new tables, entities, or migrations. A superseded payment is recorded in the protected plugin log (`payment A superseded by B on the same session`), and `komoju_payment_id` moves to the later payment only after its session is verified (`PaymentAttemptTransitionTrait::bindSessionPayment`).
- Reconciliation rules stay in `PendingReservationService` (`isReleasable`, new `fetchSession`/`sessionFor`, new `reconcileOpen`) instead of a new service; the admin controller's private session lookup moved there.
- Webhooks cancel only when the session cannot be paid (`WebhookService::sessionCannotBePaid`); a lookup failure throws so KOMOJU redelivers.
- The cart/checkout guard redirects to the new tokenized `Komoju42_session_checkout` route; the customer cancel route and resume/cancel buttons are removed; the status page polls inline (no new asset file).
- Admin late-capture warning already existed (`capture_after_release` timeline row); unchanged.
- `komoju:payments:reconcile` (`Command/ReconcilePaymentsCommand.php`) wraps `reconcileOpen`; it needs the cron entry documented in README.

Contract tests whose old behavior was intentionally changed were updated (bare HTTP 200 from cancelSession no longer proves a prior session dead; a same-session retry payment is accepted instead of rejected; the removed resume/cancel parameters and abandon route). An earlier version of this section wrongly said the user forbade modifying existing tests; that was not a user instruction.
