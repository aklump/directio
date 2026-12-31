<!--
id: changelog
tags: ''
-->

# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Changed

- When a Drupal report can't be downloaded because the site asks for a login, the saved admin session is no longer cleared without asking. You are asked first, and the default is to keep it.

### Fixed

- That error now names the page that failed and the reason. It used to say only that the session appeared to be invalid, which made it look like the step before had failed.

## [0.3.0] - 2026-12-29

### Changed

- `directio import` now works out when a completed task comes back from the `redo` period in the document you import, counted from when you last completed it. It used to use a date saved at completion, so changing `redo` had no effect until the next completion. Adding or removing `redo` now also applies to tasks already completed. The state database no longer saves a redo date, only the completion.
- `directio import` is faster on documents with many completed tasks.
- MHTML reports are about half the size. Scripts are left out, since browsers don't run them in an archive, and so are the extra pages that a report's `<link>` tags point to, such as its canonical URL.
- Fixtures that extend `AbstractDrupalReports` and download URLs now need the `base_url__prod` option.

### Removed

- The `redo` column of the state database. It is dropped from an existing _.directio/state.sqlite_ the first time directio opens it; completions are kept. Older versions of directio can't use the database after that, so update every copy that shares it.
- `TaskState::setRedo()`, `TaskState::getRedo()` and `TaskStateInterface::getRedo()`.

### Fixed

- `directio import` now also imports the helper classes, interfaces, traits and enums in the `AKlump\Directio\Fixture` namespace. A sub-namespace gets the matching subfolder, e.g. `Fixture\Helper` goes in _src/Fixture/Helper_. They used to be skipped without notice, so a fixture that needed one crashed when it ran.

### Security

- Drupal reports send the admin session cookie only to the `base_url__prod` site. It used to go to every URL a fixture downloaded, such as the release notes on drupal.org, and to any other site that hosted a file used by a report or that a request was redirected to. If you have run these reports, log out of that admin session.

## [0.2.0] - 2026-10-29

### Added

- `directio only <attribute>...` (alias `with`) removes every imported task that has none of the given attributes, e.g. `directio only security`. `name=value` matches one value; several attributes keep a task with any of them. Nothing is written to the database; re-import to restore.

### Changed

- `directio do <filter>` now explains why nothing ran instead of always saying "No fixture definitions found for the referenced IDs." It names a matching fixture whose task is marked done (with the document and how to re-run it), a fixture no task uses, a filter that matches no fixture ID, or the IDs that have no fixture class.

## [0.1.0] - 2026-10-20

### Added

- `ImportCommand` now prompts the user to flush the fixture cache directory (`.cache`) if it's not empty, similar to the existing logs directory handling.
- Created `AKlump\Directio\IO\GetCacheDirectory` to provide a centralized and consistent way to retrieve and initialize the `.cache` directory path.
- Added an optional argument to `FixturesCommand` (alias `do`) that acts as a fixture ID filter, allowing `directio do check_pages_runner` in addition to `directio do --filter=check_pages_runner`.
- Created `AKlump\Directio\Exception\AuthenticationRequiredException` for fine-grained authentication failure handling.
- Integrated `Symfony\Component\Stopwatch\Stopwatch` into `MHTMLTrait::downloadAsMhtml` to print the total generation time for the MHTML archive.
- Added an optional cache directory parameter to `MHTMLTrait::downloadAsMhtml` to speed up repeat calls by caching discovered assets.
- Created `MHTMLTrait` for generating MHTML archives from web pages and their assets.
- Added `DrupalReports` fixture to facilitate report archival.

### Fixed

- `WriteDocument` writes a document's bytes unchanged instead of trimming them, so an empty document (e.g. after its last task is cut) can be saved; the leading blank line that trimming used to collapse by accident is now handled explicitly when a task is cut.
- A completed task with no `redo` is now hidden for good by an explicit rule, rather than by an accident of comparing `date_create('')` to the clock.
- `redo` is now validated as a `DateInterval` period before `import`, `update`, or `fixtures` write anything, instead of throwing partway through a write.
- Corrected `syntax.md`: the special attribute is `redo`, not `expires` (the code has read `redo` since 2024-10-30); `redo` only accepts a `DateInterval` period, not a datetime; the opening description now says tasks are demarcated by an HTML element, not HTML comments; and the done-once rule (no `redo` means hidden for good) is now stated.
- Corrected the `fixtures.md` example, which had no task `id` and so could never actually be imported or mapped by `fixtures`.
- Fixed a bug in `MHTMLTrait` where incorrect `Content-Type` headers were being captured from redirects, causing assets (like SVGs) to be incorrectly labeled as `text/html`.
- Improved image display in MHTML archives by ensuring correct `Content-Type` and charset for all assets.
- Reduced MHTML filesize by using `quoted-printable` encoding for text-based assets (CSS, JS, SVG) instead of `base64`.
- Added `Snapshot-Content-Location` header to MHTML archives for better browser compatibility.

### Changed

- Task markup is now a Markdown heading ending in a `{ … }` attribute block (e.g. `## Permissions {#bump_perms redo=P1M}`), not a `<directio id="foo">…</directio>` element. Run `directio convert <file>` on every existing document — the source documents and the imported copies under `.directio/imported/` — to rewrite them onto the new syntax in place; `import`, `update`, and `fixtures` refuse a document still on the old markup and say so.
- `AbstractFixture::shouldRun()` now automatically returns `true` (skipping the confirmation prompt) if a `filter` option is used in the command input.
- `MHTMLTrait::downloadAsMhtml` now validates the main response and throws a `FixtureException` if it detects a 403 Access Denied or an unauthorized redirect to a login page (common when a session cookie is missing or expired).
- Refined `MHTMLTrait::downloadAsMhtml` to output a single consolidated message: "Downloaded {url} to {path} in {time}ms".
- Removed redundant "Downloaded" message from `DrupalReports` fixture.
- Refined `MHTMLTrait::downloadAsMhtml` to make `Stopwatch` usage conditional on the class existing and simplified output to show only total generation time.
- Added a Symfony progress bar to `MHTMLTrait::downloadAsMhtml` to track asset download progress.
- `MHTMLTrait` now ensures all relative URLs in the HTML content are made absolute, including those in attributes (href, src, etc.) and CSS `url()` references.
- Refactored `ImportCommand`, `FixturesCommand`, `UpdateCommand`, and `InitializeCommand` to use `SymfonyStyle` for consistent I/O.
- Replaced manual `ConfirmationQuestion` usage with `$this->io()->confirm()` across all commands.
- `ImportCommand` now skips the overwrite prompt when importing files (fixtures, documents, options) if the source and target contents are identical.
- Updated `ImportCommand` output to indicate when a file is skipped due to identical contents.
- Updated `ImportCommand`, `FixturesCommand`, `UpdateCommand`, and `InitializeCommand` with the `AsCommand` attribute to resolve Symfony 6.1 deprecations.
- Refined the final summary message of `ImportCommand` to accurately reflect the number of newly imported versus identical skipped items.
