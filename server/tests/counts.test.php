<?php
// The counts from the first screen to a purchase: only known events, one number per day, admins only.

declare(strict_types=1);

require_once dirname(__DIR__) . '/auth.php';
require_once dirname(__DIR__) . '/admin.php';

function countOf(string $name): int
{
    return (int) (row('SELECT SUM(n) AS n FROM counts WHERE name = ?', [$name])['n'] ?? 0);
}

test('counts: the app reports known events, anything else is refused', function () {
    freshDatabase();
    adminRequest('POST', '', ['name' => 'visit']);
    same(200, answerOf(fn () => countEvent())[0]);
    same(200, answerOf(fn () => countEvent())[0]);
    same(2, countOf('visit'));
    same(1, (int) row('SELECT COUNT(*) AS n FROM counts')['n'], 'one line per day and event');
    foreach (['purchase_pack', 'signup', 'painter@example.org', ['visit'], null] as $name) {
        adminRequest('POST', '', ['name' => $name]);
        same(422, answerOf(fn () => countEvent())[0]);
    }
    same(1, (int) row('SELECT COUNT(*) AS n FROM counts')['n']);
});

test('counts: the server counts a new account, an unlocked picture and a purchase once', function () {
    freshDatabase();
    $user = userByEmail('painter@example.org');
    userByEmail('painter@example.org');
    same(1, countOf('signup'));

    unlockPicture($user, keyOf('photo'));
    unlockPicture($user, keyOf('photo'));
    unlockPicture($user, keyOf('another'));
    same(1, countOf('unlock'));

    answerOf(fn () => handleStripeEvent(event('evt_a', 'checkout.session.completed', packSession((int) $user['id']))));
    answerOf(fn () => handleStripeEvent(event('evt_b', 'checkout.session.completed', packSession((int) $user['id']))));
    same(1, countOf('purchase_pack'));
});

test('counts: only an admin sees them, the last 30 days in the order of the way', function () {
    [$session] = asSuperadmin();
    adminRequest('GET', newSession(idOf('painter@example.org')));
    same(403, answerOf(fn () => adminRoute('admin/counts'))[0]);

    run('INSERT INTO counts (day, name, n) VALUES (?, ?, ?)', [gmdate('Y-m-d', time() - 40 * 86400), 'visit', 7]);
    run('INSERT INTO counts (day, name, n) VALUES (?, ?, ?)', [gmdate('Y-m-d', time() - 3 * 86400), 'visit', 5]);
    adminRequest('GET', $session);
    [$status, $data] = answerOf(fn () => adminRoute('admin/counts'));
    same(200, $status);
    same(['name' => 'visit', 'n' => 5], $data['counts'][0]);
    same(2, array_column($data['counts'], 'n', 'name')['signup']);
});
