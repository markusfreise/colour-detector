<?php
/**
 * Paying with Stripe: a subscription by month or year, or one payment for a licence without end.
 * Card data never touches this server; Stripe's own pages take it.
 */

declare(strict_types=1);

const STRIPE = 'https://api.stripe.com/v1/';

function stripe(string $method, string $path, array $fields = []): array
{
    $answer = http($method, STRIPE . $path, $fields, ['Authorization: Bearer ' . (config('stripe')['secret_key'] ?? '')]);
    if ($answer['status'] >= 400) {
        error_log('Stripe ' . $path . ': ' . json_encode($answer['data']['error'] ?? $answer['status']));
        fail(502, 'The payment service did not accept the request. Please try again later.');
    }
    return $answer['data'];
}

function startCheckout(): never
{
    method('POST');
    $user = requireUser();
    $body = body();
    $name = (string) ($body['plan'] ?? '');
    $product = productByKey($name);
    $price = $product ? priceIdOf($name) : '';
    if (!$product || $price === '') {
        fail(422, 'This plan is not offered.');
    }
    $pack = $product['type'] === 'credit_pack';
    if ($pack && planOf($user) !== null) {
        fail(409, 'Your plan already unlocks every picture.');
    }
    if ((int) $user['lifetime'] === 1) {
        fail(409, 'This account already has a lifetime licence.');
    }
    $once = $product['type'] !== 'subscription';
    if (!$once && isPro($user)) {
        fail(409, 'This account already has a subscription. Change it under "Manage subscription".');
    }
    $german = ($body['lang'] ?? '') === 'de';
    // German VAT, inside the gross price (a tax rate made by stripe-setup.php).
    $vat = (string) (config('stripe')['tax_rate'] ?? '');
    $fields = [
        'mode' => $once ? 'payment' : 'subscription',
        'line_items' => [['price' => $price, 'quantity' => 1]],
        'client_reference_id' => $user['id'],
        'metadata' => ['plan' => $name],
        'success_url' => config('app_url') . ($pack ? '#billing=pictures' : '#billing=ok'),
        'cancel_url' => config('app_url') . '#billing=cancelled',
        'allow_promotion_codes' => 'true',
        // Stripe's page in the language of the app.
        'locale' => $german ? 'de' : 'en',
        // Markus Freise sells, Stripe only takes the payment: not Stripe's Managed Payments, which
        // is on by default for the account and would make Stripe the seller.
        'managed_payments' => ['enabled' => 'false'],
        // Digital content that starts at once: the buyer agrees to that and so gives up the right
        // of withdrawal (Section 356 (5) BGB). Needs the terms URL in Stripe's public details.
        'consent_collection' => ['terms_of_service' => 'required'],
        'custom_text' => ['terms_of_service_acceptance' => ['message' => $german
            ? 'Ich stimme den [AGB](' . config('app_url') . 'de/agb/) zu und verlange, dass Watercolourlove sofort freigeschaltet wird' . ($pack ? ' und die Bilder sofort gutgeschrieben werden' : '') . '. Mir ist bekannt, dass ich damit mein Widerrufsrecht verliere.'
            : 'I agree to the [terms](' . config('app_url') . 'terms/) and ask for Watercolourlove to be unlocked' . ($pack ? ' and the pictures to be credited' : '') . ' at once. I understand that I thereby lose my right of withdrawal.']],
    ];
    // A payment once gets an invoice too; subscriptions have their own. A subscription keeps the
    // VAT as its default, so it stays when the buyer switches between monthly and yearly.
    if ($once) {
        $fields['invoice_creation'] = ['enabled' => 'true'];
        if ($vat !== '') {
            $fields['line_items'][0]['tax_rates'] = [$vat];
        }
    } elseif ($vat !== '') {
        $fields['subscription_data'] = ['default_tax_rates' => [$vat]];
    }
    // What was paid for pictures lately comes off the first plan, as a coupon for this one checkout.
    // Stripe takes either a discount or promotion codes, not both.
    $deduction = $pack ? 0 : deductionOn(packDeduction($user), (int) (priceOf($price)['amount'] ?? 0));
    if ($deduction > 0) {
        $coupon = stripe('POST', 'coupons', [
            'amount_off' => $deduction,
            'currency' => plans()['currency'] ?? 'eur',
            'duration' => 'once',
            'max_redemptions' => 1,
            'name' => $german ? 'Bezahlte Bilder' : 'Pictures paid for',
            'metadata' => ['user' => (string) $user['id']],
        ]);
        $fields['discounts'] = [['coupon' => $coupon['id']]];
        unset($fields['allow_promotion_codes']);
        $fields['metadata']['deduction'] = (string) $deduction;
    }
    if ($user['stripe_customer']) {
        $fields['customer'] = $user['stripe_customer'];
    } else {
        $fields['customer_email'] = $user['email'];
        if ($once) {
            $fields['customer_creation'] = 'always';
        }
    }
    send(['url' => stripe('POST', 'checkout/sessions', $fields)['url']]);
}

function openPortal(): never
{
    method('POST');
    $body = body();
    $user = requireUser();
    if (!$user['stripe_customer']) {
        fail(409, 'There is nothing to manage yet.');
    }
    $locale = ($body['lang'] ?? '') === 'de' ? 'de' : 'en';
    send(['url' => stripe('POST', 'billing_portal/sessions', ['customer' => $user['stripe_customer'], 'return_url' => config('app_url'), 'locale' => $locale])['url']]);
}

/** What Stripe knows about a subscription, written to its account. */
function storeSubscription(array $subscription): void
{
    // The end of the paid period moved from the subscription to its items in newer API versions.
    $until = $subscription['current_period_end'] ?? $subscription['items']['data'][0]['current_period_end'] ?? null;
    run('UPDATE users SET sub_id = ?, sub_status = ?, sub_until = ? WHERE stripe_customer = ?', [
        $subscription['id'],
        $subscription['status'],
        $until,
        $subscription['customer'],
    ]);
}

function stripeWebhook(): never
{
    method('POST');
    $payload = file_get_contents('php://input') ?: '';
    $parts = [];
    foreach (explode(',', $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '') as $part) {
        [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
        $parts[$key][] = $value;
    }
    $time = (int) ($parts['t'][0] ?? 0);
    $expected = hash_hmac('sha256', $time . '.' . $payload, (string) (config('stripe')['webhook_secret'] ?? ''));
    $signed = false;
    foreach ($parts['v1'] ?? [] as $candidate) {
        $signed = $signed || hash_equals($expected, $candidate);
    }
    if (!$signed || abs(time() - $time) > 300 || (config('stripe')['webhook_secret'] ?? '') === '') {
        fail(400, 'Invalid signature.');
    }
    handleStripeEvent(json_decode($payload, true) ?: []);
}

/** One event of Stripe, its signature checked. */
function handleStripeEvent(array $event): never
{
    // Stripe may send an event more than once.
    try {
        run('INSERT INTO stripe_events (id, at) VALUES (?, ?)', [(string) ($event['id'] ?? ''), time()]);
    } catch (PDOException) {
        send(['received' => true, 'duplicate' => true]);
    }
    run('DELETE FROM stripe_events WHERE at < ?', [time() - 30 * 86400]);

    $object = $event['data']['object'] ?? [];
    switch ($event['type'] ?? '') {
        case 'checkout.session.completed':
            $userId = (int) ($object['client_reference_id'] ?? 0);
            // The deduction for packs is used up with the plan it went into.
            if ((int) ($object['metadata']['deduction'] ?? 0) > 0 && in_array($object['payment_status'] ?? '', ['paid', 'no_payment_required'], true)) {
                run('UPDATE users SET deduction_used_at = ? WHERE id = ? AND deduction_used_at IS NULL', [time(), $userId]);
            }
            if ($object['customer'] ?? null) {
                run('UPDATE users SET stripe_customer = ? WHERE id = ?', [$object['customer'], $userId]);
            }
            $bought = productByKey((string) ($object['metadata']['plan'] ?? '')) ?? ['type' => 'lifetime'];
            if (($object['mode'] ?? '') === 'payment' && ($object['payment_status'] ?? '') === 'paid') {
                // A pack adds its credits; a payment before packs existed was the lifetime licence.
                if ($bought['type'] === 'credit_pack') {
                    if (recordPackPurchase($userId, $bought, $object)) {
                        addCount('purchase_pack');
                    }
                } else {
                    run('UPDATE users SET lifetime = 1 WHERE id = ?', [$userId]);
                    addCount('purchase_plan');
                }
            } elseif (($object['mode'] ?? '') === 'subscription' && ($object['subscription'] ?? null)) {
                storeSubscription(stripe('GET', 'subscriptions/' . $object['subscription']));
                addCount('purchase_plan');
            }
            break;
        case 'customer.subscription.created':
        case 'customer.subscription.updated':
        case 'customer.subscription.deleted':
            storeSubscription($object);
            break;
        case 'charge.refunded':
            // A pack gives back its credits as far as they are not spent; a licence paid once and
            // fully refunded is taken back; subscriptions report their own end.
            if (refundPackPurchase($object) !== null) {
                break;
            }
            if (($object['refunded'] ?? false) && ($object['customer'] ?? null)) {
                $user = row('SELECT * FROM users WHERE stripe_customer = ?', [$object['customer']]);
                if ($user && !$user['sub_id']) {
                    run('UPDATE users SET lifetime = 0 WHERE id = ?', [$user['id']]);
                }
            }
            break;
    }
    send(['received' => true]);
}

/** A voucher turns the account it was made out to into one with a lifetime licence. */
function redeemVoucher(): never
{
    method('POST');
    $user = requireUser();
    $code = (string) (body()['code'] ?? '');
    if (tooMany('voucher:' . $user['id'], VOUCHER_TRIES)) {
        fail(429, 'Too many tries. Please try again in an hour.');
    }
    if ((int) $user['lifetime'] === 1) {
        fail(409, 'This account already has a lifetime licence.');
    }
    $voucher = row('SELECT * FROM vouchers WHERE hash = ?', [voucherKey($code)]);
    // One answer for an unknown code and for a code made out to another address.
    if (!$voucher || $voucher['email'] !== $user['email']) {
        fail(404, 'This code is not valid for ' . $user['email'] . '. A voucher only works with the address it was made out to.');
    }
    if ($voucher['redeemed_at']) {
        fail(410, 'This voucher was already used.');
    }
    run('UPDATE vouchers SET redeemed_at = ? WHERE hash = ?', [time(), $voucher['hash']]);
    run('UPDATE users SET lifetime = 1 WHERE id = ?', [$user['id']]);
    send(['user' => describeUser(row('SELECT * FROM users WHERE id = ?', [$user['id']]))]);
}

/** Ends what is running at Stripe before an account goes. */
function cancelBilling(array $user): void
{
    if ($user['sub_id'] && in_array($user['sub_status'], ['active', 'trialing', 'past_due', 'unpaid'], true)) {
        stripe('DELETE', 'subscriptions/' . $user['sub_id']);
    }
}

/** Spends a credit on the picture with this key (see pictureKey in src/lib/picture.js). */
function spendCredit(): never
{
    method('POST');
    $user = requireUser();
    $key = validPictureKey(body()['key'] ?? null) ?? fail(422, 'This is not a picture key.');
    $result = unlockPicture($user, $key);
    if ($result === 'empty') {
        fail(402, 'No pictures left to unlock.');
    }
    send(['result' => $result, 'user' => describeUser(row('SELECT * FROM users WHERE id = ?', [$user['id']]))]);
}

/**
 * The price of a product as Stripe has it, kept for an hour; an older one is used while Stripe
 * cannot be reached, none at all before the first answer.
 */
function priceOf(string $priceId): ?array
{
    $cached = row('SELECT * FROM stripe_prices WHERE id = ?', [$priceId]);
    if ($cached && $cached['fetched_at'] > time() - 3600) {
        return ['amount' => (int) $cached['amount'], 'currency' => $cached['currency']];
    }
    $answer = http('GET', STRIPE . 'prices/' . rawurlencode($priceId), [], ['Authorization: Bearer ' . (config('stripe')['secret_key'] ?? '')]);
    if ($answer['status'] === 200 && isset($answer['data']['unit_amount'])) {
        run('INSERT OR REPLACE INTO stripe_prices (id, amount, currency, fetched_at) VALUES (?, ?, ?, ?)', [$priceId, (int) $answer['data']['unit_amount'], (string) $answer['data']['currency'], time()]);
        return ['amount' => (int) $answer['data']['unit_amount'], 'currency' => (string) $answer['data']['currency']];
    }
    return $cached ? ['amount' => (int) $cached['amount'], 'currency' => $cached['currency']] : null;
}
