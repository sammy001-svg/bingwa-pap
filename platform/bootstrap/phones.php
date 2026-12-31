<?php

/*
 * Every selling phone asks "is there an order for me?" all day, and the answer is nearly always no. Starting the whole
 * site for each question would fill the server, so this file answers the easy ones with one look in the database.
 *
 * As soon as there is something to do, or anything is unusual, it stays silent and DeviceController answers as always.
 * The two must always say the same. PhoneTrafficTest compares them.
 */

/** Everything both of them need to know about the phone and its shop. Times are UTC, as Laravel saves them. */
function bingwa_phone_facts(PDO $db, string $token, int $now): ?array
{
    $ask = $db->prepare("select d.id, d.stopped_at, d.trouble, d.last_seen_at, d.ready_at, a.status, a.selling_on, a.tokens, a.unlimited_until, a.direct_at, u.is_active,
        (select value from settings where name = 'tokens_per_order') cost,
        exists(select 1 from mpesa_accounts m where m.agent_id = a.id) prompts,
        exists(select 1 from checkouts c where c.agent_id = a.id and c.status = 'pending' and c.created_at > ?) paying,
        exists(select 1 from orders o where o.agent_id = a.id and o.created_at > ?) fresh,
        exists(select 1 from orders o where o.agent_id = a.id and o.status = 'sending') sending,
        exists(select 1 from orders o where o.agent_id = a.id and o.status = 'queued' and (o.next_try_at is null or o.next_try_at <= ?)) waiting,
        (select min(o.next_try_at) from orders o where o.agent_id = a.id and o.status = 'queued' and o.next_try_at > ?) later
        from devices d join agents a on a.id = d.agent_id join users u on u.id = a.user_id
        where d.token_hash = ? and d.revoked_at is null");
    [$at, $lately] = [gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now - 600)];
    $ask->execute([$lately, $lately, $at, $at, hash('sha256', $token)]);
    $facts = $ask->fetch(PDO::FETCH_ASSOC) ?: null;
    $ask->closeCursor();

    return $facts;
}

/** How many seconds until this phone should ask again. $online is the number of phones that are on. */
function bingwa_phone_wait(array $facts, int $now, int $online): int
{
    // The phone hears of an M-Pesa message by itself, and asks at once. Only what the website hears first has to wait for the next question.
    // The more phones there are, the more they take turns, so that all of them together never flood the server.
    $wait = $facts['fresh'] || $facts['paying']
        ? min(20, max(5, intdiv($online, 200)))
        : min(90, max($facts['direct_at'] || $facts['prompts'] ? 15 : 30, intdiv($online, 50)));

    return $facts['later'] ? max(2, min($wait, strtotime($facts['later'].' UTC') - $now)) : $wait;
}

/** The answer to "is there an order for me?", or null when the site itself must look. */
function bingwa_phone_answer(?array $facts, int $now, int $online): ?array
{
    if (! $facts || ! $facts['is_active'] || $facts['sending']) {
        return null;
    }
    $selling = $facts['status'] === 'approved' && $facts['selling_on'];
    $plan = $facts['unlimited_until'] && strtotime($facts['unlimited_until'].' UTC') > $now;
    $paid = $plan || $facts['tokens'] >= max(1, (int) ($facts['cost'] ?? 1));
    if ($selling && $paid && $facts['waiting']) {
        return null;
    }

    return [
        'selling' => $selling,
        'notice' => $selling && ! $paid ? ($facts['tokens'] < 1 ? 'No' : 'Not enough').' tokens left. Orders are waiting. Buy tokens in the portal.' : null,
        'order' => null,
        'wait' => bingwa_phone_wait($facts, $now, $online),
        'app' => bingwa_phone_app(),
    ];
}

/** Notes that the phone is there. Once a minute is enough for everything that looks at these times. */
function bingwa_phone_seen(PDO $db, array $facts, int $now): void
{
    $old = gmdate('Y-m-d H:i:s', $now - 60);
    if ($facts['stopped_at'] || $facts['trouble'] || $facts['last_seen_at'] < $old || $facts['ready_at'] < $old) {
        $at = gmdate('Y-m-d H:i:s', $now);
        $db->prepare('update devices set last_seen_at = ?, ready_at = ?, stopped_at = null, trouble = null, updated_at = ? where id = ?')->execute([$at, $at, $at, $facts['id']]);
    }
}

/** The version of the app on this website, written by MAKE-REAL-APP. A phone with an older one tells its agent. */
function bingwa_phone_app(): int
{
    return (int) @file_get_contents(dirname(__DIR__).'/public/files/PapSeller.txt');
}

/** Counted by the cron job every minute. */
function bingwa_phones_online(): int
{
    return (int) @file_get_contents(dirname(__DIR__).'/storage/framework/phones.txt');
}

/** Called before the site starts. Returns when the site has to answer. */
function bingwa_phones(): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ! preg_match('~/api/device/(orders/next|state)$~D', (string) strtok($_SERVER['REQUEST_URI'] ?? '', '?'), $asked)) {
        return;
    }
    $root = dirname(__DIR__);
    $sent = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    $new = (string) @file_get_contents(__DIR__.'/version.txt');
    if ($new !== '' && $new !== @file_get_contents(__DIR__.'/cache/database.txt')) {
        // A new zip was extracted. The next visitor or the cron job finishes that; thousands of phones must not wait at the same door.
        header('Retry-After: 30');
        bingwa_phone_say(['message' => 'The site is being updated. Trying again soon.'], 503);
    }
    if (! preg_match('/^Bearer (\S{1,200})$/Di', trim($sent), $token) || ! is_file(__DIR__.'/cache/config.php') || is_file("$root/storage/framework/maintenance.php")) {
        return;
    }
    $all = (require __DIR__.'/cache/config.php')['database'];
    $use = $all['connections'][$all['default']] ?? [];
    if (! in_array($use['driver'] ?? '', ['mysql', 'mariadb'], true) || ! empty($use['url']) || ! empty($use['prefix'])) {
        return;
    }

    try {
        $where = empty($use['unix_socket']) ? "host={$use['host']};port={$use['port']}" : "unix_socket={$use['unix_socket']}";
        $db = new PDO("mysql:$where;dbname={$use['database']};charset=utf8mb4", $use['username'], $use['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true, PDO::ATTR_TIMEOUT => 5] + ($use['options'] ?? []));
    } catch (PDOException) {
        // The database is full or away, and the whole site would fail in the same way, only slower. The app keeps everything and asks again.
        header('Retry-After: 30');
        bingwa_phone_say(['message' => 'The site is very busy. Trying again soon.'], 503);
    }

    try {
        $now = time();
        $facts = bingwa_phone_facts($db, $token[1], $now);
        if ($asked[1] === 'state') {
            $state = json_decode((string) file_get_contents('php://input'), true)['state'] ?? null;
            // The same trouble as a minute ago. Anything new goes to the site.
            if ($facts && $facts['is_active'] && ! $facts['stopped_at'] && $facts['trouble'] && $facts['trouble'] === $state) {
                $db->prepare('update devices set last_seen_at = ? where id = ?')->execute([gmdate('Y-m-d H:i:s', $now), $facts['id']]);
                bingwa_phone_say(['ok' => true]);
            }

            return;
        }
        if ($answer = bingwa_phone_answer($facts, $now, bingwa_phones_online())) {
            bingwa_phone_seen($db, $facts, $now);
            bingwa_phone_say($answer);
        }
    } catch (PDOException) {
        // For example while the database is being changed. The site knows what to say.
    }
}

function bingwa_phone_say(array $answer, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-cache, private');
    header_remove('X-Powered-By');
    exit(json_encode($answer));
}
