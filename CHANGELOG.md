# Changelog

All notable changes to this project are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.4] - 2027-01-02

### Fixed

- A person moving a workflow-closed ticket to another mailbox no longer has
  the alert silenced. FreeScout 1.8.236 added `EVENT_TYPE_USER_MOVED`, which
  core maps to the same `[EVENT_NEW_CONVERSATION]` event list as an arrival, and
  the old `subscription.subscriptions` filter could not tell the two apart. That
  filter is removed; `subscription.users_to_notify`, which receives the event
  type, is now the only decision point. A move made by the workflow user itself
  (a workflow that moves and closes on arrival) stays quiet. Any doubt about the
  mover fails open to "notify". Still works on 1.8.232, which has no such event.

## [1.0.3] - 2026-09-04

Documentation only. No runtime code changed since 1.0.2; `Providers/`,
`Services/` and `Public/` are byte-identical between the two tags.

### Fixed

- Editing pass over the README, CONTRIBUTING, SECURITY and the issue/PR
  templates. Same technical content, checked mechanically: every inline code
  span, URL and number is byte-identical to before, and six of the README's
  seven code blocks are untouched (the seventh drops an em dash from a string
  the snippet prints).
- The pull request template pointed contributors at
  `Tests/Unit/HookContractTest.php`, deleted back in #2 and replaced by
  `ProviderHooksTest.php`. It also still described the `201` action type as the
  thing to keep in sync, which stopped being true when matching moved to
  `closed_by_user_id`.
- The bug report template's version placeholder said `module 1.0.0`. It now
  reads `module 1.0.x`, matching the `FreeScout 1.8.x` already beside it;
  pinning it to an exact release meant it went stale every time one shipped,
  which is how it drifted in the first place.

## [1.0.2] - 2026-09-04

### Fixed

- Neither `img` nor `detailsUrl` was set in module.json, so the module showed
  FreeScout's generic default icon on the Modules page, and the "View details"
  link on its update-available notice resolved to an empty URL - which a
  browser treats as the current page, reopening the same Modules page instead
  of going anywhere. Confirmed live: the "1.0.1 available" notice this pipeline
  produces was the first real user of that broken link. Added a small bell-
  with-slash icon under `Public/img/` (the path FreeScout core actually serves
  a module's Public/ directory from - confirmed against a live install's
  `/modules/<alias>/` symlink) and set `detailsUrl` to this repository. A test
  now fails if `img` ever points at a file that does not exist on disk.

- README.md attributed update-checking to Module Manager. It is entirely
  FreeScout core: any third-party module with
  `latestVersionUrl`/`latestVersionZipUrl` gets checked and offered an "Update
  Now" button on every load of Manage → Modules, with or without Module Manager
  installed. Verified directly against `ModulesController::modules()` and
  `App\Module::updateModule()`.

## [1.0.1] - 2026-09-04

Hardening release: no change to what gets suppressed or when. Everything
below is either CI/tooling, a best-practices/documentation gap, or an
internal refactor verified behaviour-identical by the existing test suite.

### Added

- Three release gates that previously did not exist: the tagged commit must
  be an ancestor of `main`, the new version must be semver-greater than
  every prior release tag, and `phpcs` runs without `-n` on the release path
  too, so a warning-level defect can no longer slip through by tagging a
  commit CI never fully checked.
- `Tests/Unit/ChangelogTest.php`, which pins CHANGELOG.md's structure to
  module.json's version on every pull request: a dated, non-empty entry, a
  link reference, and an `[Unreleased]` compare link pointing at the current
  release. Catches "changelog not updated" before a release is ever tagged,
  not just at tag time.
- `module.json` now declares `requiredAppVersion`, matching every official
  FreeScout module (Workflows, SpamFilter, MobileNotifications, Mentions) and
  letting core warn an admin before activation on a FreeScout older than the
  one this module was verified against, instead of the module silently doing
  nothing. A test pins it to the version README.md's "Verified against" line
  names, so the two cannot drift apart.
- Semgrep scan (`p/php`, `p/security-audit`, `p/github-actions`) on pull
  requests and weekly, using open-source rulesets with metrics disabled. The
  GitHub Actions ruleset keeps the SHA pinning below from regressing.
- Coverage job with a 90% line-coverage floor enforced in-repo, so the gate
  holds on forks and without any external service. Codecov, Codacy and Qlty
  all receive the report as reporting-only publishers.
- SonarQube Cloud CI-based analysis, with the coverage report attached.
- `.qlty/qlty.toml`, running static analysis (radarlint-php, actionlint,
  zizmor, editorconfig-checker, trufflehog, osv-scanner) as its own PR check,
  independent of Qlty's coverage upload above.

### Fixed

- CI's `phpcs -n` flag was suppressing warnings, hiding a constant with no
  visibility modifier and an over-long line that a separate tool (Codacy)
  caught from its own phpcs run. `-n` is gone from CI and `composer lint`.
- `shouldSuppress()` had five early returns against PSR guidance of three;
  refactored to two plus a private `remember()`, without changing behaviour.
- A handful of PHPMD/SonarQube findings: an inconsistently-named property,
  two unused closure parameters, `.editorconfig` claiming an indent size that
  matched none of Markdown, XML or TOML, and a markdownlint rule that Keep a
  Changelog's repeated section headings can never satisfy by default.

### Security

- Every GitHub Action is now pinned to a full commit SHA instead of a mutable
  tag, and each CI job runs StepSecurity's Harden-Runner in audit mode. The
  release pipeline builds the artifact that installs itself onto other
  people's helpdesks, so it is treated as part of the security surface.

## [1.0.0] - 2026-08-15

First release.

### Added

- Suppresses the "new conversation" notification for conversations an automatic
  Workflow has already closed. Covers every medium at once — email, browser
  push, the notifications menu, and the MobileNotifications module — by
  emptying the recipient list rather than intercepting each channel.
- Suppression requires all three of: the event is `EVENT_NEW_CONVERSATION`, the
  conversation is closed when recipients are picked, and its
  `closed_by_user_id` is the Workflows module's pseudo-user. Replies,
  assignments, notes, and conversations closed by a human are untouched.
- Degrades to a no-op when the Workflows module is absent or deactivated: with
  no pseudo-user to match, nothing is ever attributed to a workflow.
- Fails open throughout. A missing conversation, a malformed event list, or a
  database error lets the notification through and is logged, on the principle
  that over-notifying is a nuisance while under-notifying hides real tickets.
- Costs no queries on notifications it cannot act on: the event is checked
  before any database read, and before the lazy `$thread->conversation`
  relation is resolved.

[Unreleased]: https://github.com/lusky3/freescout-quiet-autoclosed/compare/v1.0.4...HEAD
[1.0.4]: https://github.com/lusky3/freescout-quiet-autoclosed/releases/tag/v1.0.4
[1.0.3]: https://github.com/lusky3/freescout-quiet-autoclosed/releases/tag/v1.0.3
[1.0.2]: https://github.com/lusky3/freescout-quiet-autoclosed/releases/tag/v1.0.2
[1.0.1]: https://github.com/lusky3/freescout-quiet-autoclosed/releases/tag/v1.0.1
[1.0.0]: https://github.com/lusky3/freescout-quiet-autoclosed/releases/tag/v1.0.0
