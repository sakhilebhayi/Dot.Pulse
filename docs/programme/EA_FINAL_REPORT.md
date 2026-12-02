# Enterprise readiness audit: final report (Dot.Pulse)

**Brief:** `~/Dot/briefs/ENTERPRISE_READINESS_AUDIT.md` (owner, 2026-11-26). Baseline: `docs/programme/EA_ENTERPRISE_AUDIT.md` (EA-0, 2026-12-01).

This repository is public. Exploit detail is kept in the owner's private audit folder, and this report describes findings at the level of what was
wrong and what was done.

## 1. Executive summary

| | |
| --- | --- |
| Independent re-score (EA-7, `38ad740`) | **7.8 / 10**, scored by three reviewers who had not seen this report or any earlier audit note |
| After the re-score | The findings code can close are fixed and retested in the EA-8 PR. Not re-scored again |
| Target | 9.5 to 10. **Not reached**, and not claimed |

No Critical is open. The reviewers could not break the application layer: ownership and tenant checks held on lines, needs, business pages, media,
operator and moderation as another user; Livewire ids are locked or re-authorised; uploads (SVG, HTML, a PNG with PHP appended, a PHP-named file) were
refused or re-encoded; unsigned requests to the signed routes were refused; the privacy export held nothing of anyone else's; `composer audit` and
`npm audit --omit=dev` are clean. A rendered crawl of 34 routes in six variants (204 renders, axe WCAG 2.2 A/AA) found one serious violation.

**Why the target is not reached.**

1. **Scheduled protection is off by default (S-1, O-1, O-3).** `DOT_CRON_ESSENTIAL_ONLY` defaults to true, which skips the privacy retention job, the
   pending-post sweep, indexing, matching and the metrics job, and no scheduled backup runs. Restore points sit on the same host with no restore drill.
2. **The production database engine is unconfirmed (O-2)** and nothing outside the host watches `/up` (O-4).
3. **Email (6.6) and functional correctness (7.3) were the weakest areas:** duplicate lines under simultaneous knocks, system mail never sent by default,
   a summary-off setting that silently dropped email, and conversation email that went quiet after the first message. All fixed here; not re-scored.
4. **Code quality (7.7):** no static analysis in the repository, no `strict_types`, very large classes, a legacy stylesheet that remaps old classes.

## 2. Phases delivered

| Phase | PR | What it closed |
| --- | --- | --- |
| EA-0 audit and plan | earlier | Baseline, findings register, plan |
| EA-1 to EA-4 | earlier | Security and integrity, privacy and data lifecycle (EA-2, #64: deleting an account keeps other people's records), performance |
| EA-5 UX and accessibility | #65 | Match reasons never hidden, 44 px controls on phones, tab name in each Me page's H1, the person beside the brand on the Floor, a type-ramp token set, moderation listings filter/search/paging, axe-core as a CI gate |
| EA-7 independent re-score | n/a | Three fresh reviewers on `38ad740` |
| EA-8 fixes from the re-score | this PR | See section 4 |

## 3. Final scorecard

Scores are the independent reviewers' scores on `38ad740`. The EA-8 fixes landed after scoring and are not credited.

| Area | Weight | Final | Reviewer | Evidence |
| --- | ---: | ---: | --- | --- |
| Security and data protection | 20% | **7.9** | Security and operations | No break found at the application layer; deducted for unpinned hosts, a typed-phrase step-up under the `log` mailer, a public Actions log of the server log, an origin check that accepts same-site with no Origin, a fail-open entitlement check |
| Functional correctness | 15% | **7.3** | Functional | Accept, decline and close safe; a double knock made two lines; outcome propose and dispute could race a confirm; erasure rewrote words inside other people's notifications |
| UX/UI quality | 15% | **8.6** | UX and code | Clear hierarchy, honest states, no overflow at 320 px; a stale README, a phone bar lit on drawer places, clipped phone content with no cue |
| Accessibility | 10% | **9.0** | UX and code | Native dialogs with focus trap and return, live regions, reduced motion; one account-button name mismatch, 2.62:1 control borders on two controls |
| Email and notifications | 10% | **6.6** | Functional | System mail never sent, daily setting without the summary dropped Lines email, coalescing silenced email, no bounce handling |
| Performance and scalability | 10% | **7.9** | Functional | Floor 36 to 167 ms, notifications 21 ms at 30,000 rows, six parallel writers with no lock error, no bad plan without statistics; search is a full scan, matching fan-out is uncapped |
| Code quality and architecture | 10% | **7.7** | UX and code | Suite 2,063 passing, Pint clean; no static analysis, no `strict_types`, very large classes, dead legacy views |
| Infrastructure and operations | 10% | **7.3** | Security and operations | Pinned deploys, health probes; no scheduled backup, same-host restore points, essential-only cron, no outside monitor |
| **Weighted total** | 100% | **7.8** | | |

## 4. Findings from the re-score, and what happened

| ID | Sev | Finding | Status |
| --- | --- | --- | --- |
| F-1 | High | Four simultaneous knocks made two lines, each spending budget and sending a notice | **Fixed**: the existing-line check is repeated inside the write transaction (they begin IMMEDIATE); the loser gets the winner's line and sends nothing. Same for opening a direct message. Test added |
| F-2 | High | System mail (a listing held or removed, a report decided) was never emailed; the settings page said it was | **Fixed**: system mail is always emailed. Test added |
| F-3 | Medium | Erasure replaced a name as a substring inside other people's notifications ("Algorithm" became broken) | **Fixed**: whole-name match only; the LIKE is a wide first filter. Test added. The scan still runs inside the erase transaction |
| F-4 | Medium | Daily or weekly email with the summary off dropped Lines and outcome email without saying so | **Fixed by saying so**: the settings page states it in place. Behaviour unchanged by design. Test added |
| F-5 | Medium | A message folded into an unread notice stopped all further email until it was read | **Fixed**: a fold emails again once the last email is an hour old. Test added |
| F-9 | Medium | Outcome propose and dispute overwrote state without a conditional check | **Fixed**: both re-read and write under the same write lock |
| F-13 | Low | Digest send stamped `last_digest_at` after sending, so overlapping runs could double-send | **Fixed**: a compare-and-set claim before sending, given back if the send fails. Test added |
| S-2 | Medium | Generated URLs follow the Host header (reset-link poisoning) | **Fixed**: the site answers only for `APP_URL`'s host plus `TRUSTED_HOSTS`. Read through `config()` so it survives a cached configuration. **Owner:** list any second host name (www) in `TRUSTED_HOSTS` before deploying, or it answers 400 |
| S-4 | Medium | `server-logs.yml` printed the production log into a public Actions log | **Fixed**: output is scrubbed of emails, IP addresses and anything after a token, secret, password or key |
| S-7 | Low | `composer audit` was report-only in CI | **Fixed**: it fails the run (the lock file is clean) |
| U-2 | Medium | The phone bottom bar lit Floor on Moderation and Operator | **Fixed**: places that live in the drawer light no verb, as in the rail |
| U-1, C-7 | Medium/Low | README described a general social network on Tailwind CDN and PostgreSQL | **Fixed** |
| C-3 | Medium | `navigation-menu.blade.php` referenced nowhere | **Fixed**: removed |
| A-1 | Medium | The account button's accessible name leaves out its visible initials | **Open, upstream**: the component is a shared dot-ui file (a drift test blocks a local edit). Change it in dot-ui and sync |
| S-1, O-1, O-3 | High/Med | Retention, backup and five more scheduled jobs are paused by essential-only cron; no scheduled backup | **Owner**: cron scope, an off-host copy and a restore drill |
| O-2, O-4 | Medium | Production database engine unconfirmed; no outside monitor of `/up` | **Owner** |
| S-3 | Medium | Export and erase step-up is a typed phrase when the mailer is `log`; the code-tries counter is not atomic | Open: needs the host mailer |
| S-5 | Medium | Origin check accepts `Sec-Fetch-Site: same-site` when Origin is null | Open: found by code reading, not exploited; needs the InfoDot hand-off |
| S-6 | Medium | Entitlement check fails open and is cached ten minutes | Open: deliberate availability choice, owner decision |
| F-6 to F-8, F-10 to F-12, F-14 | Med/Low | No bounce handling; matching fan-out uncapped; search is a full scan (needs FTS5); an N+1 on `/community`; a heavy privacy export; a state-changing digest unsubscribe link; two operator scans | Open |
| U-3 to U-8, A-2, A-3, C-1, C-2, C-4 to C-6, S-8 to S-12, O-5 to O-7 | Low/Med | Phone polish, control border contrast, small desktop targets, no static analysis, large classes, a legacy stylesheet, hygiene items | Open |

## 5. Regression check

The knock and open changes add one indexed read inside the transaction already taken. The outcome changes move existing reads inside a transaction
that was already implied. The email change adds one `UPDATE` after a send. The trusted-host rule is not applied in local or test environments; it
was verified against a production-mode server (the right host 200, a forged host 400). The full suite (2,077 tests, 8 skipped), Pint and the front-end build pass.
PHPStan is not installed in the repository, so there is no static-analysis result. The axe job and the scrub on the server-logs output ran only
as far as lint and a local run.

## 6. What the owner needs to do

1. Decide the cron scope so retention and the other paused jobs run; set up a scheduled backup, copy it off the host and rehearse a restore.
2. Confirm the production database engine and set an outside monitor on `/up`.
3. Before deploying, set `TRUSTED_HOSTS` on the host if Pulse answers on any name besides the one in `APP_URL`.
4. Approve the privacy notice and terms wording (D-02) and the host mailer so the export and erase step-up is a real code.
5. Change the account menu in dot-ui to name its initials (A-1) and sync it, and decide whether a failed entitlement lookup should keep failing open.
6. Run a screen-reader pass on the Floor and Lines.
