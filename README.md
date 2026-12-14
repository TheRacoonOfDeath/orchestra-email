# orchestra-email
Emails to members and project participants.

Part of the Orchestra plugin suite. Requires the [orchestra-core](https://github.com/TheRacoonOfDeath/orchestra-core) plugin.

## Features

- The Email page `[orchestra_email]` (or **Email** in wp-admin): write an email to the groups you
  may email, with bold, italic, underline, font sizes, colors, lists and attachments, check the
  recipients and send it
- Recipient groups registered by the other plugins: everyone, members, conductors and organizers
  (orchestra-members), accepted and pending participants of a project (orchestra-projects)
- Instead of sending through the platform, write with your own email app: open it with the selected groups in BCC, or copy their addresses
- Automatic emails registered by the other plugins, e.g. about changed parts, with texts the organizers change on the Email page
- A sender name for all emails instead of "WordPress" (default "Orchestra"), changed by administrators on the Email page
- One email per recipient, sent in the background in batches; replies go to the sender or an address they choose
- A log of the sent emails without recipient addresses or texts, deleted after 12 months; everyone sees their own emails, administrators all
- Privacy (GDPR): the log is part of WordPress's personal data export and erasure, and **Settings → Privacy** suggests a text for the privacy policy

## Installation

1. Install and activate orchestra-core 0.24 or later.
2. Upload `orchestra-email-{VERSION}.zip` under **Plugins → Add New → Upload Plugin** and activate it.
3. Create the Orchestra pages (**Create Orchestra pages** in wp-admin), or put `[orchestra_email]` on a page.

Sites that used the email service of orchestra-core 0.6 or earlier keep their log and queued
emails, see [docs/email.md](docs/email.md#moving-from-orchestra-core).

Updates are installed from the GitHub releases of this repository. The plugin reads
`update.json` from the latest release, so the GitHub API and its rate limit are not involved and
no token is needed.

## Documentation

- [Email service: API, sending and deliverability](docs/email.md)

The domain model, use cases and capabilities of the whole suite are documented in orchestra-core.

## Development

```bash
composer install
composer check   # coding standard, static analysis and unit tests
```

The end-to-end tests of orchestra-members and orchestra-projects install this plugin and test
sending to their groups.

## Releasing

1. Run `composer check`, and the end-to-end tests of orchestra-members and orchestra-projects.
2. Bump `Version:` in `orchestra-email.php`.
3. Commit and push, then push an annotated tag with short user-facing notes:
   `git tag -a v{VERSION} -m "notes" && git push origin v{VERSION}`. GitHub Actions runs
   `composer check`, builds the zip and `update.json` with `./build-plugin.sh`, signs their build
   provenance and creates the release
   ([orchestra-workflows](https://github.com/TheRacoonOfDeath/orchestra-workflows#releases)).
   `./build-plugin.sh` stays available for local test builds.
