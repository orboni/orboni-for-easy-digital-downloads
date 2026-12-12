<?php

use EDD\Orders\Order;

defined('ABSPATH') || exit;

/**
 * An Orboni checkout session, read back, onto its Easy Digital Downloads
 * order. The one place an order changes for a payment: the webhook, the
 * buyer's return and the scheduled check all come here with the session as
 * Orboni shows it now, so the order follows the payment whatever arrives
 * first, twice or out of order.
 *
 * - complete + paid → Completed (the receipt is emailed, the files unlock);
 * - on its way (processing) → Processing;
 * - short of the amount (partially_paid) or held for the merchant's review
 *   (held) → On Hold, with what happened;
 * - money on its way, held or part paid that Orboni then shows gone (the
 *   page unpaid again) → let go as a page that runs out unpaid is: Pending
 *   again while the order's page can be paid, Abandoned once it has run
 *   out; a note and one email to the site's admin;
 * - expired with nothing paid → Abandoned, if it is still the order's own
 *   session, it ran out by itself (not closed by its back link) and the order
 *   still waits for it; the buyer can take it up again, and a payment that
 *   arrives late still completes it. Not while a coin chosen on it, or on
 *   another of its pages, may still bring the payment ({@see holds()});
 * - Failed, Abandoned, trashed or deleted for good otherwise (an admin, Easy
 *   Digital Downloads' own clean-up, another plugin) → its pages that can
 *   still be paid, with no money on its way, are closed at Orboni ({@see
 *   close_pages()}); a page with a coin chosen on it, when the store did not
 *   do it, an hour after its end ({@see close_spared()});
 * - paid (by one of its pages, another gateway or by hand) → its other pages
 *   that nobody may be paying are closed at Orboni, apart from the request
 *   that paid it ({@see close_later()}); money on another page of it, or of
 *   an order refunded, revoked or in the trash, is noted, with one email
 *   when something is to be done ({@see money_elsewhere()});
 * - a paid order set back by a stale order screen or another change → a
 *   note and one email ({@see set_back()}); Easy Digital Downloads' weekly
 *   clean-up never abandons it ({@see keep_paid()});
 * - a completed order is taken back to On Hold only when Orboni says money
 *   that paid it left the chain: the webhook says it (`payment_reversed`),
 *   and so does the session (`review_reason`), in case that was lost. Paid
 *   in full again → Completed again. Nothing else downgrades it.
 *
 * Easy Digital Downloads completes an order in steps, does not say when the
 * database refuses one, and another plugin can stop it in the middle.
 * {@see META_STEP} keeps how far the order got, so a later call does what is
 * left and reads it back from the database, and an order that got there is
 * left to the store's admins.
 */
class Orboni_EDD_Order_Sync
{
    /**
     * An order whose current page ran out unpaid while a page with a coin
     * chosen on it may still bring its payment ({@see holds()}): that current
     * page, judged again by the next read, and each page that held it, with
     * its end as last known: ["page" => id, "by" => [id => end]].
     */
    public const META_HELD = '_orboni_held';

    /** What was last applied, by page: "status:payment_status". The same state twice adds no second note. */
    public const META_STATE = '_orboni_state';

    public const META_EXPIRES = '_orboni_expires_at';

    /** The session that paid the order. Orders paid before 1.0.2 have it only as their transaction. */
    public const META_PAID_BY = '_orboni_paid_by';

    /** How far its payment got: PAYING, PAID, REVERSING or REVERSED_STEP. */
    public const META_STEP = '_orboni_step';

    /** Easy Digital Downloads' purchase actions, which run once, ever: BEGUN, then DONE. */
    public const META_ACTIONS = '_orboni_actions';

    /** The webhook events already taken, so a retry or a replay adds nothing twice. */
    public const META_EVENTS = '_orboni_events';

    /** What the site's admin was emailed about, by reason: each reason once. */
    public const META_ALERTED = '_orboni_alerted';

    /**
     * Pages to close that a webhook's request kept, or a request that could
     * not have the order's lock: a row each, with a token of its own, closed
     * by the action queued for them or the next read-back.
     */
    public const META_CLOSE = '_orboni_close';

    /** The pages a webhook's request kept to close, closed apart from it (an Action Scheduler action, or a WP-Cron event): its answer never waits on Orboni. */
    public const CLOSE_HOOK = 'orboni_edd_close_kept';

    /** Seconds after a webhook's request kept its closes before they run: that request holds the order's lock until it ends. */
    private const CLOSE_DELAY = 60;

    /** The pages the back link left open for the coin chosen on them, said once each. */
    public const META_SPARED = '_orboni_spared';

    /** Seconds after its end that a page with a coin chosen is spared from an order given up by anyone but the store: a transfer sent from an exchange may take that long to be seen. */
    private const COIN_SECONDS = 3600;

    /** The pages an order given up by anyone but the store left open for the coin chosen on them, by page, with their end: a read-back closes each an hour after it ({@see close_spared()}). */
    public const META_CANCEL_SPARED = '_orboni_cancel_spared';

    /** What the order's screen posts as the status it was opened with: Easy Digital Downloads' own posts only the status chosen ({@see shown_status_field()}). */
    public const SHOWN_STATUS = 'orboni_shown_status';

    /** The statuses an order given up by anyone but the store may keep a page open in, for the coin chosen on it. */
    private const SPARING = ['failed', 'abandoned'];

    public const EVENTS_KEPT = 30;

    public const REVERSED = 'checkout.session.payment_reversed';

    public const EXTRA = 'checkout.session.extra_received';

    private const PAYING = 'paying';

    private const PAID = 'paid';

    private const REVERSING = 'reversing';

    private const REVERSED_STEP = 'reversed';

    private const BEGUN = 'begun';

    private const DONE = 'done';

    /** The scheduled read-back: Action Scheduler where Easy Digital Downloads ships it, WP-Cron otherwise. */
    public const CHECK_HOOK = 'orboni_edd_check_order';

    private const CHECK_GROUP = 'orboni';

    /**
     * Minutes after the session is made, then after it expires, that it is
     * read back. Orboni completes a payment that arrives up to a day after
     * its page expired (`late_watch_hours`, 24).
     */
    private const CHECK_AFTER_CREATED = [10];

    private const CHECK_AFTER_EXPIRY = [2, 30, 65, 180, 480, 1440, 1500];

    /** Hours after a page expired that Orboni may still complete a payment on it. */
    public const LATE_HOURS = 25;

    /** Minutes after it is paid or taken back: its money may leave the chain, or come back. */
    private const CHECK_AFTER_PAID = [60, 360, 720, 1440, 2160, 2880];

    /** Minutes, at least, to the next read-back when one could not be done, and the days after the page's end they go on for. */
    private const CHECK_AGAIN = 15;

    private const CHECK_AGAIN_DAYS = 3;

    /**
     * A payment on its way or held for review is read back, further apart
     * the longer ago its page ended (at most this many minutes), for as long
     * as Orboni watches a transfer on its way (`pending_watch_days`).
     */
    private const WATCH_LONGEST = 720;

    private const WATCH_DAYS = 14;

    /** The order statuses that end it unpaid: its pages are closed then. */
    private const GIVEN_UP = ['failed', 'abandoned', 'trash'];

    /** The order's newest pages that are read: a buyer may have paid an older one. */
    public const PAGES_READ = 10;

    /** Orboni's network keys as people write them; a network added later reads as its key. */
    private const CHAIN_NAMES = [
        'tron' => 'TRON', 'ethereum' => 'Ethereum', 'bsc' => 'BNB Chain', 'solana' => 'Solana', 'ton' => 'TON',
        'polygon' => 'Polygon', 'base' => 'Base', 'arbitrum' => 'Arbitrum', 'optimism' => 'Optimism',
        'avalanche' => 'Avalanche', 'bitcoin' => 'Bitcoin', 'litecoin' => 'Litecoin', 'dogecoin' => 'Dogecoin',
        'bitcoincash' => 'Bitcoin Cash', 'xrp' => 'XRP Ledger', 'stellar' => 'Stellar',
    ];

    /** @var int the order this plugin is abandoning because its page ran out with nothing paid */
    private static $running_out = 0;

    /** @var array<int, true> the orders whose pages this request has closed already */
    private static $closing = [];

    /**
     * @var array<int, array{kind: string, only: list<string>}> the pages to close once the request ends, by order: `paid`
     *                                                          (all but the one that paid it) or `replaced` (those listed)
     */
    private static $later = [];

    /** @var array<int, string> the orders whose pages were kept in this request, to be closed apart from it, with the kind kept last */
    private static $queued = [];

    /** @var bool whether this request is a webhook's, which Orboni waits for: nothing here asks Orboni anything more */
    private static $answering = false;

    /** @var bool whether an action of Action Scheduler's is running in this request ({@see by_store()}) */
    private static $in_queue = false;

    private static $hooked = false;

    /** @var array<string, array<string, mixed>|false> the pages read in this request (false: Orboni has no such page) */
    private static $seen = [];

    /** @var bool whether this request is a scheduled read-back, which reads every page of the order */
    private static $checking = false;

    public static function register()
    {
        add_action(self::CHECK_HOOK, [self::class, 'check']);
        add_action(self::CLOSE_HOOK, [self::class, 'close_queued']);
        // However it got there: an admin, Easy Digital Downloads' weekly clean-up, the trash, another plugin.
        add_action('edd_transition_order_status', [self::class, 'given_up'], 10, 3);
        // A paid order set back, as an order screen opened before the payment and saved after it does.
        add_action('edd_transition_order_status', [self::class, 'set_back'], 10, 3);
        // Paid, through one of its pages, another gateway or by hand: its other pages are closed once the request ends.
        add_action('edd_transition_order_status', [self::class, 'completed'], 10, 3);
        // Out of Failed or Abandoned: the pages kept open for their coin are no longer its to close.
        add_action('edd_transition_order_status', [self::class, 'taken_up'], 10, 3);
        // Easy Digital Downloads' weekly clean-up of week-old pending orders (3.1 and 3.7 alike).
        add_filter('edd_should_update_payment_status', [self::class, 'keep_paid'], 10, 3);
        // The order's screen: the status it was opened with, which Easy Digital Downloads' own form does not post.
        add_action('edd_view_order_details_form_bottom', [self::class, 'shown_status_field']);
        // An action of Action Scheduler's running (its runner may carry an admin's cookies): {@see by_store()}.
        add_action('action_scheduler_begin_execute', [self::class, 'in_queue']);
        add_action('action_scheduler_after_execute', [self::class, 'out_of_queue']);
        add_action('action_scheduler_failed_execution', [self::class, 'out_of_queue']);
        // Deleted for good (from the trash, or with its customer), while its meta is still there.
        add_action('edd_pre_destroy_order', [self::class, 'destroying']);
        add_action('edd_complete_download_purchase', [self::class, 'item_begins'], PHP_INT_MIN, 2);
        add_action('edd_complete_purchase', [self::class, 'actions_begin'], PHP_INT_MIN);
        add_action('edd_complete_purchase', [self::class, 'actions_end'], PHP_INT_MAX);
    }

    public static function item_begins($download_id, $order_id)
    {
        self::actions_begin($order_id);
    }

    /** Easy Digital Downloads' purchase actions begin, for an order this class is completing. */
    public static function actions_begin($order_id)
    {
        if ((string) edd_get_order_meta((int) $order_id, self::META_STEP, true) === self::PAYING
            && (string) edd_get_order_meta((int) $order_id, self::META_ACTIONS, true) === '') {
            edd_update_order_meta((int) $order_id, self::META_ACTIONS, self::BEGUN);
        }
    }

    public static function actions_end($order_id)
    {
        if ((string) edd_get_order_meta((int) $order_id, self::META_ACTIONS, true) === self::BEGUN) {
            edd_update_order_meta((int) $order_id, self::META_ACTIONS, self::DONE);
        }
    }

    /**
     * The order and its meta as the database has them, past what this
     * request read before: another may have changed them since.
     *
     * @return Order|null
     *
     * @throws RuntimeException when they could not be read
     */
    private static function fresh($order_id)
    {
        global $wpdb;

        // Easy Digital Downloads puts its prefix before the group its class names.
        wp_cache_delete($order_id, 'edd-orders');
        wp_cache_delete($order_id, 'edd_order_meta');
        $order = edd_get_order($order_id);
        if ($order) {
            edd_get_order_meta($order_id);
        }
        if ((string) $wpdb->last_error !== '') {
            throw new RuntimeException('The order could not be read.');
        }

        return $order ? $order : null;
    }

    /** @return list<string> every session made for the order, the oldest first */
    public static function sessions($order_id)
    {
        $known = edd_get_order_meta((int) $order_id, Orboni_EDD_Gateway::META_SESSIONS, true);

        return is_array($known) ? array_values(array_filter($known, 'is_string')) : [];
    }

    /** Whether the session is saved with the order, read from the database. */
    public static function knows($order_id, $session_id)
    {
        wp_cache_delete((int) $order_id, 'edd_order_meta');

        return in_array($session_id, self::sessions($order_id), true);
    }

    /**
     * One of the order's sessions read back and applied, with the order to
     * itself: the webhook, the buyer's return and a check can land in the
     * same second, and a session or an order read before the lock could be
     * older than what another request has applied. A step that fails is
     * logged, and a later call goes on from it; the event is taken only
     * after them all.
     *
     * @return array{0: string, 1: array<string, mixed>|null} `applied`,
     *                                                        `duplicate` (an event already taken), `none` (no such order) or `gone`
     *                                                        (Orboni has no such session for this key); or, to be tried again,
     *                                                        `busy`, `unavailable` (Orboni did not answer) or `failed`. Then the
     *                                                        session, when it was read.
     */
    public static function sync($order_id, $session_id, $event = '', $event_id = '')
    {
        $order_id = (int) $order_id;
        $lock = 'orboni_edd_lock_'.$order_id;
        if (! Orboni_EDD_Lock::take($lock)) {
            self::check_again($order_id);

            return ['busy', null];
        }

        $session = null;
        try {
            $order = self::fresh($order_id);
            if (! $order) {
                return ['none', null];
            }

            $taken = edd_get_order_meta($order_id, self::META_EVENTS, true);
            $taken = is_array($taken) ? $taken : [];
            if ($event_id !== '' && in_array($event_id, $taken, true)) {
                return ['duplicate', null];
            }

            $read = (new Orboni_EDD_Api(Orboni_EDD_Gateway::secret_key()))->get_session($session_id);
            if (! is_wp_error($read)) {
                self::$seen[(string) $session_id] = $read;
            } elseif (Orboni_EDD_Api::not_found($read)) {
                self::$seen[(string) $session_id] = false;
            } else {
                // Not read now: an earlier read in this process says nothing of it any more ({@see holds()}).
                unset(self::$seen[(string) $session_id]);
            }
            if (is_wp_error($read) && Orboni_EDD_Api::not_found($read)) {
                // Not this key's (test and live switched, a site moved): asking again finds no more.
                Orboni_EDD_Log::error(sprintf('Order %d: Orboni has no session %s for this key.', $order_id, $session_id));

                return ['gone', null];
            }
            if (is_wp_error($read)) {
                Orboni_EDD_Log::error(sprintf('Order %d: could not read session %s: %s', $order_id, $session_id, $read->get_error_message()));
                self::check_again($order_id);

                return ['unavailable', null];
            }
            $session = $read;

            self::apply($order, $session, $event);
            self::keep_watching($order_id, $session);

            if ($event_id !== '') {
                $taken[] = $event_id;
                edd_update_order_meta($order_id, self::META_EVENTS, array_slice($taken, -self::EVENTS_KEPT));
            }

            return ['applied', $session];
        } catch (Throwable $e) {
            Orboni_EDD_Log::error(sprintf('Order %d, session %s: %s Tried again later.', $order_id, $session_id, $e->getMessage()));
            self::check_again($order_id);

            return ['failed', $session];
        } finally {
            Orboni_EDD_Lock::release($lock);
        }
    }

    /**
     * The buyer is back: the order's pages, the newest first, as far as the
     * one with money on it. One Orboni has not (`gone`) is passed over; one
     * that could not be read now stops it.
     *
     * @return bool whether one has
     */
    public static function returned($order_id)
    {
        foreach (array_reverse(array_slice(self::sessions($order_id), -self::PAGES_READ)) as $id) {
            [$result, $session] = self::sync($order_id, $id);
            if ($session !== null && self::has_money($session)) {
                return true;
            }
            if (in_array($result, ['busy', 'unavailable', 'failed'], true)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Money arrived, or is on its way, on this session.
     *
     * @param  array<string, mixed>  $session
     */
    public static function has_money(array $session)
    {
        return in_array((string) ($session['payment_status'] ?? ''), ['processing', 'partially_paid', 'held', 'paid'], true);
    }

    /**
     * Read-backs for a new session: the order is right even when no webhook
     * is set up and the buyer never comes back.
     */
    public static function schedule($order_id, $expires_at)
    {
        $times = [];
        foreach (self::CHECK_AFTER_CREATED as $minutes) {
            $times[] = time() + $minutes * MINUTE_IN_SECONDS;
        }
        foreach (self::CHECK_AFTER_EXPIRY as $minutes) {
            $times[] = (int) $expires_at + $minutes * MINUTE_IN_SECONDS;
        }
        self::schedule_at((int) $order_id, $times);
    }

    /** @param  list<int>  $times */
    private static function schedule_at($order_id, array $times)
    {
        try {
            if (function_exists('as_schedule_single_action')) {
                $args = ['order_id' => $order_id];
                as_unschedule_all_actions(self::CHECK_HOOK, $args, self::CHECK_GROUP);
                foreach (array_unique($times) as $time) {
                    as_schedule_single_action($time, self::CHECK_HOOK, $args, self::CHECK_GROUP);
                }

                return;
            }

            wp_clear_scheduled_hook(self::CHECK_HOOK, [$order_id]);
            foreach (array_unique($times) as $time) {
                wp_schedule_single_event($time, self::CHECK_HOOK, [$order_id]);
            }
        } catch (Throwable $e) {
            // Action Scheduler throws when it cannot save one.
            Orboni_EDD_Log::error(sprintf('Order %d: its checks could not be scheduled: %s', $order_id, $e->getMessage()));
        }
    }

    /** Seconds to the next read-back: a quarter of the time since the page ended, from CHECK_AGAIN minutes, at most `$longest`. */
    private static function back_off($since, $longest)
    {
        return (int) min(max(self::CHECK_AGAIN * MINUTE_IN_SECONDS, $since / 4), $longest);
    }

    /**
     * A read-back at `$at`, unless one comes sooner.
     *
     * @throws Throwable when Action Scheduler cannot save it
     */
    private static function add_check($order_id, $at)
    {
        $at = (int) $at;
        if (function_exists('as_schedule_single_action')) {
            $args = ['order_id' => (int) $order_id];
            // Not as_next_scheduled_action(): it answers for the check that is running now.
            $sooner = as_get_scheduled_actions([
                'hook' => self::CHECK_HOOK, 'args' => $args, 'group' => self::CHECK_GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING,
                'date' => $at, 'date_compare' => '<=', 'per_page' => 1,
            ], 'ids');
            if (! $sooner) {
                as_schedule_single_action($at, self::CHECK_HOOK, $args, self::CHECK_GROUP);
            }

            return;
        }

        $next = wp_next_scheduled(self::CHECK_HOOK, [(int) $order_id]);
        if ($next === false || $next > $at) {
            wp_schedule_single_event($at, self::CHECK_HOOK, [(int) $order_id]);
        }
    }

    /**
     * Another read-back soon, after one that could not be done; further
     * apart the longer ago the newest page ended. For three days after it,
     * or, for a payment watched ({@see on_watch()}), for as long as it is
     * watched: a read that fails then is the only one left.
     */
    private static function check_again($order_id)
    {
        try {
            $past = time() - (int) edd_get_order_meta($order_id, self::META_EXPIRES, true);
            if (self::on_watch($order_id)) {
                self::watch($order_id, $past);
            } elseif ($past < self::CHECK_AGAIN_DAYS * DAY_IN_SECONDS) {
                self::add_check($order_id, time() + self::back_off($past, DAY_IN_SECONDS));
            }
        } catch (Throwable $e) {
            Orboni_EDD_Log::error(sprintf('Order %d: another check could not be scheduled: %s', $order_id, $e->getMessage()));
        }
    }

    /**
     * A payment on its way, held for review, or part paid on a page still
     * open, for an order that still waits: read back again, further apart
     * the longer ago its page ended, for 14 days, so the order follows it
     * once it is final even when no webhook comes.
     *
     * @param  array<string, mixed>  $session  as just applied
     */
    private static function keep_watching($order_id, array $session)
    {
        if (! self::watched((string) ($session['status'] ?? ''), (string) ($session['payment_status'] ?? ''))) {
            return;
        }
        try {
            $order = self::fresh($order_id);
            if (! $order || ! self::belongs($order_id, $session) || ! self::waits($order)) {
                return;
            }
            self::watch($order_id, time() - (int) ($session['expires_at'] ?? 0));
        } catch (Throwable $e) {
            Orboni_EDD_Log::error(sprintf('Order %d: the next check of session %s could not be scheduled: %s', $order_id, (string) ($session['id'] ?? ''), $e->getMessage()));
        }
    }

    /** A page in that state is watched: money on its way, held, or part paid while it is open. */
    private static function watched($status, $payment)
    {
        return in_array($payment, ['processing', 'held'], true) || ($payment === 'partially_paid' && $status === 'open');
    }

    /**
     * It still waits for a payment of its pages: none paid it, and it is in
     * a status a payment completes.
     *
     * @param  Order  $order
     *
     * @throws RuntimeException when its transaction could not be read
     */
    private static function waits($order)
    {
        return self::paid_by((int) $order->id) === ''
            && in_array($order->status, array_merge(edd_recoverable_order_statuses(), ['processing', 'on_hold']), true);
    }

    /** One of the order's pages, as last applied, is watched, and the order still waits for it. */
    private static function on_watch($order_id)
    {
        foreach (self::states($order_id) as $state) {
            [$status, $payment] = explode(':', (string) $state) + ['', ''];
            if (self::watched($status, $payment)) {
                try {
                    $order = self::fresh($order_id);

                    return $order !== null && self::waits($order);
                } catch (Throwable $e) {
                    // Not read now: as it was last seen.
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The next read-back of a watched payment, `$since` seconds after its
     * page ended (the newest page, after a read that failed): until
     * WATCH_DAYS after it.
     *
     * @throws Throwable when Action Scheduler cannot save it
     */
    private static function watch($order_id, $since)
    {
        if ($since < self::WATCH_DAYS * DAY_IN_SECONDS) {
            self::add_check($order_id, time() + self::back_off($since, self::WATCH_LONGEST * MINUTE_IN_SECONDS));
        }
    }

    /**
     * An order that became Failed or Abandoned, or went to the trash: its
     * pages are closed ({@see close_pages()}). Easy Digital Downloads has no
     * Cancelled, so these are its statuses for an order that will not be
     * paid, whoever sets them. Not when this plugin abandons it because its
     * page ran out with nothing paid: Orboni then completes a payment that
     * arrives late, and the order follows it.
     *
     * Failed or Abandoned by anyone but the store ({@see by_store()}: Easy
     * Digital Downloads' weekly clean-up, a discount refused in the buyer's
     * own Purchase, another plugin's scheduled work) leaves a page with a
     * coin chosen on it open for a while ({@see coin_waits()}). The trash is
     * the store's own.
     */
    public static function given_up($old_status, $new_status, $order_id)
    {
        $order_id = (int) $order_id;
        if (! in_array((string) $new_status, self::GIVEN_UP, true) || (string) $old_status === (string) $new_status || $order_id === self::$running_out) {
            return;
        }
        self::close_pages($order_id, (string) $new_status, true, (string) $new_status === 'trash' || self::by_store());
    }

    /**
     * Out of Failed or Abandoned (paid on such a page, or taken up again):
     * the pages left open then for their coin are no longer its to close
     * ({@see close_spared()}). Given up again later, the order keeps a page
     * for a late payment as any such order does.
     */
    public static function taken_up($old_status, $new_status, $order_id)
    {
        if (! in_array((string) $old_status, self::SPARING, true) || in_array((string) $new_status, self::SPARING, true)) {
            return;
        }
        try {
            wp_cache_delete((int) $order_id, 'edd_order_meta');
            if (edd_get_order_meta((int) $order_id, self::META_CANCEL_SPARED, true)) {
                edd_delete_order_meta((int) $order_id, self::META_CANCEL_SPARED);
            }
        } catch (Throwable $e) {
            // A listener of Easy Digital Downloads': the change itself goes on, and close_spared() checks the status again.
            Orboni_EDD_Log::error(sprintf('Order %d: the pages kept open for their coin could not be let go: %s', (int) $order_id, $e->getMessage()));
        }
    }

    /**
     * Easy Digital Downloads' weekly clean-up abandons every pending order a
     * week old: never one this plugin paid, or is recording or taking back
     * the payment of, which a stale order screen or a change by hand may
     * have set back to Pending ({@see set_back()} says so). Abandoned, it
     * would read as an order the buyer gave up, and its other pages would
     * be closed as such an order's are.
     *
     * @param  bool  $change
     * @param  int  $order_id
     * @param  string  $new_status
     * @return bool
     */
    public static function keep_paid($change, $order_id, $new_status)
    {
        if (! $change || (string) $new_status !== 'abandoned' || ! doing_action('edd_weekly_scheduled_events')) {
            return $change;
        }
        wp_cache_delete((int) $order_id, 'edd_order_meta');
        if (self::unfinished((int) $order_id) || (string) edd_get_order_meta((int) $order_id, self::META_STEP, true) === self::PAID) {
            Orboni_EDD_Log::info(sprintf('Order %d: paid with crypto, so Easy Digital Downloads\' weekly clean-up does not abandon it.', (int) $order_id));

            return false;
        }

        return $change;
    }

    /**
     * Inside the order's screen, the status it shows as it is drawn: Easy
     * Digital Downloads' form posts only the status chosen, so its save could
     * not tell a screen opened before a payment from a change made on
     * purpose ({@see set_back()}). Only on an order with Orboni pages.
     *
     * @param  int  $order_id
     */
    public static function shown_status_field($order_id)
    {
        $order = edd_get_order((int) $order_id);
        if ($order && self::sessions((int) $order_id) !== []) {
            echo '<input type="hidden" name="'.esc_attr(self::SHOWN_STATUS).'" value="'.esc_attr((string) $order->status).'"/>';
        }
    }

    /** The status the order's screen was opened with, as it posts it ({@see shown_status_field()}); an empty string when it posts none. */
    private static function shown_status()
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- read inside the order screen's own save, which checked its nonce first.
        return isset($_POST[self::SHOWN_STATUS]) && is_string($_POST[self::SHOWN_STATUS]) ? sanitize_key(wp_unslash($_POST[self::SHOWN_STATUS])) : '';
    }

    /** An action of Action Scheduler's begins: {@see by_store()}. */
    public static function in_queue()
    {
        self::$in_queue = true;
    }

    /** An action of Action Scheduler's ended, or failed. */
    public static function out_of_queue()
    {
        self::$in_queue = false;
    }

    /**
     * A change the store made itself: by someone who may edit orders, on a
     * request of their own. Never WP-Cron's or Action Scheduler's work (Easy
     * Digital Downloads' weekly clean-up, another plugin's): their runner may
     * carry the cookies of whoever's visit started it, an admin's too.
     */
    private static function by_store()
    {
        return current_user_can('edit_shop_payments') && ! wp_doing_cron() && ! self::$in_queue;
    }

    /**
     * An order this plugin paid, moved by someone else to a status that is
     * not paid. The order's screen posts the status it was opened with
     * ({@see shown_status_field()}): one opened before the payment and saved
     * after it sets back the status it showed, and only that save is said to
     * be a stale one, asking to set it back; a save of a screen opened after
     * the payment, or one that posts no such status, is said to be a change
     * on its screen; any other change (another plugin, an update on purpose)
     * is said to be one. Nothing is changed back: a note says so, and the
     * site's admin gets one email. Not Refunded, Revoked or the trash, which
     * nobody sets by mistake, and not this plugin's own change after money
     * left the chain, made while its step says so.
     */
    public static function set_back($old_status, $new_status, $order_id)
    {
        $order_id = (int) $order_id;
        $new_status = (string) $new_status;
        if (! in_array((string) $old_status, ['complete', 'publish'], true) || $new_status === 'trash' || Orboni_EDD_Gateway::is_paid_status($new_status)) {
            return;
        }
        try {
            wp_cache_delete($order_id, 'edd_order_meta');
            $paid_by = (string) edd_get_order_meta($order_id, self::META_PAID_BY, true);
            if ($paid_by === '' || (string) edd_get_order_meta($order_id, self::META_STEP, true) !== self::PAID) {
                return;
            }
            // Easy Digital Downloads' order screen, saved (3.1 and 3.7 alike). It posts the status chosen, and the plugin's
            // field the status it was opened with: another than the order had means it was opened before the payment.
            $screen = doing_action('edd_update_payment_details');
            $shown = $screen ? str_replace('publish', 'complete', self::shown_status()) : '';
            if ($shown !== '' && $shown !== str_replace('publish', 'complete', (string) $old_status)) {
                $kind = 'set_back';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending", 3: the status its screen showed, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by its screen, which was opened while the order was %3$s, before the payment, and saved after it. If that was not meant, set it back to Completed.', 'orboni-for-easy-digital-downloads'),
                    $paid_by,
                    edd_get_payment_status_label($new_status),
                    edd_get_payment_status_label($shown)
                );
            } elseif ($screen) {
                $kind = 'set_on_screen';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "On Hold" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s on its screen.', 'orboni-for-easy-digital-downloads'),
                    $paid_by,
                    edd_get_payment_status_label($new_status)
                );
            } else {
                $kind = 'set_elsewhere';
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Pending" */
                    __('This order was paid with crypto (Orboni payment page %1$s), and its status has just been changed to %2$s by another change than its screen (another plugin, or a change made on purpose). Check that it should not be Completed.', 'orboni-for-easy-digital-downloads'),
                    $paid_by,
                    edd_get_payment_status_label($new_status)
                );
            }
            edd_insert_payment_note($order_id, $text);
            // Each kind its own email: a change on its screen said first never keeps a stale save's from being sent.
            self::alert($order_id, $kind.':'.$paid_by.':'.$new_status, $text);
        } catch (Throwable $e) {
            // A listener of Easy Digital Downloads': the change itself goes on.
            Orboni_EDD_Log::error(sprintf('Order %d: set to %s after it was paid, but that could not be noted: %s', $order_id, $new_status, $e->getMessage()));
        }
    }

    /**
     * An email to the site's admin address, once an order and reason: what
     * needs their attention, and the order's screen.
     *
     * @return bool whether it was sent now
     */
    private static function alert($order_id, $reason, $text)
    {
        $order_id = (int) $order_id;
        wp_cache_delete($order_id, 'edd_order_meta');
        $alerted = edd_get_order_meta($order_id, self::META_ALERTED, true);
        $alerted = is_array($alerted) ? array_values(array_filter($alerted, 'is_string')) : [];
        if (in_array($reason, $alerted, true)) {
            return false;
        }
        $alerted[] = $reason;
        edd_update_order_meta($order_id, self::META_ALERTED, $alerted);

        $order = edd_get_order($order_id);
        $number = $order ? (string) $order->get_number() : (string) $order_id;
        try {
            $sent = wp_mail((string) get_option('admin_email'), sprintf(
                /* translators: 1: site name, 2: order number */
                __('[%1$s] A crypto payment needs your attention: order %2$s', 'orboni-for-easy-digital-downloads'),
                wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
                $number
            ), $text."\n\n".sprintf(
                /* translators: %s: the order's screen in the admin */
                __('The order: %s', 'orboni-for-easy-digital-downloads'),
                admin_url('edit.php?post_type=download&page=edd-payment-history&view=view-order-details&id='.$order_id)
            )."\n");
        } catch (Throwable $e) {
            // Another plugin's mailer: the note says it all the same, and it is not tried again.
            Orboni_EDD_Log::error(sprintf('Order %d: the email to the site\'s admin could not be sent (%s): %s', $order_id, $reason, $e->getMessage()));

            return false;
        }
        if (! $sent) {
            // The site's mailer refused it: the note says it all the same, and it is not tried again.
            Orboni_EDD_Log::error(sprintf('Order %d: the email to the site\'s admin could not be sent (%s).', $order_id, $reason));

            return false;
        }
        Orboni_EDD_Log::info(sprintf('Order %d: the site\'s admin was emailed (%s).', $order_id, $reason));

        return true;
    }

    /**
     * About to be deleted for good: its pages are closed while its meta is
     * still there. Only logged: the order, and its notes, are going.
     *
     * @param  int  $order_id
     */
    public static function destroying($order_id)
    {
        self::close_pages((int) $order_id, 'deleted', false);
    }

    /**
     * The pages of an order that no longer waits for them, closed at Orboni
     * while they may still be paid. That is while one is open, and for a
     * day after it expired: Orboni completes a payment that arrives that
     * late, which would complete the order. Closed, what arrives is held for
     * the store's review in the Orboni dashboard, which puts the order On
     * Hold. A page paid meanwhile stays paid: the webhook or a check says so
     * on the order.
     *
     * A payment already on a page is never turned into one held for review:
     * on its way, part paid while the page is open, or paid and not recorded
     * here yet, the page is left as it is, and a note says so. So is a
     * payment held already (it has its note). Easy Digital Downloads tells
     * its listeners after the change, so this is all that can be done for
     * it.
     *
     * It is asked inside the request that changes the order: each page is
     * asked once, with a short wait, and once Orboni is not reached no other
     * page of this request is asked (a page that cannot be read is never
     * closed unread; a note says to check it). A page this site last saw
     * paid, or run out, of an order whose newest page ended more than
     * LATE_HOURS ago, is not asked about: Easy Digital Downloads abandons
     * every week-old pending order weekly, and that sends nothing to Orboni.
     *
     * Failed or Abandoned by anyone but the store (Easy Digital Downloads'
     * weekly clean-up, a discount refused in the buyer's own Purchase,
     * another plugin's scheduled work) leaves a page with a coin chosen on
     * it open while it is open and for an hour after its end: the buyer may
     * have sent the payment from an exchange. A note says so, and a
     * read-back closes it then ({@see close_spared()}).
     *
     * @param  string  $why  for the log: the order's new status, or "deleted"
     * @param  bool  $noted  whether the order takes notes: not while it is deleted
     * @param  bool  $by_store  whether the store did it ({@see by_store()}), or it is the trash or a delete
     */
    private static function close_pages($order_id, $why, $noted, $by_store = true)
    {
        $secret = Orboni_EDD_Gateway::secret_key();
        if ($secret === '' || isset(self::$closing[$order_id])) {
            return;
        }
        self::$closing[$order_id] = true;

        $api = new Orboni_EDD_Api($secret, true);
        $states = self::states($order_id);
        $ended = (int) edd_get_order_meta($order_id, self::META_EXPIRES, true) < time() - self::LATE_HOURS * HOUR_IN_SECONDS;
        $spared = [];
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $id) {
            $seen = (string) ($states[$id] ?? '');
            $was = explode(':', $seen)[0];
            if ($was === 'complete' || ($ended && $was !== '' && $was !== 'open')) {
                continue;
            }
            try {
                $session = $api->get_session($id);
                if (is_wp_error($session)) {
                    // Orboni has no such page: nothing can be paid on it. Otherwise it is not closed
                    // unread, as it may have money on its way; nothing asks again.
                    if (! Orboni_EDD_Api::not_found($session)) {
                        Orboni_EDD_Log::error(sprintf('Order %d: %s, but session %s could not be read, so it was not closed: %s', $order_id, $why, $id, $session->get_error_message()));
                        if ($noted) {
                            edd_insert_payment_note($order_id, sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('This order no longer waits for its payment, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it, so that money sent to it later is held for your review.', 'orboni-for-easy-digital-downloads'),
                                $id
                            ));
                        }
                    }

                    continue;
                }
                if (! self::belongs($order_id, $session)) {
                    // Another site's or another order's, such as a copy of this site's database: never closed from here.
                    Orboni_EDD_Log::error(sprintf('Order %d: %s, but session %s is not this order\'s, so it was not closed.', $order_id, $why, $id));

                    continue;
                }
                if (self::moving($session, $seen)) {
                    $said = sprintf('Order %d: %s, but money is on its way on session %s; it was not closed.', $order_id, $why, $id);
                    if ($noted) {
                        Orboni_EDD_Log::info($said);
                        edd_insert_payment_note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order no longer waits for its payment, but money is on its way on its Orboni payment page %s, so the page was not closed. Check the payment in the Orboni dashboard.', 'orboni-for-easy-digital-downloads'),
                            $id
                        ));
                    } else {
                        // No note can say it: always in the log.
                        Orboni_EDD_Log::error($said);
                    }

                    continue;
                }
                if (! self::payable($session)) {
                    continue;
                }
                if (! $by_store && self::coin_waits($session)) {
                    Orboni_EDD_Log::info(sprintf('Order %d: %s, but a coin is chosen on session %s; it is closed an hour after its end.', $order_id, $why, $id));
                    $spared[$id] = self::spare_end($session);
                    if ($noted) {
                        edd_insert_payment_note($order_id, sprintf(
                            /* translators: 1: Orboni checkout session id, 2: the order's new status, e.g. "Abandoned" */
                            __('This order was marked %2$s, but a coin was chosen on its Orboni payment page %1$s, so the page was left open for now: the buyer may have sent the payment from an exchange, and a payment that arrives on it still completes this order. An hour after the page\'s end it is closed, unless money is on its way on it.', 'orboni-for-easy-digital-downloads'),
                            $id,
                            edd_get_payment_status_label($why)
                        ));
                    }

                    continue;
                }

                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! Orboni_EDD_Api::not_found($closed)) {
                        Orboni_EDD_Log::error(sprintf('Order %d: %s, but session %s could not be closed: %s', $order_id, $why, $id, $closed->get_error_message()));
                        if ($noted) {
                            edd_insert_payment_note($order_id, sprintf(
                                /* translators: %s: Orboni checkout session id */
                                __('This order no longer waits for its payment, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard, so that money sent to it is held for your review.', 'orboni-for-easy-digital-downloads'),
                                $id
                            ));
                        }
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    Orboni_EDD_Log::info(sprintf('Order %d: %s, so session %s was closed.', $order_id, $why, $id));
                    if ($noted) {
                        edd_insert_payment_note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order no longer waits for its payment: its Orboni payment page %s is closed, and money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-easy-digital-downloads'),
                            $id
                        ));
                    }
                }
            } catch (Throwable $e) {
                // A listener of Easy Digital Downloads': the change itself goes on.
                Orboni_EDD_Log::error(sprintf('Order %d: %s, but session %s was not closed: %s', $order_id, $why, $id, $e->getMessage()));
            }
        }
        if ($spared !== []) {
            try {
                // Kept with their end: a read-back looks at each when it should have run out, and closes it an hour after.
                wp_cache_delete($order_id, 'edd_order_meta');
                $kept = edd_get_order_meta($order_id, self::META_CANCEL_SPARED, true);
                edd_update_order_meta($order_id, self::META_CANCEL_SPARED, $spared + (is_array($kept) ? $kept : []));
                self::add_check($order_id, min(array_map([self::class, 'spare_look'], $spared)));
            } catch (Throwable $e) {
                Orboni_EDD_Log::error(sprintf('Order %d: the pages left open for their coin could not be kept to close later: %s', $order_id, $e->getMessage()));
            }
        }
    }

    /**
     * The pages an order given up by anyone but the store left open for the
     * coin chosen on them ({@see close_pages()}), each with its end. A
     * read-back that finds a page past that end reads it, under the order's
     * lock, while the order is still Failed or Abandoned. Still open, held by
     * Orboni past its time (a network it cannot read), it is looked at again
     * a quarter of an hour later, and its end is kept as that look ({@see
     * spare_end()}): when that look finds it run out, it ran out before then.
     * Run out, it waits until an hour after the later of that end and
     * Orboni's, then it is closed while it is this order's, nothing is paid
     * or on its way on it, and Orboni could still complete a payment on it
     * ({@see payable()}). Money on it leaves it open, as giving the order up
     * does. One Orboni could not be read about, or would not close, is
     * tried again a quarter of an hour later. Past LATE_HOURS after its end
     * it is let go: Orboni completes nothing on it any more.
     */
    private static function close_spared($order_id)
    {
        $secret = Orboni_EDD_Gateway::secret_key();
        if ($secret === '') {
            return;
        }
        try {
            $order = self::fresh($order_id);
            $spared = $order ? edd_get_order_meta($order_id, self::META_CANCEL_SPARED, true) : [];
        } catch (Throwable $e) {
            Orboni_EDD_Log::error(sprintf('Order %d: the pages left open for their coin could not be read: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);

            return;
        }
        if (! is_array($spared) || $spared === []) {
            return;
        }
        $lock = 'orboni_edd_lock_'.$order_id;
        if (! Orboni_EDD_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        try {
            $order = self::fresh($order_id);
            $spared = $order ? edd_get_order_meta($order_id, self::META_CANCEL_SPARED, true) : [];
            if (! $order || ! is_array($spared)) {
                return;
            }
            $left = [];
            $retry = false;
            $api = new Orboni_EDD_Api($secret, true);
            foreach ($spared as $id => $ends) {
                $id = (string) $id;
                $ends = (int) $ends;
                if (! in_array($order->status, self::SPARING, true) || $ends < time() - self::LATE_HOURS * HOUR_IN_SECONDS) {
                    continue;
                }
                if ($ends > time()) {
                    // Not run out yet, as far as anyone knows: nothing to look at.
                    $left[$id] = $ends;

                    continue;
                }
                $session = $api->get_session($id);
                if (is_wp_error($session)) {
                    if (! Orboni_EDD_Api::not_found($session)) {
                        Orboni_EDD_Log::error(sprintf('Order %d: session %s, left open for its coin, could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                if (! self::belongs($order_id, $session)) {
                    continue;
                }
                if (($session['status'] ?? '') === 'open') {
                    $left[$id] = max($ends, self::spare_end($session));

                    continue;
                }
                // The later of its end as kept (it was seen open until then) and Orboni's.
                $ends = max($ends, (int) ($session['expires_at'] ?? 0));
                if ($ends + self::COIN_SECONDS > time()) {
                    $left[$id] = $ends;

                    continue;
                }
                if ((string) ($session['payment_status'] ?? '') !== 'unpaid' || ! self::payable($session)) {
                    continue;
                }
                $closed = $api->expire_session($id);
                if (is_wp_error($closed)) {
                    if (! Orboni_EDD_Api::not_found($closed)) {
                        Orboni_EDD_Log::error(sprintf('Order %d: session %s, left open for its coin, could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                        $left[$id] = $ends;
                        $retry = true;
                    }

                    continue;
                }
                // Orboni answers a page it would not close as it is: only closed_at says it was.
                if (! empty($closed['closed_at'])) {
                    Orboni_EDD_Log::info(sprintf('Order %d: session %s, left open for its coin, closed an hour after its end.', $order_id, $id));
                    edd_insert_payment_note($order_id, sprintf(
                        /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Abandoned" */
                        __('Its Orboni payment page %1$s, left open for the coin chosen on it, is closed now, an hour after its end, as this order is still %2$s: money sent to it from now on is held for your review in the Orboni dashboard.', 'orboni-for-easy-digital-downloads'),
                        $id,
                        edd_get_payment_status_label($order->status)
                    ));
                }
            }
            // A page another give-up kept meanwhile, without the lock ({@see close_pages()}), stays; one let go meanwhile
            // (the order taken up again) is not kept again.
            wp_cache_delete($order_id, 'edd_order_meta');
            $now = edd_get_order_meta($order_id, self::META_CANCEL_SPARED, true);
            $now = is_array($now) ? $now : [];
            $left = array_intersect_key($left, $now) + array_diff_key($now, $spared);
            if ($left !== $now) {
                if ($left === []) {
                    edd_delete_order_meta($order_id, self::META_CANCEL_SPARED);
                } else {
                    edd_update_order_meta($order_id, self::META_CANCEL_SPARED, $left);
                }
            }
            if ($left !== []) {
                $next = min(array_map([self::class, 'spare_look'], $left));
                // Never sooner than CHECK_AGAIN minutes after a read or close that failed, nor in a loop.
                self::add_check($order_id, max($next, time() + ($retry ? self::CHECK_AGAIN * MINUTE_IN_SECONDS : MINUTE_IN_SECONDS)));
            }
        } catch (Throwable $e) {
            Orboni_EDD_Log::error(sprintf('Order %d: the pages left open for their coin were not closed: %s', $order_id, $e->getMessage()));
            self::check_again($order_id);
        } finally {
            Orboni_EDD_Lock::release($lock);
        }
    }

    /**
     * A page with a coin chosen, left open by an order given up: when it
     * ends, as kept. Orboni's end while it is open before it; one Orboni
     * still shows open past its time (a network it cannot read) is open at
     * least until it is looked at again, CHECK_AGAIN minutes on, so the hour
     * after it counts from no sooner than it ran out.
     *
     * @param  array<string, mixed>  $session
     */
    private static function spare_end(array $session)
    {
        $ends = (int) ($session['expires_at'] ?? 0);

        return ($session['status'] ?? '') === 'open' && $ends <= time() ? time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS : $ends;
    }

    /** When a page left open for its coin is to be looked at: at its end while that is ahead, an hour after it once it is past. */
    private static function spare_look($ends)
    {
        return (int) $ends > time() ? (int) $ends : (int) $ends + self::COIN_SECONDS;
    }

    /**
     * A page with a coin chosen on it, open or ended less than an hour ago
     * (COIN_SECONDS): an address was shown, and a transfer sent from an
     * exchange may not be seen yet.
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_waits(array $session)
    {
        return ! empty($session['payment'])
            && (($session['status'] ?? '') === 'open' || (int) ($session['expires_at'] ?? 0) > time() - self::COIN_SECONDS);
    }

    /**
     * A page Orboni may still complete a payment on: open, or expired less
     * than LATE_HOURS ago, not closed and not held for review (Orboni does
     * not close one held: it answers it unchanged).
     *
     * @param  array<string, mixed>  $session
     */
    private static function payable(array $session)
    {
        $status = (string) ($session['status'] ?? '');

        return $status === 'open' || ($status === 'expired' && empty($session['closed_at']) && empty($session['needs_review'])
            && (int) ($session['expires_at'] ?? 0) > time() - self::LATE_HOURS * HOUR_IN_SECONDS);
    }

    /**
     * Money on the page that closing it would turn into a payment held for
     * review: on its way, part paid while the page is open, or paid and not
     * recorded on the order yet.
     *
     * @param  array<string, mixed>  $session
     * @param  string  $seen  the page's state as last applied
     */
    private static function moving(array $session, $seen)
    {
        $status = (string) ($session['status'] ?? '');
        $payment = (string) ($session['payment_status'] ?? '');

        return $payment === 'processing' || ($payment === 'partially_paid' && $status === 'open')
            || (self::state($session) === 'complete:paid' && $seen !== 'complete:paid');
    }

    /** A scheduled read-back: the order's pages, the oldest first; then the pages kept to close, and those left open for their coin. */
    public static function check($order_id)
    {
        if (Orboni_EDD_Gateway::secret_key() === '') {
            return;
        }

        self::$checking = true;
        // Each read-back judges the pages by its own reads, also when one process runs several.
        self::$seen = [];
        try {
            foreach (array_slice(self::sessions((int) $order_id), -self::PAGES_READ) as $id) {
                self::sync((int) $order_id, $id);
            }
        } finally {
            self::$checking = false;
        }
        self::close_kept((int) $order_id);
        self::close_spared((int) $order_id);
    }

    /**
     * Completed, whoever completed it: this plugin, another gateway, an
     * admin. Its other pages are closed once the request ends.
     */
    public static function completed($old_status, $new_status, $order_id)
    {
        if (in_array((string) $new_status, ['complete', 'publish'], true) && (string) $old_status !== (string) $new_status) {
            self::close_later((int) $order_id, 'paid');
        }
    }

    /**
     * The order's pages that nobody may be paying ({@see untouched()}),
     * closed at Orboni apart from the request that asks it, under the
     * order's lock: after it was paid (`paid`: all but the page that paid
     * it), or the page a new one replaced (`replaced`, a cart that changed).
     * Never a page with money on its way, a coin chosen on it, or past its
     * time: a second payment on one of those is said ("paid as well"), with
     * an email.
     *
     * A webhook's request asks Orboni nothing more (Orboni waits five
     * seconds for its answer, and counts the ones it does not get): the
     * pages are kept as a row ({@see META_CLOSE}) and closed by an action of
     * their own ({@see CLOSE_HOOK}). Any other request closes them once what
     * it printed is sent ({@see close_at_end()}).
     *
     * @param  string  $kind  `paid` or `replaced`
     * @param  list<string>  $only  the pages replaced
     */
    public static function close_later($order_id, $kind, array $only = [])
    {
        $order_id = (int) $order_id;
        // Not another gateway's order, nor any while no key is saved: nothing of Orboni's to close.
        if ($order_id <= 0 || Orboni_EDD_Gateway::secret_key() === '' || self::sessions($order_id) === []) {
            return;
        }
        if (self::$answering) {
            // A close of a paid order's pages covers every other: one row a request.
            if ((self::$queued[$order_id] ?? '') === 'paid') {
                return;
            }
            self::$queued[$order_id] = $kind;
            if (self::keep_close($order_id, ['kind' => $kind, 'only' => array_values($only)])) {
                self::queue_close($order_id);
            }

            return;
        }
        if (! self::$hooked) {
            self::$hooked = true;
            // After WordPress has sent what the request printed (at 1).
            add_action('shutdown', [self::class, 'close_at_end'], 1000);
        }
        $was = self::$later[$order_id] ?? null;
        if ($kind === 'paid' || ($was['kind'] ?? '') === 'paid') {
            self::$later[$order_id] = ['kind' => 'paid', 'only' => []];
        } else {
            self::$later[$order_id] = ['kind' => 'replaced', 'only' => array_values(array_unique(array_merge($was['only'] ?? [], $only)))];
        }
    }

    /** This request is a webhook's: what it would close is kept and closed apart from it ({@see close_later()}). */
    public static function answering()
    {
        self::$answering = true;
    }

    /**
     * The request ends, its answer sent (where PHP's server lets the
     * connection go before the script ends): what it was to close, each
     * order under its lock. When another request holds one, a row of its
     * own is kept on the order ({@see META_CLOSE}), and the next read-back
     * closes it.
     */
    public static function close_at_end()
    {
        $todo = self::$later;
        self::$later = [];
        if ($todo === []) {
            return;
        }
        self::let_go();
        foreach ($todo as $order_id => $what) {
            $lock = 'orboni_edd_lock_'.$order_id;
            if (! Orboni_EDD_Lock::take($lock)) {
                if (self::keep_close($order_id, $what)) {
                    try {
                        self::add_check($order_id, time() + self::CHECK_AGAIN * MINUTE_IN_SECONDS);
                        Orboni_EDD_Log::info(sprintf('Order %d: busy, so its pages are closed by the next check.', $order_id));
                    } catch (Throwable $e) {
                        Orboni_EDD_Log::error(sprintf('Order %d: its pages to close are kept, but no check could be scheduled for them: %s', $order_id, $e->getMessage()));
                    }
                }

                continue;
            }
            try {
                self::close_what($order_id, $what);
            } catch (Throwable $e) {
                Orboni_EDD_Log::error(sprintf('Order %d: its other pages were not closed: %s', $order_id, $e->getMessage()));
            } finally {
                Orboni_EDD_Lock::release($lock);
            }
        }
    }

    /**
     * The answer sent and the connection let go before anything is asked of
     * Orboni, where PHP's server can (WooCommerce's own way, in its
     * `close_http_connection()`): the session written, the request kept
     * running after the browser leaves, then the server told the answer is
     * complete, or what is printed pushed out.
     */
    private static function let_go()
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        } else {
            flush();
        }
    }

    /**
     * A row of its own on the order, so the queued action or a read-back
     * closes its pages: added, never a list read and written again (two
     * requests would lose one), with a token of its own, so rows are deleted
     * by their value, one at a time.
     *
     * @param  array<string, mixed>  $what  `kind`, `only`
     * @return bool whether it was kept
     */
    private static function keep_close($order_id, array $what)
    {
        global $wpdb;

        $what['token'] = wp_generate_password(12, false);
        $kept = edd_add_order_meta($order_id, self::META_CLOSE, wp_slash((string) wp_json_encode($what)));
        if (! $kept) {
            Orboni_EDD_Log::error(sprintf('Order %d: its pages to close could not be kept (%s), so they are left open until they run out.', $order_id, (string) $wpdb->last_error));

            return false;
        }

        return true;
    }

    /**
     * The action that closes what a webhook's request kept, run apart from
     * it a minute on, once that request has let the order's lock go; the
     * next read-back does it otherwise. One still to run is enough: one
     * running now may have read the rows before this one was kept.
     */
    private static function queue_close($order_id)
    {
        $order_id = (int) $order_id;
        $at = time() + self::CLOSE_DELAY;
        $refused = '';
        try {
            if (function_exists('as_schedule_single_action')) {
                $args = ['order_id' => $order_id];
                $waiting = as_get_scheduled_actions([
                    'hook' => self::CLOSE_HOOK, 'args' => $args, 'group' => self::CHECK_GROUP, 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1,
                ], 'ids');
                if (! $waiting && ! as_schedule_single_action($at, self::CLOSE_HOOK, $args, self::CHECK_GROUP)) {
                    $refused = 'Action Scheduler did not take it';
                }
            } elseif (wp_next_scheduled(self::CLOSE_HOOK, [$order_id]) === false) {
                $queued = wp_schedule_single_event($at, self::CLOSE_HOOK, [$order_id], true);
                if ($queued !== true) {
                    $refused = is_wp_error($queued) ? $queued->get_error_message() : 'WP-Cron did not take it';
                }
            }
        } catch (Throwable $e) {
            $refused = $e->getMessage();
        }
        if ($refused !== '') {
            Orboni_EDD_Log::error(sprintf('Order %d: the close of its other pages could not be queued, so the next check does it: %s', $order_id, $refused));
            self::check_again($order_id);
        }
    }

    /** Action Scheduler's or WP-Cron's: the pages a webhook's request kept to close. */
    public static function close_queued($order_id)
    {
        if (Orboni_EDD_Gateway::secret_key() !== '') {
            self::close_kept((int) $order_id);
        }
    }

    /** The pages a webhook's request or a busy one kept to close, closed now, under the order's lock, the order paid or not. */
    private static function close_kept($order_id)
    {
        wp_cache_delete($order_id, 'edd_order_meta');
        if (! edd_get_order_meta($order_id, self::META_CLOSE, false)) {
            return;
        }
        $lock = 'orboni_edd_lock_'.$order_id;
        if (! Orboni_EDD_Lock::take($lock)) {
            self::check_again($order_id);

            return;
        }
        $failed = false;
        try {
            wp_cache_delete($order_id, 'edd_order_meta');
            foreach ((array) edd_get_order_meta($order_id, self::META_CLOSE, false) as $raw) {
                $what = is_string($raw) ? json_decode($raw, true) : null;
                try {
                    if (is_array($what)) {
                        self::close_what($order_id, $what);
                    }
                    // Once done, that row alone: one another request adds meanwhile stays for the next read-back.
                    edd_delete_order_meta($order_id, self::META_CLOSE, wp_slash((string) $raw));
                } catch (Throwable $e) {
                    // Kept for the next read-back.
                    $failed = true;
                    Orboni_EDD_Log::error(sprintf('Order %d: pages kept to close were not closed, so they stay kept: %s', $order_id, $e->getMessage()));
                }
            }
        } finally {
            Orboni_EDD_Lock::release($lock);
        }
        if ($failed) {
            self::check_again($order_id);
        }
    }

    /**
     * Each page of the order that nobody may be paying, as Orboni shows it
     * now, closed: all but the one that paid it, or those replaced (not the
     * order's current page). A page last applied as paid or run out is
     * final at Orboni, and not asked about. Asked once each, with a short
     * wait, as when an order is given up.
     *
     * @param  array<string, mixed>  $what  `kind`, `only`
     *
     * @throws RuntimeException when the order could not be read
     */
    private static function close_what($order_id, array $what)
    {
        $secret = Orboni_EDD_Gateway::secret_key();
        if ($secret === '') {
            return;
        }
        wp_cache_delete($order_id, 'edd_order_meta');
        $paid = ($what['kind'] ?? '') === 'paid';
        $keep = $paid ? [self::paid_by($order_id)] : [self::paid_by($order_id), (string) edd_get_order_meta($order_id, Orboni_EDD_Gateway::META_SESSION, true)];
        $pages = $paid ? array_slice(self::sessions($order_id), -self::PAGES_READ) : array_intersect(self::sessions($order_id), (array) ($what['only'] ?? []));
        $states = self::states($order_id);
        $api = new Orboni_EDD_Api($secret, true);
        foreach (array_diff($pages, $keep) as $id) {
            $was = explode(':', (string) ($states[$id] ?? ''))[0];
            if ($was === 'complete' || $was === 'expired') {
                continue;
            }
            $session = $api->get_session($id);
            if (is_wp_error($session)) {
                if (! Orboni_EDD_Api::not_found($session)) {
                    Orboni_EDD_Log::error(sprintf('Order %d: session %s could not be read to close it: %s', $order_id, $id, $session->get_error_message()));
                    if ($paid) {
                        edd_insert_payment_note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order is paid, but its Orboni payment page %s could not be read, so it was not closed. Check it in the Orboni dashboard, and close it there unless a payment is on its way on it.', 'orboni-for-easy-digital-downloads'),
                            $id
                        ));
                    }
                }

                continue;
            }
            if (! self::untouched($order_id, $session)) {
                continue;
            }
            $closed = $api->expire_session($id);
            if (is_wp_error($closed)) {
                if (! Orboni_EDD_Api::not_found($closed)) {
                    Orboni_EDD_Log::error(sprintf('Order %d: session %s could not be closed: %s', $order_id, $id, $closed->get_error_message()));
                    if ($paid) {
                        edd_insert_payment_note($order_id, sprintf(
                            /* translators: %s: Orboni checkout session id */
                            __('This order is paid, but its Orboni payment page %s could not be closed. Close it in the Orboni dashboard unless a payment is on its way on it.', 'orboni-for-easy-digital-downloads'),
                            $id
                        ));
                    }
                }

                continue;
            }
            // Orboni answers a page it would not close as it is: only closed_at says it was.
            if (! empty($closed['closed_at'])) {
                Orboni_EDD_Log::info(sprintf('Order %d: session %s closed (%s).', $order_id, $id, $paid ? 'paid' : 'replaced'));
                if ($paid) {
                    edd_insert_payment_note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('This order is paid, so its Orboni payment page %s, where nothing was paid and no coin was chosen, was closed: it can no longer be paid as well.', 'orboni-for-easy-digital-downloads'),
                        $id
                    ));
                } else {
                    edd_insert_payment_note($order_id, sprintf(
                        /* translators: %s: Orboni checkout session id */
                        __('A new Orboni payment page replaced page %s, where nothing was paid and no coin was chosen, so that page was closed.', 'orboni-for-easy-digital-downloads'),
                        $id
                    ));
                }
            }
        }
    }

    /** Paid or taken back, with a step Easy Digital Downloads has not done yet. */
    public static function unfinished($order_id)
    {
        return in_array((string) edd_get_order_meta((int) $order_id, self::META_STEP, true), [self::PAYING, self::REVERSING], true);
    }

    /** @return array<string, string> by page */
    private static function states($order_id)
    {
        $kept = edd_get_order_meta($order_id, self::META_STATE, true);
        if (is_array($kept)) {
            return $kept;
        }
        // Kept before 1.0.2: "id:status:payment_status" of the page read last.
        $parts = explode(':', (string) $kept);

        return count($parts) === 3 ? [$parts[0] => $parts[1].':'.$parts[2]] : [];
    }

    /** @param  array<string, mixed>  $session */
    private static function state(array $session)
    {
        return ($session['status'] ?? '').':'.($session['payment_status'] ?? '');
    }

    /** @param  array<string, mixed>  $session */
    private static function set_state($order_id, array $session)
    {
        $states = self::states($order_id);
        $states[(string) $session['id']] = self::state($session);
        edd_update_order_meta($order_id, self::META_STATE, $states);
    }

    /** Whether money arrived, or is on its way, on another of the order's pages. */
    private static function elsewhere($order_id, $id)
    {
        foreach (self::states($order_id) as $page => $state) {
            if ($page !== $id && self::has_money(['payment_status' => explode(':', $state)[1] ?? ''])) {
                return true;
            }
        }

        return false;
    }

    /** The order's first transaction, as the database has it, or an empty string. @throws RuntimeException when it could not be read */
    private static function transaction($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read back past Easy Digital Downloads' cache.
        $found = $wpdb->get_var($wpdb->prepare("SELECT transaction_id FROM {$wpdb->edd_order_transactions} WHERE object_type = 'order' AND object_id = %d ORDER BY date_created, id LIMIT 1", $order_id));
        if ((string) $wpdb->last_error !== '') {
            throw new RuntimeException('The order\'s transaction could not be read.');
        }

        return (string) $found;
    }

    /** @return array<int, string> the order's items' statuses, as the database has them @throws RuntimeException when they could not be read */
    private static function items($order_id)
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read back past Easy Digital Downloads' cache.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, status FROM {$wpdb->edd_order_items} WHERE order_id = %d", $order_id));
        if ((string) $wpdb->last_error !== '') {
            throw new RuntimeException('The order\'s items could not be read.');
        }

        return array_map('strval', wp_list_pluck((array) $rows, 'status', 'id'));
    }

    /** The session that paid the order, or an empty string. */
    private static function paid_by($order_id)
    {
        $id = (string) edd_get_order_meta($order_id, self::META_PAID_BY, true);
        if ($id === '') {
            // Before 1.0.2.
            $transaction = self::transaction($order_id);
            $id = in_array($transaction, self::sessions($order_id), true) ? $transaction : '';
        }

        return $id;
    }

    /** @throws RuntimeException when it was not saved */
    private static function keep($order_id, $key, $value)
    {
        edd_update_order_meta($order_id, $key, $value);
        wp_cache_delete($order_id, 'edd_order_meta');
        if ((string) edd_get_order_meta($order_id, $key, true) !== $value) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only written to the log.
            throw new RuntimeException('The order\'s '.$key.' was not saved.');
        }
    }

    /**
     * @param  Order  $order
     * @param  array<string, mixed>  $session  Orboni's checkout session object
     * @param  string  $event  the webhook's type, when a webhook brought it
     *
     * @throws RuntimeException when Easy Digital Downloads did not do a step
     */
    private static function apply($order, array $session, $event = '')
    {
        $order_id = (int) $order->id;
        $id = (string) ($session['id'] ?? '');
        if (! self::belongs($order_id, $session)) {
            Orboni_EDD_Log::error(sprintf('Order %d: session %s is not this order\'s; left alone.', $order_id, $id));

            return;
        }

        if ($order->status !== 'pending' && self::held_page($order_id) !== '') {
            // Paid, taken up, moved by hand or in the trash: nothing holds it from being abandoned any more.
            edd_delete_order_meta($order_id, self::META_HELD);
        }

        $paid_by = self::paid_by($order_id);
        if ($paid_by !== '') {
            self::follow($order, $paid_by, $session, $event);

            return;
        }

        if (($session['status'] ?? '') === 'open' && ! empty($session['payment']) && (int) ($session['expires_at'] ?? 0) <= time()
            && (string) edd_get_order_meta($order_id, Orboni_EDD_Gateway::META_SESSION, true) === $id) {
            // Its current page, held open past its time with a coin chosen: its end as kept is no sooner than it is looked at again ({@see holds()}).
            edd_update_order_meta($order_id, self::META_EXPIRES, max((int) edd_get_order_meta($order_id, self::META_EXPIRES, true), self::spare_end($session)));
        }

        $state = self::state($session);
        // A page that ran out while a coin chosen held the order is judged again, until the order is let go.
        if ((self::states($order_id)[$id] ?? '') === $state && ! ($state === 'expired:unpaid' && self::held_page($order_id) === $id)) {
            return;
        }

        if (Orboni_EDD_Gateway::is_paid_status($order->status)) {
            if ($state === 'complete:paid') {
                if ($order->status === 'complete' && $order->gateway === Orboni_EDD_Gateway::ID && self::transaction($order_id) === '') {
                    // No gateway paid it: an admin completed it by hand, as one does who has seen this money.
                    edd_insert_payment_note($order_id, __('This order was completed by hand before its Orboni payment was recorded here. Check whether the buyer also paid for it another way before sending anything back.', 'orboni-for-easy-digital-downloads'));
                    self::pay($order_id, $session);

                    return;
                }
                self::paid_twice($order_id, $session);
            } else {
                self::money_elsewhere($order, $session, '');
            }
        } elseif ($order->status === 'trash') {
            // The store's own way to say an order is not to be paid: no status follows the money, which is said for what it is.
            if ($state === 'complete:paid') {
                self::left_alone($order, $session);
            } else {
                self::money_elsewhere($order, $session, '');
            }
        } elseif ($state === 'complete:paid') {
            if (! self::complete($order, $session)) {
                return;
            }
        } else {
            self::unpaid($order, $session);
        }

        self::set_state($order_id, $session);
    }

    /**
     * A session that has not paid its order.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when Easy Digital Downloads did not change the order
     */
    private static function unpaid($order, array $session)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $status = (string) ($session['status'] ?? '');

        switch ((string) ($session['payment_status'] ?? '')) {
            case 'processing':
                self::move($order, 'processing', __('A payment is on the chain and waiting for confirmations. The order will be completed by itself once it is final.', 'orboni-for-easy-digital-downloads'));

                return;

            case 'partially_paid':
                self::move($order, 'on_hold', $status === 'expired'
                    ? sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('The payment page closed partly paid: %1$s of %2$s arrived in your wallet. Settle it with the buyer (send the rest back or ask for the difference); Orboni will not complete this order.', 'orboni-for-easy-digital-downloads'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    )
                    : sprintf(
                        /* translators: 1: the amount received, 2: the amount due, each with its currency, e.g. "25.00 EUR" */
                        __('Partly paid so far: %1$s of %2$s. The payment page asks the buyer for the rest.', 'orboni-for-easy-digital-downloads'),
                        self::money($session, 'amount_received'),
                        self::money($session, 'amount_due')
                    ));

                return;

            case 'held':
                self::move($order, 'on_hold', sprintf(
                    /* translators: %s: why Orboni held the payment, e.g. "late" or "overpaid" */
                    __('The money is in your wallet but held for your review in the Orboni dashboard (reason: %s). Accept it there and this order is completed.', 'orboni-for-easy-digital-downloads'),
                    (string) ($session['review_reason'] ?? '—')
                ));

                return;

            case 'unpaid':
                break;

            default:
                return;
        }

        // Judged by the page as just read: its state as last applied only says what money was on it.
        $was = (string) (explode(':', (string) (self::states($order_id)[$id] ?? ''))[1] ?? '');
        // `paid`: a page that paid less than the order came to, refused (the order has no page that paid it).
        if (in_array($was, ['processing', 'held', 'partially_paid', 'paid'], true)) {
            self::vanished($order, $session, $was);

            return;
        }
        if (! self::elsewhere($order_id, $id)) {
            // A newer session (the buyer came back and pressed Purchase again) still counts, and so does another gateway.
            $waits = (string) edd_get_order_meta($order_id, Orboni_EDD_Gateway::META_SESSION, true) === $id
                && $order->gateway === Orboni_EDD_Gateway::ID;
            // A page closed by hand (its back link, the dashboard) leaves the order to be paid again, or another way.
            if ($status === 'expired' && empty($session['closed_at']) && $waits && $order->status === 'pending') {
                if (self::holds($order, $session) !== '') {
                    return;
                }
                self::abandon($order, __('The Orboni payment page expired with nothing paid.', 'orboni-for-easy-digital-downloads'));
            }
        }
        self::let_go_held($order_id, $id);
    }

    /**
     * Money that was on the page, on its way, held or part paid, and that
     * Orboni no longer shows there: it left the chain, or was never
     * confirmed. The order is let go as any order whose page runs out
     * unpaid: Abandoned once its current page has run out unpaid, Pending
     * again while that page can still be paid. Money on another of its
     * pages, or a status this plugin did not give it for that money, keeps
     * it as it is. A note says what happened, and the site's admin gets one
     * email.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $session  as just read: unpaid
     * @param  string  $was  its payment status as last applied
     *
     * @throws RuntimeException when the order's current page could not be read, or the order not changed
     */
    private static function vanished($order, array $session, $was)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $said = self::vanished_text($id);

        $ran_out = null;
        $current = null;
        if (! self::elsewhere($order_id, $id) && in_array($order->status, ['pending', 'processing', 'on_hold'], true)) {
            $ran_out = self::ran_out($order, $session, $current);
        }
        // A coin chosen on that page, or another, may still bring the payment: the order waits for it again. Its other
        // pages not read in this request: Pending until a read-back has read them, which abandons it or not.
        $hold = $ran_out === true && is_array($current) ? self::holds($order, $current) : '';
        if ($hold === 'unread' && $order->status !== 'pending') {
            self::move($order, 'pending', $said.' '.__('The order\'s payment page has run out: the order is Pending until its other payment pages are read, and is abandoned then, as one whose page runs out unpaid is, unless a coin chosen on one of them may still bring the payment.', 'orboni-for-easy-digital-downloads'));
        } elseif ($ran_out === true && $hold === '') {
            self::abandon($order, $said.' '.__('The order\'s payment page has run out, so the order was abandoned, as one whose page runs out unpaid is: the buyer can take it up again, and a payment that still arrives on the page completes it.', 'orboni-for-easy-digital-downloads'));
        } elseif ($order->status !== 'pending' && ($ran_out === false || $hold === 'coin')) {
            self::move($order, 'pending', $said.' '.__('The order waits for its payment again.', 'orboni-for-easy-digital-downloads'));
        } else {
            edd_insert_payment_note($order_id, $said);
        }
        self::alert($order_id, 'vanished:'.$id.':'.$was, $said);
    }

    /**
     * Whether the order's current page has run out with nothing paid, as
     * Orboni shows it now, while the order waits for it: its gateway is
     * Orboni's, and the page expired by itself, not closed by hand. Null
     * when money is on that page: the order follows it.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $session  one of its pages, as just read
     * @param  array<string, mixed>|null  $page  set to the current page, as read
     * @return bool|null
     *
     * @throws RuntimeException when that page could not be read
     */
    private static function ran_out($order, array $session, &$page = null)
    {
        $order_id = (int) $order->id;
        $current = (string) edd_get_order_meta($order_id, Orboni_EDD_Gateway::META_SESSION, true);
        if ($current === '' || $order->gateway !== Orboni_EDD_Gateway::ID) {
            return false;
        }
        $page = $current === (string) $session['id'] ? $session : (new Orboni_EDD_Api(Orboni_EDD_Gateway::secret_key()))->get_session($current);
        if (is_wp_error($page)) {
            if (Orboni_EDD_Api::not_found($page)) {
                return false;
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only written to the log.
            throw new RuntimeException('Its current session '.$current.' could not be read: '.$page->get_error_message());
        }
        if (self::has_money($page)) {
            return null;
        }

        return self::belongs($order_id, $page) && ($page['status'] ?? '') === 'expired' && empty($page['closed_at']);
    }

    /**
     * An order whose current page ran out with nothing paid is not abandoned
     * while a page with a coin chosen on it may still bring its payment: an
     * address was shown there, and a transfer sent from an exchange may not
     * be seen yet. That is the current page itself for an hour after its end
     * (COIN_SECONDS), or another of the order's pages while it is open and
     * for an hour after its end. Each end is the latest known: the one kept
     * (the current page's when it was made, a holding page's as last seen)
     * or Orboni's, and a page Orboni still shows open past its time ends no
     * sooner than a quarter of an hour on ({@see spare_end()}).
     *
     * The other pages are judged as this request read them: a read-back
     * reads them all, the oldest first, before the current one. Any other
     * request (the webhook's asks Orboni nothing more) leaves a page it has
     * not read to a read-back a minute on, and a read-back one it could not
     * read to the next, while Orboni could still complete a payment on the
     * current page.
     *
     * Held, the current page is judged again at its next read ({@see
     * META_HELD}), a read-back is set for when the hold ends, and a note says
     * so once a holding page.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $current  the order's current page, as just read: run out, nothing paid
     * @return string `coin` when a page with a coin chosen holds it, `unread` when only pages not read in this request
     *                do, an empty string when nothing holds it
     *
     * @throws Throwable when the hold could not be kept or its read-back set
     */
    private static function holds($order, array $current)
    {
        $order_id = (int) $order->id;
        $id = (string) ($current['id'] ?? '');
        wp_cache_delete($order_id, 'edd_order_meta');
        $kept = edd_get_order_meta($order_id, self::META_HELD, true);
        $by = is_array($kept) && is_array($kept['by'] ?? null) ? array_map('intval', $kept['by']) : [];

        $holders = [];
        $ends = max((int) edd_get_order_meta($order_id, self::META_EXPIRES, true), (int) ($current['expires_at'] ?? 0), (int) ($by[$id] ?? 0));
        if (self::coin_held($current, $ends)) {
            $holders[$id] = $ends;
        }
        $unread = false;
        foreach (array_slice(self::sessions($order_id), -self::PAGES_READ) as $other) {
            if ($other === $id) {
                continue;
            }
            if (! array_key_exists($other, self::$seen)) {
                $unread = true;

                continue;
            }
            $page = self::$seen[$other];
            if (! is_array($page) || ! self::belongs($order_id, $page)) {
                continue;
            }
            $end = max(self::spare_end($page), (int) ($by[$other] ?? 0));
            if (self::coin_held($page, $end)) {
                $holders[$other] = $end;
            }
        }
        $unread = $unread && $ends > time() - self::LATE_HOURS * HOUR_IN_SECONDS;

        if ($holders === [] && ! $unread) {
            if ($kept) {
                edd_delete_order_meta($order_id, self::META_HELD);
            }

            return '';
        }

        $look = [];
        foreach ($holders as $page => $end) {
            $look[] = self::spare_look($end);
            if (isset($by[$page])) {
                continue;
            }
            Orboni_EDD_Log::info(sprintf('Order %d: its session %s ran out unpaid, but a coin is chosen on session %s; the order is not abandoned until an hour after that page\'s end.', $order_id, $id, $page));
            edd_insert_payment_note($order_id, $page === $id
                ? sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('Its Orboni payment page %s ran out with nothing paid, but a coin was chosen on it, so the order is not abandoned yet: the buyer may have sent the payment from an exchange, which can take a while to be seen. If nothing arrives on it, the order is abandoned an hour after the page\'s end.', 'orboni-for-easy-digital-downloads'),
                    $page
                )
                : sprintf(
                    /* translators: %s: Orboni checkout session id */
                    __('Its newest Orboni payment page ran out with nothing paid, but a coin was chosen on its payment page %s, so the order is not abandoned yet: the buyer may be paying there, or have sent the payment from an exchange. If nothing arrives on it, the order is abandoned an hour after that page\'s end.', 'orboni-for-easy-digital-downloads'),
                    $page
                ));
        }
        if ($unread) {
            Orboni_EDD_Log::info(sprintf('Order %d: its session %s ran out unpaid; it is abandoned only once its other pages are read.', $order_id, $id));
            $look[] = time() + (self::$checking ? self::CHECK_AGAIN : 1) * MINUTE_IN_SECONDS;
        }
        edd_update_order_meta($order_id, self::META_HELD, ['page' => $id, 'by' => $holders + $by]);
        self::add_check($order_id, max(min($look), time() + MINUTE_IN_SECONDS));

        return $holders !== [] ? 'coin' : 'unread';
    }

    /**
     * Whether money once on the order's current page left the chain or was
     * never confirmed ({@see vanished()}). Money gone from an earlier page
     * says nothing of a payment the buyer sent to a newer one.
     */
    public static function money_gone($order_id)
    {
        $current = (string) edd_get_order_meta((int) $order_id, Orboni_EDD_Gateway::META_SESSION, true);
        $alerted = edd_get_order_meta((int) $order_id, self::META_ALERTED, true);
        foreach (is_array($alerted) ? $alerted : [] as $reason) {
            if ($current !== '' && strpos((string) $reason, 'vanished:'.$current.':') === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A page with a coin chosen on it and nothing paid that Orboni could
     * still complete a payment on, open, or ended (`$ends`) less than an hour
     * ago.
     *
     * @param  array<string, mixed>  $session
     */
    private static function coin_held(array $session, $ends)
    {
        return ! empty($session['payment']) && (string) ($session['payment_status'] ?? '') === 'unpaid'
            && empty($session['closed_at']) && empty($session['needs_review'])
            && (($session['status'] ?? '') === 'open' || (int) $ends + self::COIN_SECONDS > time());
    }

    /** The order's current page that a coin chosen held from being abandoned, to be judged again; an empty string when none. */
    private static function held_page($order_id)
    {
        $kept = edd_get_order_meta((int) $order_id, self::META_HELD, true);

        return is_array($kept) ? (string) ($kept['page'] ?? '') : '';
    }

    /** That page judged and nothing holds the order now: it is not judged again. */
    private static function let_go_held($order_id, $id)
    {
        if (self::held_page($order_id) === (string) $id) {
            edd_delete_order_meta((int) $order_id, self::META_HELD);
        }
    }

    /** Whether a payment on one of the order's pages is recorded as its payment now (not taken back). */
    public static function paid_here($order_id)
    {
        wp_cache_delete((int) $order_id, 'edd_order_meta');

        return (string) edd_get_order_meta((int) $order_id, self::META_STEP, true) === self::PAID
            && (string) edd_get_order_meta((int) $order_id, self::META_PAID_BY, true) !== '';
    }

    /** Whether money was seen on one of the order's pages: recorded once, or on its way, held or part paid as last applied. */
    public static function money_seen($order_id)
    {
        if ((string) edd_get_order_meta((int) $order_id, self::META_PAID_BY, true) !== '') {
            return true;
        }
        foreach (self::states((int) $order_id) as $state) {
            if (self::has_money(['payment_status' => explode(':', (string) $state)[1] ?? ''])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Abandoned by this plugin, its page having run out with nothing paid:
     * its pages are left as they are, so a late payment still completes it.
     *
     * @param  Order  $order
     *
     * @throws RuntimeException when Easy Digital Downloads did not change it
     */
    private static function abandon($order, $note)
    {
        self::$running_out = (int) $order->id;
        try {
            self::move($order, 'abandoned', $note);
        } finally {
            self::$running_out = 0;
        }
    }

    /**
     * This order's session: made for it by this store. The webhook checks
     * the same before reading anything back, and a session read back is
     * checked again here. The order's gateway is not: a buyer who went back
     * and chose another may still pay this page.
     *
     * @param  array<string, mixed>  $session
     */
    private static function belongs($order_id, array $session)
    {
        return in_array((string) ($session['id'] ?? ''), self::sessions($order_id), true)
            && (string) ($session['client_reference_id'] ?? '') === (string) $order_id
            && Orboni_EDD_Gateway::is_site(((array) ($session['metadata'] ?? []))['edd_site'] ?? '');
    }

    /**
     * A page of this order that nobody may be paying, as Orboni shows it
     * now: open, nothing paid, within its time, and no coin chosen on it. A
     * coin chosen means an address was shown, and the buyer may have sent
     * to it from an exchange; Orboni's page chooses the coin by itself when
     * it offers only one.
     *
     * @param  array<string, mixed>|null  $session
     */
    public static function untouched($order_id, $session)
    {
        return is_array($session) && self::belongs((int) $order_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && (int) ($session['expires_at'] ?? 0) > time()
            && array_key_exists('payment', $session) && $session['payment'] === null;
    }

    /**
     * The back link left this page open for the coin chosen on it: true the
     * first time, so its note is written once however often the buyer
     * comes back by it.
     */
    public static function spare($order_id, $session_id)
    {
        $order_id = (int) $order_id;
        wp_cache_delete($order_id, 'edd_order_meta');
        $spared = edd_get_order_meta($order_id, self::META_SPARED, true);
        $spared = is_array($spared) ? array_values(array_filter($spared, 'is_string')) : [];
        if (in_array((string) $session_id, $spared, true)) {
            return false;
        }
        $spared[] = (string) $session_id;
        edd_update_order_meta($order_id, self::META_SPARED, array_slice($spared, -self::PAGES_READ));

        return true;
    }

    /**
     * A page of this order, open with nothing paid, with a coin chosen on
     * it: the buyer may be paying it.
     *
     * @param  array<string, mixed>|null  $session
     */
    public static function picking($order_id, $session)
    {
        return is_array($session) && self::belongs((int) $order_id, $session)
            && ($session['status'] ?? '') === 'open' && ($session['payment_status'] ?? '') === 'unpaid'
            && ! empty($session['payment']);
    }

    /**
     * Paid in full.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $session
     * @return bool false when the state is kept already
     *
     * @throws RuntimeException when Easy Digital Downloads did not do a step
     */
    private static function complete($order, array $session)
    {
        $order_id = (int) $order->id;
        $asked = (int) ($session['amount_total'] ?? 0);
        $asked_in = strtoupper((string) ($session['currency'] ?? ''));
        $currency = strtoupper((string) $order->currency);
        $due = Orboni_EDD_Gateway::minor((float) $order->total, $currency);

        // The buyer took the order up again with a dearer cart after this page was opened.
        if ($asked_in !== $currency || $asked < $due) {
            self::move($order, 'on_hold', sprintf(
                /* translators: 1: the amount the session asked, with its currency, 2: the order's total, with its currency */
                __('Orboni completed a payment of %1$s, but this order now totals %2$s. Check the order before giving access.', 'orboni-for-easy-digital-downloads'),
                Orboni_EDD_Gateway::format_minor($asked, $asked_in),
                Orboni_EDD_Gateway::format_minor($due, $currency)
            ));

            return true;
        }

        self::pay($order_id, $session);

        return false;
    }

    /**
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when Easy Digital Downloads did not do a step
     */
    private static function pay($order_id, array $session)
    {
        if (self::paid_by($order_id) !== '') {
            // In place of another page, whose money is gone: with only the step saved, this one would look like a second payment.
            self::keep($order_id, self::META_PAID_BY, (string) $session['id']);
        }
        self::keep($order_id, self::META_STEP, self::PAYING);
        self::keep($order_id, self::META_PAID_BY, (string) $session['id']);
        edd_insert_payment_note($order_id, self::paid_note($session));
        self::grant($order_id, $session);
    }

    /** Whether the session is the order's transaction, as Easy Digital Downloads keeps it, past its filter. */
    private static function recorded($order_id, $id)
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Easy Digital Downloads' own filter.
        return self::transaction($order_id) === (string) apply_filters('edd_set_payment_transaction_id', $id, $order_id);
    }

    /**
     * What is left of a paid order, each read back: its transaction, its
     * status (on which Easy Digital Downloads runs its purchase actions),
     * its items (which unlock the files) and those actions, whichever of
     * them were not done. Actions that began are not run again, since what
     * they had done would be done twice: when another plugin stops them,
     * the receipt, which comes after them, is sent and a note tells the
     * store.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function grant($order_id, array $session)
    {
        $id = (string) $session['id'];
        $order = self::fresh($order_id);
        if ($order && ! self::recorded($order_id, $id)) {
            if ($order->gateway !== Orboni_EDD_Gateway::ID) {
                // The buyer chose another after this page was opened, then paid here.
                edd_update_order($order_id, ['gateway' => Orboni_EDD_Gateway::ID]);
            }
            edd_set_payment_transaction_id($order_id, $id);
            if (! self::recorded($order_id, $id)) {
                throw new RuntimeException('Easy Digital Downloads did not save the order\'s transaction.');
            }
        }

        self::through_actions($order_id, static function () use ($order_id) {
            self::set_status($order_id, 'complete');
        });
        $order = self::set_status($order_id, 'complete');
        self::set_items($order_id, 'complete', static function ($status) {
            return ! in_array($status, ['complete', 'refunded', 'partially_refunded'], true);
        });

        if ($order->type === 'sale') {
            // It did not get to its purchase actions.
            if (empty($order->date_completed) && self::actions($order_id) === '') {
                self::through_actions($order_id, static function () use ($order_id) {
                    edd_complete_purchase($order_id, 'complete', 'pending');
                });
                $order = self::fresh($order_id);
            }
            // Nor to the date it saves between them, which stops it running them again.
            if ($order && empty($order->date_completed) && self::actions($order_id) !== '') {
                $date = EDD()->utils->date()->format('mysql');
                edd_update_order($order_id, ['date_completed' => $date, 'date_refundable' => edd_get_refund_date($date) ?: '']);
                $order = self::fresh($order_id);
            }
            if (! $order || empty($order->date_completed)) {
                throw new RuntimeException('Easy Digital Downloads did not finish the purchase.');
            }
        }
        if (self::actions($order_id) === self::BEGUN) {
            self::after_stopped_actions($order);
        }

        self::settle($order_id, self::PAID, $session);
        Orboni_EDD_Log::info(sprintf('Order %d: paid by session %s.', $order_id, $id));
    }

    /** Easy Digital Downloads' purchase actions: an empty string, BEGUN or DONE. */
    private static function actions($order_id)
    {
        return (string) edd_get_order_meta($order_id, self::META_ACTIONS, true);
    }

    /**
     * A step that may run the purchase actions, where another plugin may
     * fail. Once they have begun, that is logged and what is left is done
     * here and now: Easy Digital Downloads' delayed actions are due in half
     * a minute, and send no receipt without the step after the failure.
     *
     * @throws Throwable what stopped it before they began
     */
    private static function through_actions($order_id, callable $step)
    {
        try {
            $step();
        } catch (Throwable $e) {
            wp_cache_delete($order_id, 'edd_order_meta');
            if (self::actions($order_id) !== self::BEGUN) {
                throw $e;
            }
            Orboni_EDD_Log::error(sprintf('Order %d: another plugin stopped its purchase actions: %s', $order_id, $e->getMessage()));
        }
    }

    /**
     * Easy Digital Downloads' own last steps of a purchase, after its
     * actions stopped before their end: the receipt, unless the store has
     * switched it off by unhooking it, and what is left for later. Once.
     *
     * @param  Order  $order
     *
     * @throws RuntimeException when that was not saved
     */
    private static function after_stopped_actions($order)
    {
        $order_id = (int) $order->id;
        self::keep($order_id, self::META_ACTIONS, self::DONE);
        edd_insert_payment_note($order_id, __('Another plugin, or the server, stopped this purchase before all its actions had run. They are not run again, so that nothing is done twice: check that the buyer has the receipt, and what your other plugins add to a purchase, such as a licence key.', 'orboni-for-easy-digital-downloads'));
        Orboni_EDD_Log::error(sprintf('Order %d: its purchase actions stopped before their end.', $order_id));

        if (has_action('edd_complete_purchase', 'edd_trigger_purchase_receipt') !== false) {
            edd_trigger_purchase_receipt($order_id, edd_get_payment($order_id), edd_get_customer($order->customer_id));
        }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Easy Digital Downloads' own: the receipt and what else it leaves for later, once.
        do_action('edd_after_payment_scheduled_actions', $order_id, false);
    }

    /**
     * What is left of taking a paid order back, each read back: On Hold, and
     * its items, whose files Easy Digital Downloads gives by their own
     * status.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when one of them is still not done
     */
    private static function take_back($order_id, array $session)
    {
        self::set_status($order_id, 'on_hold');
        self::set_items($order_id, 'on_hold', static function ($status) {
            return in_array($status, edd_get_deliverable_order_item_statuses(), true);
        });

        self::settle($order_id, self::REVERSED_STEP, $session);
    }

    /** @return Order with that status in the database @throws RuntimeException when it has another */
    private static function set_status($order_id, $status)
    {
        $order = self::fresh($order_id);
        if ($order && $order->status !== $status) {
            edd_update_order_status($order_id, $status);
            $order = self::fresh($order_id);
        }
        if (! $order || $order->status !== $status) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only written to the log.
            throw new RuntimeException('Easy Digital Downloads did not change the order to '.$status.'.');
        }

        return $order;
    }

    /**
     * The order's items Easy Digital Downloads did not change with it.
     *
     * @param  callable(string): bool  $left  whether an item of that status is one
     *
     * @throws RuntimeException when one is still left
     */
    private static function set_items($order_id, $status, callable $left)
    {
        foreach (array_filter(self::items($order_id), $left) as $item_id => $was) {
            edd_update_order_item($item_id, ['status' => $status]);
        }
        if (array_filter(self::items($order_id), $left) !== []) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- only written to the log.
            throw new RuntimeException('Easy Digital Downloads did not change the order\'s items to '.$status.'.');
        }
    }

    /**
     * Paid, or taken back, all of it: read again for two days.
     *
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when the step was not saved
     */
    private static function settle($order_id, $step, array $session)
    {
        self::keep($order_id, self::META_STEP, $step);
        self::set_state($order_id, $session);
        if ($step === self::PAID) {
            // Completed by hand earlier, its status does not change now.
            self::close_later($order_id, 'paid');
        }
        self::schedule_at($order_id, array_map(static function ($minutes) {
            return time() + $minutes * MINUTE_IN_SECONDS;
        }, self::CHECK_AFTER_PAID));
    }

    /**
     * How far the order's payment got. One paid before 1.0.2 has no step:
     * what it shows tells, and an empty string is an order its admins moved.
     *
     * @param  Order  $order
     */
    private static function step($order, $paid_by)
    {
        $step = (string) edd_get_order_meta($order->id, self::META_STEP, true);
        if ($step !== '') {
            return $step;
        }
        if (Orboni_EDD_Gateway::is_paid_status($order->status)) {
            return self::PAID;
        }
        if ((self::states((int) $order->id)[$paid_by] ?? '') === 'complete:paid') {
            return empty($order->date_completed) ? self::PAYING : '';
        }

        return $order->status === 'on_hold' ? self::REVERSED_STEP : '';
    }

    /**
     * An order one of its sessions paid: the rest of a step that failed, its
     * money gone or back, and money on another page.
     *
     * @param  Order  $order
     * @param  string  $paid_by  the session that paid it
     * @param  array<string, mixed>  $session
     *
     * @throws RuntimeException when Easy Digital Downloads did not do a step
     */
    private static function follow($order, $paid_by, array $session, $event)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $state = self::state($session);
        $paid_here = $state === 'complete:paid';
        $new = (self::states($order_id)[$id] ?? '') !== $state;

        $status = (string) $order->status;
        $step = self::step($order, $paid_by);

        if ($id !== $paid_by && $paid_here && $new) {
            if ($step === self::REVERSING) {
                throw new RuntimeException('Its first payment, which left the chain, is still being taken back.');
            }
            if ($step === self::REVERSED_STEP && $status === 'on_hold' && self::recorded($order_id, $paid_by)) {
                // The money that paid it first is gone: this pays it now.
                if (self::complete($order, $session)) {
                    self::set_state($order_id, $session);
                }

                return;
            }
        }

        // Paid by another page or, while this payment could not be recorded, through another gateway.
        if ($id !== $paid_by
            || ($step === self::PAYING && Orboni_EDD_Gateway::is_paid_status($status) && ! self::recorded($order_id, $id)
                && ($order->gateway !== Orboni_EDD_Gateway::ID || self::transaction($order_id) !== ''))) {
            if ($paid_here && $new) {
                self::paid_twice($order_id, $session);
                self::set_state($order_id, $session);
            } elseif ($id !== $paid_by && $new) {
                self::money_elsewhere($order, $session, $paid_by);
            }

            return;
        }

        $left = ! $paid_here && ($event === self::REVERSED || ($session['review_reason'] ?? '') === 'reversed');
        $grant = $paid_here && in_array($step, [self::PAYING, self::REVERSING, self::REVERSED_STEP], true);
        $take_back = ! $paid_here && ($step === self::REVERSING || ($left && in_array($step, [self::PAYING, self::PAID], true)));
        // Refunded, revoked or moved elsewhere by an admin meanwhile: theirs.
        $ours = $step !== '' && ($status === 'complete'
            || ($step === self::PAYING && ! Orboni_EDD_Gateway::is_paid_status($status))
            || (in_array($step, [self::REVERSING, self::REVERSED_STEP], true) && $status === 'on_hold'));

        if (! $ours) {
            // Money that came back, or left, is said, before anyone sends back what never came.
            if ($grant && $new) {
                edd_insert_payment_note($order_id, sprintf(
                    /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Refunded" */
                    __('Orboni shows session %1$s paid in full (%2$s received), but this order is %3$s. It was left as it is.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    self::money($session, 'amount_received'),
                    edd_get_payment_status_label($status)
                ));
                self::set_state($order_id, $session);
            } elseif ($left && $new) {
                edd_insert_payment_note($order_id, sprintf(
                    /* translators: %s: the amount still counted as received, with its currency */
                    __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. The order was left as it is.', 'orboni-for-easy-digital-downloads'),
                    self::money($session, 'amount_received')
                ));
                self::set_state($order_id, $session);
                Orboni_EDD_Log::error(sprintf('Order %d: payment reversed on session %s, the order left as it is.', $order_id, $id));
            }
        } elseif ($grant) {
            if ($step !== self::PAYING) {
                edd_insert_payment_note($order_id, self::recorded($order_id, $id) ? sprintf(
                    /* translators: %s: Orboni session id */
                    __('Orboni shows session %s paid in full again: the order is completed again.', 'orboni-for-easy-digital-downloads'),
                    $id
                ) : self::paid_note($session));
            }
            self::keep($order_id, self::META_STEP, self::PAYING);
            self::grant($order_id, $session);
        } elseif ($take_back) {
            if ($step !== self::REVERSING) {
                edd_insert_payment_note($order_id, sprintf(
                    /* translators: %s: the amount still counted as received, with its currency */
                    __('Orboni reports that money which paid this order left the chain (a reorganisation or a double spend); %s still counts as received. Access is paused until the Orboni dashboard shows it paid again.', 'orboni-for-easy-digital-downloads'),
                    self::money($session, 'amount_received')
                ));
                Orboni_EDD_Log::error(sprintf('Order %d: payment reversed on session %s.', $order_id, $id));
            }
            self::keep($order_id, self::META_STEP, self::REVERSING);
            self::take_back($order_id, $session);
        }

        if ($event === self::EXTRA) {
            $text = sprintf(
                /* translators: %s: the amount received in all, with its currency */
                __('More money arrived after this order was paid: %s received in all. Orboni does not complete an order twice; send the difference back from your wallet if the buyer asks.', 'orboni-for-easy-digital-downloads'),
                self::money($session, 'amount_received')
            );
            edd_insert_payment_note($order_id, $text);
            self::alert($order_id, 'extra:'.$id, $text);
        }
    }

    /**
     * The order was paid, and this page as well: the buyer paid twice.
     *
     * @param  array<string, mixed>  $session
     */
    private static function paid_twice($order_id, array $session)
    {
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency */
            __('This order was already paid, and a second payment page (%1$s) was paid as well: %2$s. Send it back to the buyer from your wallet.', 'orboni-for-easy-digital-downloads'),
            (string) $session['id'],
            self::money($session, 'amount_received')
        );
        edd_insert_payment_note($order_id, $text);
        Orboni_EDD_Log::error(sprintf('Order %d: paid twice, again by session %s.', $order_id, $session['id']));
        self::alert($order_id, 'paid_twice:'.$session['id'], $text);
    }

    /**
     * Money on its way, held for review, or part of a payment, on a page of
     * an order that no page is paying now (paid by another page, another
     * gateway or by hand; taken back after its money left the chain;
     * refunded, revoked or in the trash): a note, once a page and kind, and
     * one email when something is to be done. A payment in full on that page
     * that would still be recorded as the order's payment (one completed by
     * hand with no transaction, or taken back) is said as such: part of it
     * on a page still open is asked for in full there, and nothing is to be
     * sent back yet. When that money then leaves the chain or never
     * confirms, a note says so, with one email, and how the order stands.
     * What completes is left to its own handling: "paid as well", or the
     * order's payment. The page's state is kept, whatever it is.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $session
     * @param  string  $paid_by  the page that paid it, or an empty string
     *
     * @throws RuntimeException when its transaction could not be read
     */
    private static function money_elsewhere($order, array $session, $paid_by)
    {
        $order_id = (int) $order->id;
        $id = (string) $session['id'];
        $payment = (string) ($session['payment_status'] ?? '');
        $waits = self::paid_by_page($order, $paid_by);
        [$was_status, $was_payment] = explode(':', (string) (self::states($order_id)[$id] ?? '')) + ['', ''];
        if ($payment === 'unpaid' && self::has_money(['payment_status' => $was_payment])) {
            // What was on that page left the chain or never confirmed: said, and nothing more to look for there.
            if (! $waits) {
                $then = __('This order does not wait for it: nothing is to be sent back for it.', 'orboni-for-easy-digital-downloads');
            } elseif ($order->status === 'on_hold') {
                // Taken back after the money that paid it left the chain: it waits again.
                $then = __('The order still waits for its payment.', 'orboni-for-easy-digital-downloads');
            } else {
                $then = __('Nothing was recorded for it on this order.', 'orboni-for-easy-digital-downloads');
            }
            $said = self::vanished_text($id).' '.$then;
            edd_insert_payment_note($order_id, $said);
            self::alert($order_id, 'vanished:'.$id.':'.$was_payment, $said);
        }
        // Refunded, revoked or in the trash: an order nobody is to be paid for any more.
        $done = in_array($order->status, ['refunded', 'revoked', 'trash'], true);
        $kind = static function ($status, $payment) use ($waits) {
            if ($payment === 'processing' || $payment === 'held') {
                return $payment;
            }

            return $payment === 'partially_paid' ? ($status === 'open' && $waits ? 'asks' : 'back') : '';
        };
        $now = $kind((string) ($session['status'] ?? ''), $payment);
        // Said once a kind: part paid while the page was open, then when it closed, is said again only when it changes what to do.
        if ($now !== '' && $kind($was_status, $was_payment) !== $now) {
            $label = self::status_words($order->status);
            if ($now === 'processing') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed" */
                    __('A payment is on its way to Orboni payment page %1$s of this order, which is %2$s.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    $label
                ).' '.($waits
                    ? __('Once it is final, it is recorded as this order\'s payment.', 'orboni-for-easy-digital-downloads')
                    : __('It does not pay this order: once it is final, a note here says so.', 'orboni-for-easy-digital-downloads'));
            } elseif ($now === 'held' && $waits) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "On Hold", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. Accepted there, it is recorded as this order\'s payment.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held' && $done) {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Refunded", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. This order no longer waits for a payment: decide there, and send it back to the buyer from your wallet.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'held') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed", 3: the amount received, with its currency */
                    __('Money arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s, held for your review in the Orboni dashboard. Decide there, and send it back to the buyer from your wallet if they paid twice.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    $label,
                    self::money($session, 'amount_received')
                );
            } elseif ($now === 'asks') {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s of %4$s. The page asks the buyer for the rest, and a payment in full there is recorded as this order\'s payment: nothing is to be sent back yet.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            } else {
                $text = sprintf(
                    /* translators: 1: Orboni checkout session id, 2: the order's status, e.g. "Completed", 3: the amount received, 4: the amount due, each with its currency */
                    __('Part of a payment arrived on Orboni payment page %1$s of this order, which is %2$s: %3$s of %4$s. It does not pay this order: send it back to the buyer from your wallet.', 'orboni-for-easy-digital-downloads'),
                    $id,
                    $label,
                    self::money($session, 'amount_received'),
                    self::money($session, 'amount_due')
                );
            }
            edd_insert_payment_note($order_id, $text);
            Orboni_EDD_Log::error(sprintf('Order %d: money %s on session %s of an order no page pays now.', $order_id, $payment, $id));
            // Money to settle: on its way is emailed only if it then vanishes (above) or lands.
            if ($now === 'back' || $now === 'held') {
                self::alert($order_id, 'elsewhere:'.$id.':'.$now, $text);
            }
        }
        self::set_state($order_id, $session);
    }

    /**
     * A payment in full on the page of an order in the trash that no page
     * paid: the order is left as it is, with a note and one email.
     *
     * @param  Order  $order
     * @param  array<string, mixed>  $session
     */
    private static function left_alone($order, array $session)
    {
        $order_id = (int) $order->id;
        $text = sprintf(
            /* translators: 1: Orboni session id, 2: the amount received, with its currency, 3: the order's status, e.g. "Trash" */
            __('Orboni shows session %1$s paid in full (%2$s received), but this order is %3$s. It was left as it is: send the money back to the buyer from your wallet, or record the payment by hand.', 'orboni-for-easy-digital-downloads'),
            (string) $session['id'],
            self::money($session, 'amount_received'),
            self::status_words($order->status)
        );
        edd_insert_payment_note($order_id, $text);
        Orboni_EDD_Log::error(sprintf('Order %d: paid on session %s while %s.', $order_id, $session['id'], $order->status));
        self::alert($order_id, 'alone:'.$session['id'], $text);
    }

    /** An order's status as a note says it: "Refunded", "in the trash" (Easy Digital Downloads has no label for the trash). */
    private static function status_words($status)
    {
        return (string) $status === 'trash' ? __('in the trash', 'orboni-for-easy-digital-downloads') : edd_get_payment_status_label((string) $status);
    }

    /** What is said when money a page had is no longer on the chain, or never confirmed. */
    private static function vanished_text($id)
    {
        return sprintf(
            /* translators: %s: Orboni checkout session id */
            __('The money that was on its way to Orboni payment page %s, or that arrived on it, is no longer on the chain, or was never confirmed: nothing is paid on that page now.', 'orboni-for-easy-digital-downloads'),
            $id
        );
    }

    /**
     * Whether a payment in full on another of the order's pages would still
     * be recorded as its payment: an order completed by hand with no
     * transaction ({@see apply()}), or one taken back after the money that
     * paid it left the chain ({@see follow()}).
     *
     * @param  Order  $order
     * @param  string  $paid_by  the page that paid it, or an empty string
     *
     * @throws RuntimeException when its transaction could not be read
     */
    private static function paid_by_page($order, $paid_by)
    {
        $order_id = (int) $order->id;
        if ($paid_by === '') {
            return $order->status === 'complete' && $order->gateway === Orboni_EDD_Gateway::ID && self::transaction($order_id) === '';
        }

        return $order->status === 'on_hold' && in_array(self::step($order, $paid_by), [self::REVERSING, self::REVERSED_STEP], true) && self::recorded($order_id, $paid_by);
    }

    /**
     * The order's status, if it changes, then a note.
     *
     * @param  Order  $order
     *
     * @throws RuntimeException when Easy Digital Downloads did not change it
     */
    private static function move($order, $status, $note)
    {
        self::set_status((int) $order->id, $status);
        edd_insert_payment_note($order->id, $note);
    }

    /** "Paid with 25.00 USDT on TRON (25.00 USD) through Orboni, session cs_live_…." @param  array<string, mixed>  $session */
    private static function paid_note(array $session)
    {
        $payment = is_array($session['payment'] ?? null) ? $session['payment'] : [];
        $test = empty($session['livemode']) ? ' '.__('(test payment)', 'orboni-for-easy-digital-downloads') : '';
        $late = ! empty($session['paid_late']) ? ' '.__('It arrived after the payment page expired.', 'orboni-for-easy-digital-downloads') : '';

        if (isset($payment['coin'], $payment['amount'])) {
            return sprintf(
                /* translators: 1: coin amount, 2: coin, 3: network, 4: the amount it counted for, with its currency, 5: session id */
                __('Paid with %1$s %2$s on %3$s (%4$s) through Orboni, session %5$s.', 'orboni-for-easy-digital-downloads'),
                (string) $payment['amount'],
                (string) $payment['coin'],
                self::CHAIN_NAMES[(string) ($payment['chain'] ?? '')] ?? ucfirst((string) ($payment['chain'] ?? '')),
                self::money($session, 'amount_received'),
                (string) $session['id']
            ).$test.$late;
        }

        return sprintf(
            /* translators: 1: the amount, with its currency, 2: session id */
            __('Paid %1$s through Orboni, session %2$s.', 'orboni-for-easy-digital-downloads'),
            self::money($session, 'amount_received'),
            (string) $session['id']
        ).$test.$late;
    }

    /**
     * One of the session's decimal amounts with its currency: "25.00 EUR", "1500 JPY".
     *
     * @param  array<string, mixed>  $session
     */
    private static function money(array $session, $field)
    {
        $currency = strtoupper((string) ($session['currency'] ?? 'usd'));

        return number_format((float) ($session[$field] ?? 0), Orboni_EDD_Gateway::decimals($currency), '.', '').' '.$currency;
    }
}
