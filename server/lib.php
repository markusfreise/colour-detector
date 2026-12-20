<?php
/**
 * Accounts for Watercolourlove: shared helpers (configuration, database, sessions, HTTP).
 * No framework and no packages: PDO with SQLite, curl and openssl.
 */

declare(strict_types=1);

require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/ledger.php';
require_once __DIR__ . '/counts.php';

const SESSION_COOKIE = 'cd_session';
const STATE_COOKIE = 'cd_state';
const SESSION_DAYS = 60;
const MAGIC_MINUTES = 15;
// Voucher codes one account may try per hour.
const VOUCHER_TRIES = 10;
// Magic links per hour: for one address, and from one network address.
const MAGIC_PER_EMAIL = 5;
const MAGIC_PER_IP = 20;
// How long an admin stays signed in as somebody else.
const IMPERSONATION_MINUTES = 60;
const BANNED = 'This account is closed.';

function config(?string $key = null): mixed
{
    // The tests put a configuration of their own here.
    if (!isset($GLOBALS['accountConfig'])) {
        $file = __DIR__ . '/config.php';
        if (!is_file($file)) {
            fail(500, 'The account service is not configured.');
        }
        $GLOBALS['accountConfig'] = require $file;
    }
    $config = $GLOBALS['accountConfig'];
    return $key === null ? $config : ($config[$key] ?? null);
}

function db(): PDO
{
    if (isset($GLOBALS['accountDb'])) {
        return $GLOBALS['accountDb'];
    }
    $db = $GLOBALS['accountDb'] = new PDO('sqlite:' . config('database'), null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // A request that finds the database held by another one waits for it (seconds).
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $db->exec('PRAGMA journal_mode = WAL');
    $db->exec('PRAGMA foreign_keys = ON');
    // No profile: an account is an address, what it agreed to and what it paid for.
    $db->exec('CREATE TABLE IF NOT EXISTS users (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        email TEXT NOT NULL UNIQUE,
        created_at INTEGER NOT NULL,
        consent_version TEXT,
        consent_at INTEGER,
        stripe_customer TEXT,
        lifetime INTEGER NOT NULL DEFAULT 0,
        sub_id TEXT,
        sub_status TEXT,
        sub_until INTEGER
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS identities (
        provider TEXT NOT NULL,
        subject TEXT NOT NULL,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        PRIMARY KEY (provider, subject)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS sessions (
        hash TEXT PRIMARY KEY,
        user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
        expires_at INTEGER NOT NULL
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS magic_links (
        hash TEXT PRIMARY KEY,
        email TEXT NOT NULL,
        expires_at INTEGER NOT NULL
    )');
    // For the rate limit only: a keyed hash of who asked, never the address itself.
    $db->exec('CREATE TABLE IF NOT EXISTS attempts (who TEXT NOT NULL, at INTEGER NOT NULL)');
    // A voucher is a lifetime licence for one address. Only the hash of its code is kept.
    $db->exec('CREATE TABLE IF NOT EXISTS vouchers (
        hash TEXT PRIMARY KEY,
        email TEXT NOT NULL,
        created_at INTEGER NOT NULL,
        redeemed_at INTEGER
    )');
    // An invitation code is a lifetime licence for the first account that signs in with it:
    // 'pending' between asking for the link and opening it, 'used' after that.
    $db->exec('CREATE TABLE IF NOT EXISTS invitations (
        code TEXT NOT NULL,
        email TEXT NOT NULL,
        asked_at INTEGER NOT NULL,
        used_at INTEGER,
        PRIMARY KEY (code, email)
    )');
    $db->exec('CREATE TABLE IF NOT EXISTS stripe_events (id TEXT PRIMARY KEY, at INTEGER NOT NULL)');
    // Everything added since: migrations.php.
    migrate($db);
    return $db;
}

function run(string $sql, array $values = []): PDOStatement
{
    $statement = db()->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function row(string $sql, array $values = []): ?array
{
    $found = run($sql, $values)->fetch();
    return $found === false ? null : $found;
}

/** What send() and fail() throw under test, instead of answering and ending the script. */
final class Answer extends Exception
{
    public function __construct(public readonly array $data, public readonly int $status)
    {
        parent::__construct((string) ($data['error'] ?? 'answer'), $status);
    }
}

function send(array $data, int $status = 200): never
{
    if (defined('ACCOUNT_TESTS')) {
        throw new Answer($data, $status);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(int $status, string $message): never
{
    send(['error' => $message], $status);
}

function redirect(string $url): never
{
    if (defined('ACCOUNT_TESTS')) {
        throw new Answer(['location' => $url], 302);
    }
    header('Location: ' . $url, true, 302);
    header('Cache-Control: no-store');
    exit;
}

/** Back to the app with a result in the fragment, which is not sent to any server. */
function backToApp(string $fragment): never
{
    redirect(config('app_url') . '#' . $fragment);
}

function apiUrl(string $path = ''): string
{
    return config('app_url') . 'api/' . $path;
}

function secure(): bool
{
    return str_starts_with((string) config('app_url'), 'https://');
}

function cookiePath(): string
{
    return parse_url((string) config('app_url'), PHP_URL_PATH) ?: '/';
}

/** The JSON body of a request that changes something. Only the app itself may send one. */
function body(): array
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $app = parse_url((string) config('app_url'));
    $expected = ($app['scheme'] ?? '') . '://' . ($app['host'] ?? '') . (isset($app['port']) ? ':' . $app['port'] : '');
    if ($origin !== '' && $origin !== $expected) {
        fail(403, 'Request from another site.');
    }
    // A form on another site cannot send this content type without asking first.
    if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        fail(415, 'JSON expected.');
    }
    // The tests hand the body over in place of a request.
    $raw = defined('ACCOUNT_TESTS') && isset($GLOBALS['requestBody']) ? json_encode($GLOBALS['requestBody']) : file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}

function method(string $expected): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== $expected) {
        fail(405, $expected . ' only.');
    }
}

/** A voucher code as typed: letters and digits only, upper case. */
function voucherKey(string $code): string
{
    return hash('sha256', strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? ''));
}

function token(): string
{
    return bin2hex(random_bytes(32));
}

function base64url(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function base64urlDecode(string $text): string
{
    return (string) base64_decode(strtr($text, '-_', '+/'));
}

function sign(string $text): string
{
    return base64url(hash_hmac('sha256', $text, (string) config('secret'), true));
}

/** A request to another service. Returns the decoded JSON answer and the status. */
function http(string $method, string $url, array $fields = [], array $headers = []): array
{
    // The tests answer in place of the other service.
    if (defined('ACCOUNT_TESTS') && isset($GLOBALS['httpStub'])) {
        return ($GLOBALS['httpStub'])($method, $url, $fields);
    }
    $curl = curl_init();
    if ($method === 'GET' && $fields) {
        $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($fields);
    }
    curl_setopt_array($curl, [
        CURLOPT_URL => $url,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if ($method !== 'GET' && $fields) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $answer = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    $data = is_string($answer) ? json_decode($answer, true) : null;
    return ['status' => $status, 'data' => is_array($data) ? $data : []];
}

// --- Sessions ---------------------------------------------------------------------------------

/**
 * A new session for the account; returns the value only the visitor keeps. A banned account gets
 * none. $adminId: an admin who signs in as this account (admin.php), for a short time.
 */
function newSession(int $userId, ?int $adminId = null): string
{
    if (row("SELECT id FROM users WHERE id = ? AND status = 'banned'", [$userId])) {
        fail(403, BANNED);
    }
    $value = token();
    run('DELETE FROM sessions WHERE expires_at < ?', [time()]);
    run('INSERT INTO sessions (hash, user_id, expires_at, admin_id) VALUES (?, ?, ?, ?)', [
        hash('sha256', $value), $userId, time() + ($adminId === null ? SESSION_DAYS * 86400 : IMPERSONATION_MINUTES * 60), $adminId,
    ]);
    return $value;
}

/** A session in a cookie, for the browser. */
function startSession(int $userId, ?int $adminId = null): void
{
    setcookie(SESSION_COOKIE, newSession($userId, $adminId), [
        'expires' => time() + ($adminId === null ? SESSION_DAYS * 86400 : IMPERSONATION_MINUTES * 60),
        'path' => cookiePath(),
        'secure' => secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** The session the request carries: the browser's cookie, or the native app's bearer token. */
function sessionValue(): string
{
    $cookie = $_COOKIE[SESSION_COOKIE] ?? '';
    if ($cookie !== '') {
        return $cookie;
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return preg_match('/^Bearer ([0-9a-f]{64})$/', $header, $match) ? $match[1] : '';
}

function endSession(): void
{
    $value = sessionValue();
    if ($value !== '') {
        run('DELETE FROM sessions WHERE hash = ?', [hash('sha256', $value)]);
    }
    setcookie(SESSION_COOKIE, '', ['expires' => 1, 'path' => cookiePath(), 'secure' => secure(), 'httponly' => true, 'samesite' => 'Lax']);
}

function currentUser(): ?array
{
    $value = sessionValue();
    if ($value === '') {
        return null;
    }
    // acting_admin: the admin who signed in as this account, if one did.
    return row(
        "SELECT users.*, sessions.admin_id AS acting_admin FROM sessions JOIN users ON users.id = sessions.user_id
         WHERE sessions.hash = ? AND sessions.expires_at > ? AND users.status != 'banned'",
        [hash('sha256', $value), time()],
    );
}

function requireUser(): array
{
    return currentUser() ?? fail(401, 'Please sign in.');
}

/** The account that belongs to an address, created on first sight, unless the address was banned. */
function userByEmail(string $email): array
{
    $email = strtolower(trim($email));
    $user = row('SELECT * FROM users WHERE email = ?', [$email]);
    if (!$user) {
        if (row('SELECT hash FROM banned_emails WHERE hash = ?', [bannedKey($email)])) {
            fail(403, BANNED);
        }
        run('INSERT INTO users (email, created_at, picture_salt) VALUES (?, ?, ?)', [$email, time(), bin2hex(random_bytes(16))]);
        $user = row('SELECT * FROM users WHERE email = ?', [$email]);
        grantWelcomeCredits(db(), (int) $user['id']);
        addCount('signup');
    }
    return $user;
}

/** How a banned address is kept once its account is deleted: a keyed hash, never the address. */
function bannedKey(string $email): string
{
    return hash_hmac('sha256', 'banned:' . strtolower(trim($email)), (string) config('secret'));
}

/** Superadmins are named in config.php ('superadmins'); nobody can take that away on the admin page. */
function isSuperadmin(array $user): bool
{
    return in_array($user['email'], array_map(fn (string $e) => strtolower(trim($e)), config('superadmins') ?? []), true);
}

function isAdmin(array $user): bool
{
    return ($user['role'] ?? 'user') === 'admin' || isSuperadmin($user);
}

// --- What an account may use --------------------------------------------------------------------

function isPro(array $user): bool
{
    // Unlocked by hand on the admin page: everything, as with a licence.
    if ((int) $user['lifetime'] === 1 || ($user['status'] ?? '') === 'unlocked') {
        return true;
    }
    // A payment that is late keeps the plan until Stripe gives up and cancels it.
    return in_array($user['sub_status'], ['active', 'trialing', 'past_due'], true);
}

/** What the app is told about an account. There is nothing else to tell. */
function describeUser(array $user): array
{
    return [
        'email' => $user['email'],
        'pro' => isPro($user),
        'plan' => planOf($user),
        'until' => planOf($user) === 'lifetime' ? null : ($user['sub_until'] ? (int) $user['sub_until'] : null),
        'consent' => $user['consent_version'] === config('consent_version'),
        'billing' => $user['stripe_customer'] !== null,
        'admin' => isAdmin($user),
    ] + describeCredits($user);
}

function enabledProviders(): array
{
    $providers = ['magic'];
    foreach (['google', 'meta'] as $name) {
        $settings = config($name) ?? [];
        if (($settings['client_id'] ?? '') !== '' && ($settings['client_secret'] ?? '') !== '') {
            $providers[] = $name;
        }
    }
    if (appleKeyReady() && ((config('apple') ?? [])['client_id'] ?? '') !== '') {
        $providers[] = 'apple';
    }
    return $providers;
}

/** The ways the native app can sign in: Apple in the app itself, the others through the web flow. */
function appProviders(): array
{
    $providers = array_values(array_intersect(enabledProviders(), ['google', 'meta']));
    if (appleKeyReady() && ((config('apple') ?? [])['app_id'] ?? '') !== '') {
        array_unshift($providers, 'apple');
    }
    return $providers;
}

function appleKeyReady(): bool
{
    $apple = config('apple') ?? [];
    return ($apple['team_id'] ?? '') !== '' && ($apple['key_id'] ?? '') !== ''
        && ($apple['key_file'] ?? '') !== '' && is_file($apple['key_file']);
}

/** The products that can be bought: active in plans.json and with a Stripe price. */
function enabledProducts(): array
{
    if (((config('stripe') ?? [])['secret_key'] ?? '') === '') {
        return [];
    }
    $products = [];
    foreach (activeProducts() as $product) {
        if (priceIdOf($product['key']) !== '') {
            $products[] = array_intersect_key($product, array_flip(['key', 'type', 'interval', 'quantity'])) + ['price' => priceOf(priceIdOf($product['key']))];
        }
    }
    return $products;
}

/** Everything stored about an account: what the user downloads, and the admin page too. */
function accountData(array $user): array
{
    return [
        'email' => $user['email'],
        'created' => date('c', (int) $user['created_at']),
        'consent' => $user['consent_at'] ? ['version' => $user['consent_version'], 'given' => date('c', (int) $user['consent_at'])] : null,
        'signInWith' => array_column(run('SELECT provider FROM identities WHERE user_id = ?', [$user['id']])->fetchAll(), 'provider'),
        'licenceWithoutEnd' => (int) $user['lifetime'] === 1,
        'subscription' => $user['sub_id'] ? ['status' => $user['sub_status'], 'paidUntil' => $user['sub_until'] ? date('c', (int) $user['sub_until']) : null] : null,
        'stripeCustomer' => $user['stripe_customer'],
        'credits' => [
            'balance' => creditBalance((int) $user['id']),
            'ledger' => array_map(
                fn (array $l) => ['change' => (int) $l['delta'], 'kind' => $l['kind'], 'reason' => $l['reason'], 'at' => date('c', (int) $l['created_at'])],
                run('SELECT delta, kind, reason, created_at FROM credit_ledger WHERE user_id = ? ORDER BY id', [$user['id']])->fetchAll(),
            ),
            'unlockedPictures' => array_map(
                fn (array $u) => ['key' => $u['picture_key'], 'at' => date('c', (int) $u['created_at'])],
                run('SELECT picture_key, created_at FROM picture_unlocks WHERE user_id = ? ORDER BY created_at', [$user['id']])->fetchAll(),
            ),
            'packs' => array_map(
                fn (array $p) => ['product' => $p['product'], 'pictures' => (int) $p['quantity'], 'paid' => $p['amount'] / 100, 'currency' => $p['currency'], 'refunded' => $p['refunded_amount'] / 100, 'at' => date('c', (int) $p['created_at'])],
                run('SELECT * FROM purchases WHERE user_id = ? ORDER BY id', [$user['id']])->fetchAll(),
            ),
        ],
        'vouchers' => array_map(
            fn (array $v) => ['made' => date('c', (int) $v['created_at']), 'used' => $v['redeemed_at'] ? date('c', (int) $v['redeemed_at']) : null],
            run('SELECT created_at, redeemed_at FROM vouchers WHERE email = ?', [$user['email']])->fetchAll(),
        ),
        'role' => isSuperadmin($user) ? 'superadmin' : $user['role'],
        'status' => $user['status'],
    ];
}
