<?php
/**
 * What happens on the way from the first screen to a purchase, as one number per day and event.
 * Nothing about who: no address, no account, no cookie, no time of day. So it says how many, never
 * which visitor, and works without the consent Google Analytics needs.
 */

declare(strict_types=1);

// What the app may report (src/stores/account.js, count), and what the server counts itself.
const COUNTED_BY_APP = ['visit', 'sample_opened', 'recipe_seen', 'signup_opened', 'own_photo'];
const COUNTED_BY_SERVER = ['signup', 'unlock', 'purchase_pack', 'purchase_plan'];
const COUNT_DAYS = 30;
const COUNT_KEEP_DAYS = 730;

function addCount(string $name): void
{
    run('INSERT INTO counts (day, name, n) VALUES (?, ?, 1) ON CONFLICT (day, name) DO UPDATE SET n = n + 1', [gmdate('Y-m-d'), $name]);
}

/** One event reported by the app. */
function countEvent(): never
{
    method('POST');
    $name = body()['name'] ?? '';
    if (!in_array($name, COUNTED_BY_APP, true)) {
        fail(422, 'Unknown event.');
    }
    addCount($name);
    send(['ok' => true]);
}

/** For the admin page: the sum of every event over the last days, in the order of the way. */
function sendCounts(): never
{
    method('GET');
    run('DELETE FROM counts WHERE day < ?', [gmdate('Y-m-d', time() - COUNT_KEEP_DAYS * 86400)]);
    $since = gmdate('Y-m-d', time() - (COUNT_DAYS - 1) * 86400);
    $sums = array_column(run('SELECT name, SUM(n) AS n FROM counts WHERE day >= ? GROUP BY name', [$since])->fetchAll(), 'n', 'name');
    $order = ['visit', 'sample_opened', 'recipe_seen', 'signup_opened', 'signup', 'own_photo', 'unlock', 'purchase_pack', 'purchase_plan'];
    send(['days' => COUNT_DAYS, 'counts' => array_map(fn (string $name) => ['name' => $name, 'n' => (int) ($sums[$name] ?? 0)], $order)]);
}
