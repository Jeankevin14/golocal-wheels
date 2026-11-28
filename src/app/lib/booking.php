<?php
/* Booking rules shared by the website (api.php), the admin panel and the shop panel.
   A bike row can have several identical bikes (qty). On every day of a booking,
   the bookings that still hold a bike (waiting, accepted, picked up) must stay below qty. */
defined('GLW') or exit;

/** Booking statuses that keep a bike busy on its dates. */
const HOLDING_STATUSES = ['new', 'confirmed', 'picked_up'];

/**
 * How many units of this bike are still free on EVERY day from $date for $days days.
 * $ignoreId: a booking to leave out (when checking a booking that already exists).
 */
function bike_free_units(PDO $db, int $bikeId, int $qty, string $date, int $days, int $ignoreId = 0): int {
    $start = new DateTimeImmutable($date);
    $end = $start->modify("+$days days");                       // first day the bike is back
    $ph = implode(',', array_fill(0, count(HOLDING_STATUSES), '?'));
    $q = $db->prepare("SELECT pickup_date, days FROM bookings
                       WHERE bike_id=? AND id<>? AND status IN ($ph)
                         AND pickup_date < ? AND DATE_ADD(pickup_date, INTERVAL days DAY) > ?");
    $q->execute([$bikeId, $ignoreId, ...HOLDING_STATUSES, $end->format('Y-m-d'), $start->format('Y-m-d')]);
    $busy = $q->fetchAll();
    $free = $qty;
    for ($d = $start; $d < $end; $d = $d->modify('+1 day')) {
        $used = 0;
        foreach ($busy as $b) {
            $from = new DateTimeImmutable($b['pickup_date']);
            if ($d >= $from && $d < $from->modify('+' . (int)$b['days'] . ' days')) $used++;
        }
        $free = min($free, $qty - $used);
    }
    return max(0, $free);
}

/** A readable one-time password for new shop logins (no 0/O or 1/l to confuse). */
function temp_password(): string {
    $chars = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < 10; $i++) $p .= $chars[random_int(0, strlen($chars) - 1)];
    return $p;
}
