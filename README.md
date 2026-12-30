# Quiet Auto-Closed

[![Tests](https://github.com/lusky3/freescout-quiet-autoclosed/actions/workflows/tests.yml/badge.svg)](https://github.com/lusky3/freescout-quiet-autoclosed/actions/workflows/tests.yml)
[![Lint](https://github.com/lusky3/freescout-quiet-autoclosed/actions/workflows/lint.yml/badge.svg)](https://github.com/lusky3/freescout-quiet-autoclosed/actions/workflows/lint.yml)
[![Semgrep](https://github.com/lusky3/freescout-quiet-autoclosed/actions/workflows/semgrep.yml/badge.svg)](https://github.com/lusky3/freescout-quiet-autoclosed/actions/workflows/semgrep.yml)
[![Codacy Badge](https://app.codacy.com/project/badge/Grade/dcff4f80bb01484cb623c337ced05534)](https://app.codacy.com/gh/lusky3/freescout-quiet-autoclosed/dashboard)
[![codecov](https://codecov.io/gh/lusky3/freescout-quiet-autoclosed/branch/main/graph/badge.svg)](https://codecov.io/gh/lusky3/freescout-quiet-autoclosed)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A FreeScout module that stops the "new conversation" alert for tickets an automatic Workflow has already closed.

If you use Workflows to file automated mail (registration confirmations, payment notifications, bounce messages), you already know the problem: the workflow closes and tags the ticket correctly, and everyone still gets emailed about it.

## Why the workflow can't do this itself

It's an ordering problem in FreeScout core, not a misconfigured workflow. In `app/Console/Commands/FetchEmails.php`:

```text
:1318   Eventy::filter('conversation.created_by_customer')   <- SpamFilter hooks here
:1329   event(new CustomerCreatedConversation)               <- the alert is registered
:1330   Eventy::action('conversation.created_by_customer')   <- Workflows run here, one line too late
:189    Subscription::processEvents()                        <- dispatches the email, 15s delay
```

Core queues the notification before your workflow gets a chance to close anything, and nothing downstream reconsiders it. `app/Listeners/SendNotificationToUsers.php` only bails out on `STATUS_SPAM`; neither `Subscription::usersToNotify()` nor the queued `SendNotificationToUsers` job re-reads the status. Core says so plainly at `app/Subscription.php:16`:

```php
// Changing ticket status does not fire event
```

Closing is invisible to the notifier, in both directions. That's why "add a workflow action that closes it faster" can never work.

Someone [asked for this upstream](https://github.com/freescout-help-desk/freescout/issues/5112) in December 2025, proposing a workflow action called "Remove from notifications" for exactly this use case. It was closed the same day with a pointer to the feature-request board, and never built. [#3740](https://github.com/freescout-help-desk/freescout/issues/3740) is the same complaint from the auto-reply direction, answered with "There is no such feature for now."

## What this does instead

It drops the recipients for that one alert, at the point the pipeline picks them: inside `Subscription::processEvents()`, which runs well after the workflow.

One filter:

| Hook | Where | Why |
| --- | --- | --- |
| `subscription.users_to_notify` | `app/Subscription.php:303` | registered at priority 50 so it runs last, after modules like Mentions add their own. It receives `$event_type`, which is the only way to tell an arrival from a move |

There used to be a second filter, `subscription.subscriptions`. It was removed because it receives no event type, so it could not tell a new conversation from one a person had moved to another mailbox.

Emptying the recipient list covers **every medium at once**: email, browser push, the notifications menu, and MobileNotifications, which reads the same `$notify` array via `subscription.process_events`. There's no per-channel interception to keep in sync.

A notification is suppressed only when **all three** hold:

1. the event type is `EVENT_TYPE_NEW` (a new conversation arrived), or `EVENT_TYPE_USER_MOVED` where the latest move was made by the workflow user (see below), and
2. the conversation is `STATUS_CLOSED` when recipients are picked, and
3. its `closed_by_user_id` is the Workflows module's pseudo-user (`fsworkflow@example.org`).

| Event type | Condition | Result |
| --- | --- | --- |
| `EVENT_TYPE_NEW` | closed by workflow | suppress |
| `EVENT_TYPE_USER_MOVED` | closed by workflow, latest move made by the workflow user | suppress |
| `EVENT_TYPE_USER_MOVED` | closed by workflow, latest move made by a person | notify |
| `EVENT_TYPE_USER_MOVED` | mover unknown, no move record, or any error | notify |
| anything else | | notify, at no query cost |

FreeScout 1.8.236 added `EVENT_TYPE_USER_MOVED`, raised by `Conversation::moveToMailbox()` to tell users who could not see the original mailbox that a ticket has arrived in theirs. Core gives it the same `[EVENT_NEW_CONVERSATION]` event list as a real arrival. A workflow that moves and closes a ticket on arrival stays quiet, but if a *person* moves a workflow-closed ticket the alert is sent. The mover is the `created_by_user_id` of the newest `Thread` row with `action_type = 3` (`ACTION_TYPE_MOVED_FROM_MAILBOX`) for the conversation, picked by `id` rather than `created_at` because `created_at` has one-second resolution and a close and a move can tie. That query runs only for a move of an already workflow-closed conversation. Whether the Workflows module's move action passes its pseudo-user to `moveToMailbox()` is an assumption (the module is proprietary); if it does not, the mover is not recognised and the alert is sent, which is the safe direction. On 1.8.232 the constant does not exist, so it is looked up with `defined()` and the module behaves as before.

Condition 3 is worth explaining, because the obvious alternative is wrong. Workflows writes a line-item thread with `action_type = 201` whenever an automatic workflow runs, for *any* action, including a bare "add tag". Matching on that would silence tickets a workflow merely touched and a human closed. On the install this was developed against, 704 closed conversations carried a `201` thread while only 702 had actually been closed by a workflow; the other two were human-closed, and matching on `201` would have hidden them. `Conversation::setStatus()` records who closed a conversation, and the workflow close action passes its own pseudo-user, so `closed_by_user_id` answers the question exactly.

Replies, assignments, notes, and conversations you closed by hand are untouched. So is everything else if the Workflows module isn't installed; with no pseudo-user to match, the module goes inert rather than erroring.

The bias is deliberate. A missing conversation, a malformed event list, a database error: every one of them falls through to *notify*, and gets logged on the way. Over-notifying is a nuisance. Under-notifying hides real tickets.

## Requirements

FreeScout with the [Workflows module](https://freescout.net/module/workflows/). Without it this module does nothing at all, deliberately so: `module.json` does **not** declare `requiredModules: {"workflows": ...}`, because that would stop this module from *installing* without Workflows rather than letting it install and stay inert. Don't add that field. It would break the degrade-to-no-op behaviour described above.

Verified against **FreeScout 1.8.232**, which `module.json`'s `requiredAppVersion` also names. Every official module (Workflows, SpamFilter, MobileNotifications, Mentions) uses that field the same way, so core can warn an admin before activation on an older install instead of letting the module silently do nothing. What it actually depends on is the `subscription.users_to_notify` filter plus `Conversation.closed_by_user_id`, all long-standing core; a test pins the README line and `requiredAppVersion` together so the two can't drift apart unnoticed.

The module's own code is conservative PHP with no version-specific syntax. `composer.json` declares `^8.2` because that's what CI covers (8.2 through 8.5, the last being what current FreeScout images ship); it's a development constraint, not an install requirement, and nothing evaluates it at install time.

## Install

Updates work the same way no matter how you install this. FreeScout core checks `latestVersionUrl` for every non-official module on each load of **Manage → Modules**, and shows an **Update Now** button when `module.json`'s declared version is newer than what's installed. That's `app/Http/Controllers/ModulesController.php`'s `modules()` method plus `App\Module::updateModule()`, which downloads and extracts `latestVersionZipUrl` in place; both verified against core rather than inferred. No Module Manager, no license key, nothing module-specific: any third-party module carrying those two `module.json` fields updates this way. Module Manager's own role is narrower, covering the part stock core has no UI for at all: installing a module from a GitHub URL in the first place.

### With Module Manager

If you use [FreeScout Module Manager](https://github.com/lusky3/freescout-module-manager), add this repository and install it from the modules list.

### By hand

```sh
cd Modules   # your FreeScout install's Modules directory
git clone https://github.com/lusky3/freescout-quiet-autoclosed.git QuietAutoClosed
chown -R www-data:www-data QuietAutoClosed   # match your install's PHP user
```

The directory name **must** be `QuietAutoClosed`. FreeScout maps `Modules\ => Modules/`, and `module.json` declares `Modules\QuietAutoClosed\Providers\QuietAutoClosedServiceProvider`, so any other name is a class-not-found on activation. (The lowercase `quietautoclosed` is the *alias*, a different thing entirely; it's the key in the modules table.)

There is nothing to build and no dependencies to install; the module has no runtime `vendor/`.

Then restart your PHP worker, since some images only register modules at boot, and activate the module under **Manage → Modules**. No license key: it's third-party and MIT-licensed.

Never run `artisan` as root inside a containerised install. Root-owned files under `storage/` and `bootstrap/cache/` are a classic way to wedge FreeScout into a permanent HTTP 500. On Docker, run it as the PHP user:

```sh
docker exec -u www-data <container> php artisan tinker
```

## Verifying it works

The honest test is to wait for the next automated email and confirm no alert arrives. To check the wiring immediately instead, run this through tinker as your PHP user:

```php
$wf = \App\User::where('email', 'fsworkflow@example.org')->value('id');
$conv = $wf ? \App\Conversation::where('status', \App\Conversation::STATUS_CLOSED)
    ->where('closed_by_user_id', $wf)->first() : null;

if (!$conv) {
    echo "No workflow-closed conversation to test against yet. That's fine, it just means\n";
    echo "no workflow has closed anything on this install. Wait for one and re-run.\n";
} else {
    $P = \Modules\QuietAutoClosed\Providers\QuietAutoClosedServiceProvider::class;
    $thread = \App\Thread::where('conversation_id', $conv->id)->first();

    // Expect []: recipients dropped.
    $P::flushCache();
    \Eventy::filter('subscription.users_to_notify', ['x'],
        \App\Subscription::EVENT_TYPE_NEW, [\App\Subscription::EVENT_NEW_CONVERSATION], $thread);

    // Expect ['x']: a reply on the same conversation still notifies.
    $P::flushCache();
    \Eventy::filter('subscription.users_to_notify', ['x'],
        \App\Subscription::EVENT_TYPE_CUSTOMER_REPLIED, [\App\Subscription::EVENT_CUSTOMER_REPLIED_TO_MY], $thread);
}
```

`flushCache()` between steps matters: decisions are memoized per conversation for the length of a notification pass, so without it you'll see the first answer repeated.

For the negative case, repeat the first call with a conversation you closed by hand (`closed_by_user_id` set to a real user) and with an open one. Both should come back with `['x']` intact. To check a move, call the same hook with `\App\Subscription::EVENT_TYPE_USER_MOVED` (FreeScout 1.8.236 and later): it returns `[]` only if the latest `action_type = 3` thread on the conversation was created by the workflow user.

## Uninstall / disable

Deactivate under **Manage → Modules**, or from tinker:

```php
\App\Module::setActive('quietautoclosed', 0);
```

Then clear the cache with `php artisan freescout:clear-cache`, or the cached config still lists the provider and the module keeps booting. Delete the directory to remove it entirely.

Either way no data is touched. This module only ever decides who gets told; it writes nothing.

## Development

```sh
composer install
composer test    # phpunit
composer lint    # phpcs, PSR-12
```

`Services/SuppressionDecider.php` holds the decision and reaches the database through an injected callable, while `Providers/QuietAutoClosedServiceProvider.php` does the framework-facing work. Both are unit-tested. `Tests/Stubs/` provides doubles for the small surface of Laravel and FreeScout the provider touches, so it can be booted for real, its hooks recorded, and those hooks invoked, including assertions on *how many queries* a given notification costs.

See [CONTRIBUTING.md](CONTRIBUTING.md), [CHANGELOG.md](CHANGELOG.md), and [SECURITY.md](SECURITY.md).

### What CI checks

| Check | What it's for |
| --- | --- |
| Tests, PHP 8.2 – 8.5 | The suite, plus `php -l` on every version, because the module ships as plain files onto whatever PHP the install runs. |
| Coverage | Line coverage with a hard 90% floor enforced in-repo, so the gate holds on forks and without any external service. |
| Lint | PSR-12 via phpcs, `composer validate --strict`, and a YAML parse of every workflow. |
| Semgrep | `p/php`, `p/security-audit` and `p/github-actions`, open-source rulesets only: no account, no token, `--metrics=off`. |
| Codacy | Repository-level analysis, scoped by `.codacy.yml` to `Providers/` and `Services/`, the code that actually ships. Also receives the coverage report. |
| Codecov | Coverage trend and per-PR annotations. Reporting only; see below. |
| Qlty | Two roles. It uploads the coverage report (reporting only, same as Codecov), and it independently runs static analysis against `.qlty/qlty.toml`: radarlint-php (SonarSource's own engine, the same one behind the SonarQube Cloud row below), plus actionlint, zizmor, editorconfig-checker, trufflehog and osv-scanner. That scan posts its own PR check and is scoped to exclude `Tests/**`, with the reasons written inline in the config file. |
| Socket | Supply-chain checks, account-wide. |
| SonarQube Cloud | CI-based analysis with the coverage report attached. Requires Automatic Analysis to stay off for the project; the two modes are mutually exclusive. |

The three coverage uploads (Codecov, Codacy, Qlty's coverage step) are **reporting, not gating**. Each one is guarded on its token being present, so a pull request from a fork skips it rather than failing, and each is `continue-on-error`. The gate is the in-repo threshold, which needs no network and no account; an unreachable dashboard should never be the reason a correct change can't merge. Qlty's separate static-analysis scan isn't a coverage upload and isn't exempted by any of this. See the row above.

Every GitHub Action is pinned to a full commit SHA rather than a tag, and each job starts with StepSecurity's Harden-Runner in audit mode. This repo builds an artifact that installs itself onto other people's helpdesks, so its build pipeline counts as part of the security surface. [SECURITY.md](SECURITY.md) covers the rest.

## Known limits

**It silences the in-app notifications menu too**, not just email and push. That's usually what people want, but an auto-closed ticket won't show up in the bell menu either. It's still sitting in the mailbox, closed and tagged, exactly as the workflow left it.

In practice only conversations created by customers are affected. When an agent creates a conversation in the UI or through the API, core defers the workflow to a background job while registering the notification immediately, so the workflow hasn't closed anything yet at the moment recipients get picked. Nothing is suppressed. That fails open, which is the right direction, but don't expect coverage on that path.

Version 1.0 hardcodes the rule. Want *workflow-tagged* instead of *workflow-closed*, a per-mailbox opt-out, or a settings toggle? Open an issue. It's the obvious next step, and I'd rather build it around a real use case than guess at one.

Two smaller things. The workflow user is identified by email (`fsworkflow@example.org`, the Workflows module's own constant), so if that ever changes upstream, suppression stops and notifications resume rather than vanish. And decisions are memoized per notification pass, cleared on `subscription.process_events` — under a persistent worker model like Octane, which reuses a process across requests, call `QuietAutoClosedServiceProvider::flushCache()` between them. Stock FreeScout runs php-fpm and per-invocation artisan commands, so this doesn't come up.

## License

MIT. See [LICENSE](LICENSE).
