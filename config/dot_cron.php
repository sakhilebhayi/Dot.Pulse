<?php

// Owner order 2026-11-27: until the whole Dot ecosystem is built, the shared host runs only scheduled work that
// sends email and notifications (plus queue workers that deliver queued mail and the heartbeats the watchdogs
// read). Everything else, nightly backups included, is paused. Restart: DOT_CRON_ESSENTIAL_ONLY=false, then
// `php artisan config:cache`. See App\Support\EssentialCron and `php artisan dot:cron-status`.
return [
    'essential_only' => (bool) env('DOT_CRON_ESSENTIAL_ONLY', true),

    // Kept on every platform: queue workers deliver queued email and notifications; heartbeats keep the
    // scheduler watchdogs quiet.
    'always' => [
        'queue:work',
        'heartbeat',
    ],

    // This platform's scheduled jobs that send email or notifications (matched against the command or name).
    // tests/Feature/EssentialCronTest.php holds the map of every scheduled command to whether it sends: a new job
    // fails that test until someone decides, and every job that sends must be listed here.
    //
    // - pulse:digest       the opt-in summary email. While pulse:match is paused (below), each digest run first
    //                      recomputes the matches of the people it is about to write to (bounded, idempotent, same
    //                      Matcher checks; config/pulse.php digest.refresh_*), so a digest carries real, current matches
    //                      without the ten-minute matcher running for everyone.
    // - pulse:expire       tells page owners their hiring signal lapsed.
    // - pulse:lines:sweep  tells senders a request closed unanswered and both sides a quote expired. Its other work is
    //                      safe to run with it: open doors past their closing time lapse, and blind reviews past their
    //                      blind period are revealed (both are what the person was promised when they posted).
    //
    // Paused while essential_only is on (they send nothing):
    // - pulse:match           matching for everyone every ten minutes (the digest refreshes its own people, above).
    // - pulse:index           search index upkeep.
    // - pulse:publish-metrics the daily aggregate snapshot for Dot.Analytics.
    // - pulse:sweep-pending   OWNER DECISION (audit M-04/O-06): while paused, a post whose moderation job was lost stays
    //                         pending, hidden from everyone. Add 'pulse:sweep-pending' here to run it again.
    // - pulse:retention       OWNER DECISION (audit D-03/O-06): while paused, nothing ages out, although the retention
    //                         policy (docs/programme/R41_PRIVACY.md) says it does. Add 'pulse:retention' here to run it.
    'essential' => [
        'pulse:digest',
        'pulse:expire',
        'pulse:lines:sweep',
        // Digital office, O5: tells each company's InfoDot office who is waiting on it (it notifies people there).
        'pulse:report-activity',
    ],
];
