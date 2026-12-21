# Email Service

orchestra-email sends emails with formatted text and attachments to recipient groups that the
other Orchestra plugins define. It contains no business rules.

The domain plugins register **recipient groups**, following the same pattern as capabilities.
A group has an ID, a label, a category it is listed under (e.g. a project), a function that
returns the recipients' user IDs and the capability required to email it, checked with optional
arguments (e.g. the project ID), so that rules per group can be added later.

orchestra-members registers the global groups (everyone, all members, all conductors, all
organizers), orchestra-projects the groups of each project (accepted and pending participants). Currently conductors and
organizers may email all groups.

The plugin provides:

- the screen for writing an email: it lists only the groups the user may email, can be opened
  with groups preselected, e.g. from a project page, and shows the recipients before sending
- resolving groups to recipients, without duplicates
- formatting with WordPress's editor (bold, italic, underline, font size, a few colors, lists) and
  attachments
- sending one email per recipient, so recipients never see each other's addresses, and a copy to
  the sender
- sending in the background in batches with WP-Cron, to avoid timeouts and hosting limits
- a reply address, prefilled with the sender's email address and changeable, e.g. to a shared
  mailbox
- a log of sender, groups, subject, number of recipients and time, without recipient addresses,
  deleted after 12 months; the text and the reply address are deleted as soon as the email has been
  sent. Senders see their own emails; administrators all (since 0.12)

Delivery uses `wp_mail()`, so an SMTP plugin can be added at any time without changes.

## Using it

The Email page (`[orchestra_email]`) and **Email → Write Email** in wp-admin are shown to everyone
who may email at least one group.

1. Select one or more groups. Groups are listed by category, e.g. "Orchestra" or a project.
2. Choose how to write to them with one of the three buttons below the groups. Each one reloads the
   page with the selected groups (so it also works without JavaScript); what was written so far is
   kept while switching. Nothing is chosen at first, also when a link preselected the groups.
   - **Write in my email app**: see below.
   - **Copy addresses**: see below.
   - **Write and send here**: the platform sends the email. Only this shows the fields for writing.
3. Check the address replies go to (your own by default; any valid address, e.g. a shared
   mailbox), then enter subject and message. The toolbar formats the selected text: bold, italic,
   underline, font size, color, bulleted and numbered lists, and removing the formatting.
4. Optionally choose attachments and click **Review**. Attachments chosen so far stay listed as
   checkboxes; uncheck one to leave it out.
5. Check the recipients, the message (shown as the recipients will see it) and the attachments
   and click **Send**. You always get a copy yourself, even if you are in none of the groups; it
   is included in the number of recipients.

### Writing with your own email app

**Write in my email app** and **Copy addresses** use the email addresses of the selected groups'
recipients (without inactive members, like a sent email; without your own address unless you are
in a group). Everyone who may email the groups may see their addresses; nothing is logged.

- **Write in my email app** shows the number of recipients and **Open my email app**, a `mailto:`
  link with the addresses in BCC (and the subject, if one was entered under "Write and send
  here"). Formatting and attachments are added in the email app. Some email apps (e.g. Outlook on
  Windows) accept links of only about 2,000 characters and leave out recipients or do not open;
  above that, a warning recommends copying the addresses instead (`MailtoLink::SAFE_LENGTH`).
- **Copy addresses** shows the addresses, separated by commas, and a button that copies them to
  paste into BCC. The button needs JavaScript and orchestra-core 0.16; otherwise the addresses can
  be selected and copied by hand.

The platform does not see these emails: they are not in the log, and the addresses stay in the
email app (sent emails, address suggestions).

**Email → Sent Emails** shows the log: date, sender, subject, groups, number of recipients and
whether all emails were sent. Since 0.12 everyone sees only the emails they sent; administrators
(`orchestra_email_log_read_others`) see those of everyone, because other senders' emails can name
single members.

## Privacy

See also the [GDPR documentation of orchestra-core](https://github.com/TheRacoonOfDeath/orchestra-core/blob/main/docs/gdpr.md).

- The log never keeps recipient addresses. A group of a single person (`RecipientGroup::$person`,
  since 0.12) is kept as a reference, `{user:<ID>}`, and shown with the person's current name, or
  "Former member" once the account is deleted or erased. Entries from before 0.12 keep the name
  until they are purged.
- Automatic emails are logged with the name of the automatic email as subject (since 0.12), not
  with a subject filled for one recipient.
- **Tools → Export Personal Data** lists the emails the person sent and those written to them
  personally. **Tools → Erase Personal Data** and deleting the account remove the person as sender
  (with the reply address of emails still being sent), as single recipient and from the queue, and
  delete their attachments not yet sent; the entries stay for the other senders' history.
- **Settings → Privacy** suggests a text for the privacy policy, including the mail server as a
  processor.
- The log is purged daily by WP-Cron. Without WP-Cron, it is purged when an administrator opens
  wp-admin and the purge is a day overdue. While the plugin is deactivated, nothing is purged.

## Registering groups

```php
use Orchestra\Email\EmailGroupRegistry;
use Orchestra\Email\EmailService;
use Orchestra\Email\RecipientGroup;

if (!class_exists(\Orchestra\Email\Plugin::class)) {
    return; // orchestra-email is optional
}

add_action(EmailService::REGISTER_GROUPS_ACTION, function (EmailGroupRegistry $groups): void {
    $groups->add(new RecipientGroup(
        'orchestra_projects_12_accepted',            // orchestra_{plugin}_{name}, unique
        'Accepted participants',                     // label
        'Spring Concert 2027',                       // category
        fn (): array => $participantIds,             // user IDs, computed when the group is used
        'orchestra_projects_email_send',             // capability required to email the group
        [12],                                        // arguments of the capability check
    ));
});
```

- A group with `listed: false` (the seventh argument, since 0.5) is not offered when writing an
  email and does not make the Email area visible; it appears only when a link preselects it, e.g.
  orchestra-members' group of a single member, used by "Write an email" on a member's profile.
- A group of a single person passes the user ID as `person` (since 0.12), so the log refers to
  the person instead of keeping their name (see [Privacy](#privacy)). Check
  `property_exists(RecipientGroup::class, 'person')` to support older versions.
- The action is fired the first time groups are needed in a request, e.g. when the Email menu
  is built. Keep the registration cheap; compute recipients only in the closure.
- The capability is checked with `user_can($userId, $capability, ...$capabilityArgs)`. Passing the
  object (e.g. the project) allows a meta capability with rules per object later, e.g. members
  emailing their own section, without changing this plugin.
- `EmailService::REGISTER_GROUPS_ACTION` is `orchestra_email_register_groups`.
- `EmailService::RECIPIENTS_FILTER` (`orchestra_email_recipients`) receives the user IDs and the
  group IDs of every email. Plugins may remove recipients; they cannot add any. Since 0.7 it runs
  again before every batch is delivered, with the queued user IDs and no group IDs (the queue does
  not keep them), so that e.g. members set inactive after an email was sent do not receive it.

Other plugins link to the compose screen with groups preselected:

```php
if (Dependencies::supports(self::class, \Orchestra\Email\Plugin::class)) {
    $url = \Orchestra\Email\Plugin::instance()->email()->composeUrl(['orchestra_projects_12_accepted']);
}
```

`Dependencies::supports()` of orchestra-core 0.24 (with orchestra-email in the plugin's `SUPPORTS`)
is false while orchestra-email is missing, too old or switched off. `Plugin::running()` still
works: it is false while orchestra-email is switched off, since 0.14 also when orchestra-core is
older than 0.24.

## Automatic emails

Since 0.10, plugins can register emails that the system sends by itself, e.g. orchestra-projects'
email to members whose parts changed. Every automatic email has a default text with placeholders;
the users with the email's capability (orchestra-projects: organizers) change it on the tab
**Automatic emails** of the Email page (**Email → Automatic Emails** in wp-admin), and **Reset to
default** goes back to the default. Since 0.13 the tab shows one email at a time: a dropdown lists
the emails the user may change (changed ones marked "(changed)"), sorted by their translated name (umlauts like their base letter)
since 0.13.1 (before, in the plugins' registration order), and switches as soon as another
one is chosen (orchestra-core 0.20; otherwise with **Show**). The choice is in the URL,
`?orchestra_automatic=<ID>`, by default the first email in that order, so saving returns to the same email. Changed texts are stored in the option
`orchestra_email_automatic_templates`; an email without one uses its default, which follows the
Orchestra language.

```php
use Orchestra\Email\Automatic\AutomaticEmail;
use Orchestra\Email\Automatic\AutomaticEmailRegistry;
use Orchestra\Email\EmailService;

add_action(EmailService::REGISTER_AUTOMATIC_ACTION, function (AutomaticEmailRegistry $emails): void {
    $emails->add(new AutomaticEmail(
        'orchestra_projects_changed_parts',            // orchestra_{plugin}_{name}, unique
        __('Changed parts', 'orchestra-projects'),     // label
        __('Sent when …', 'orchestra-projects'),       // description, shown above the text
        'orchestra_projects_notification_edit',        // capability required to change the text
        __('Your parts in {project} have changed', 'orchestra-projects'), // default subject
        '<p>…{changes}…</p>',                          // default body (HTML)
        ['project' => __('The name of the project', 'orchestra-projects'), 'changes' => '…'],
    ));
});

$email = \Orchestra\Email\Plugin::instance()->email();
$email->sendAutomatic('orchestra_projects_changed_parts', $senderId, $logLabel, [
    $userId => ['project' => esc_html($title), 'changes' => $changesHtml], // HTML, escaped by the caller
]);
```

- `sendAutomatic()` fills the placeholders for each recipient (unknown ones stay as they are),
  queues one email per recipient with their own subject and body, and returns the number of
  recipients. The subject is plain text: tags of the values are removed. Replies go to the sender,
  who gets no copy. The log lists it with the name of the automatic email as subject and
  `$logLabel` as its group; keep personal data out of `$logLabel`.
- Recipients pass `orchestra_email_recipients` (with the automatic email's ID as the only group)
  and then `EmailService::AUTOMATIC_RECIPIENTS_FILTER` (`orchestra_email_automatic_recipients`,
  `(list<int> $userIds, string $automaticId)`), also again before each batch.
  orchestra-members removes inactive members and members who turned automatic emails off in their
  profile. `automaticRecipients($id, $userIds)` tells beforehand who would receive it.
- The queue keeps the subject and body of each recipient (columns `subject`, `body`, schema 4) until
  their email has been sent; the log entry has the ID of the automatic email (`automatic`).

## Formatting

The editor is WordPress's TinyMCE editor with a reduced toolbar. Without JavaScript it is a text
field, and line breaks are kept.

The text is stored and sent as HTML. Before that, `EmailBody::sanitize()` keeps only the tags of
the editor (`p`, `br`, `strong`, `em`, `u`, `s`, `span`, lists, `blockquote` and links) and only
the CSS properties `color`, `font-size` and `text-decoration`. Everything else, e.g. scripts,
images or positioning, is removed. Each email also contains a plain-text version for email
programs that do not show HTML.

## Attachments

- Up to 10 files with 10 MB in total per email. The size is also limited by PHP's upload limits
  (`upload_max_filesize`, `post_max_size`); the email page shows the lower value. Filters:
  `orchestra_email_max_attachment_size` (bytes) and `orchestra_email_allowed_file_types` (format
  of WordPress's `upload_mimes`; default: PDF, JPEG, PNG, GIF, text, Word, Excel, PowerPoint and
  OpenDocument). The type is detected from the content, so extension and content must match.
- Files are uploaded when the email is reviewed and stored in a private directory under random
  names, like the sheet music of orchestra-library: `ORCHESTRA_EMAIL_STORAGE_DIR` if defined in
  `wp-config.php` (recommended, outside the web root), otherwise
  `wp-content/uploads/orchestra-email-<random>/` with `.htaccess` (`Require all denied`). **nginx
  ignores `.htaccess`**: define the constant or deny `^/wp-content/uploads/orchestra-email-` in the
  server configuration.
  Since orchestra-core 0.13, **Tools → Site Health** and a notice for administrators warn
  while the directory can be downloaded.
- Only the uploader can send their attachments. Recipients get them under their original names
  (made unique, e.g. "Plan (2).pdf").
- Attachments are deleted as soon as the email has been sent to all recipients, like the text.
  Attachments of emails that were never sent are deleted after a day, and those a deleted or
  erased user had not sent yet right away. The table `orchestra_email_attachments` holds their metadata until then.
- Every recipient gets the files with their own email: 10 MB to 50 people are 500 MB of mail.
  Keep attachments small and check the limits of the host or mail provider.

## Sending

- Recipients are resolved when the user clicks **Send** and stored in the queue table
  `orchestra_core_email_queue` (user IDs, and for automatic emails each recipient's subject and
  body). The sender is added once, unless they have no
  valid email address; the log's number of recipients includes them.
- The first batch is sent right away, the rest by the WP-Cron event `orchestra_core_email_send`
  every minute. A batch has 50 emails (filter `orchestra_email_batch_size`).
- A request sends for at most 20 seconds in total (since 0.14.1), over all its batches, e.g. the
  reminders for several projects in one WP-Cron run. What is left stays queued for the next batch.
  PHP's `max_execution_time` does not count the time spent waiting for the mail server, so without
  this limit sending could keep a PHP process busy for minutes.
- Only one request sends at a time: the option `orchestra_core_email_lock` names the request that
  holds it, and only that request releases it. A lock older than 5 minutes was left by a request
  that ended early (e.g. was killed) and is taken over; since a batch stops after 20 seconds, a
  running batch is never taken over, so no email is sent twice.
- Right before each batch, its recipients pass `orchestra_email_recipients` again. Those a plugin
  removes (orchestra-members: members set inactive in the meantime, also the sender) are left out
  silently: they leave the queue and the log's number of recipients, and do not count as failed.
- Every recipient gets their own HTML email via `wp_mail()`, with **Reply-To** set to the address
  chosen when writing (by default the sender's; emails queued before 0.3 use the sender's) and the
  attachments. Only the sender's copy has a footer naming sender and groups; the other recipients
  do not learn which groups were emailed. The **From** address is left to WordPress
  (`wordpress@your-domain`) or an SMTP plugin; the From **name** is the sender name (see below).
- **Sender name** (since 0.11): every email of orchestra-email, written or automatic, shows the
  sender name instead of WordPress's "WordPress", by default "Orchestra" in the Orchestra language
  ("Orchester" in German). Administrators (`manage_options`, a site-wide setting) change it at the
  top of the tab **Automatic emails**, which they therefore always see, and reset it to the
  default; it is stored in the option `orchestra_email_sender_name` (plain text, one line, without
  quotes or angle brackets, at most 100 characters). It is set with the filter `wp_mail_from_name`
  only while orchestra-email sends, so the other emails of the site (e.g. password resets) keep
  their sender. An SMTP plugin that forces its own From name overrides it.
- A failed delivery is retried twice in the next batches, then counted as failed in the log.
- When all emails of a message are sent, its text and reply address are deleted. The log entry is deleted after
  12 months (filter `orchestra_email_log_retention_days`) by the daily event
  `orchestra_core_email_purge`.
- When a user is deleted, their log entries show "Former member", the reply address of their
  emails still being sent is removed, and the emails queued for them are dropped (and leave the
  number of recipients).

WP-Cron runs when the site is visited. On a site with little traffic, the remaining batches may
wait for the next visit. For reliable sending, disable WP-Cron's page-load trigger
(`define('DISABLE_WP_CRON', true);`) and call `wp-cron.php` from a server cron job every minute.

## Deliverability

Without an SMTP plugin, `wp_mail()` hands the email to the web server's mail program (PHP
`mail()`). That works on most hosts, but receiving servers often classify such mail as spam.

- "Sent" in the log means the web server accepted the email. Bounces and spam filtering are not
  visible there.
- Ask the host whether PHP `mail()` is enabled and what the hourly or daily limit is, and lower
  the batch size if needed.
- Add an SPF record for the site's domain that allows the web server to send, if the host
  supports it.
- Test with a few addresses at different providers (e.g. Gmail, GMX, Outlook) before writing to
  everyone.

**Switching to SMTP later** needs no change in the Orchestra plugins: install an SMTP plugin
(e.g. WP Mail SMTP or FluentSMTP), connect it to a mail provider and set the From address to
an address of the site's domain. The provider's SPF, DKIM and DMARC records then make the emails
trustworthy. Check the provider's sending limits against the size of the orchestra.

## Moving from orchestra-core

orchestra-core contained the email service up to version 0.6. orchestra-email took it over
unchanged and keeps everything that is stored, so sites that update lose nothing:

- the tables `orchestra_core_email_log` and `orchestra_core_email_queue` and the option
  `orchestra_core_schema_version`
- the WP-Cron events `orchestra_core_email_send` and `orchestra_core_email_purge`, so emails that
  were still queued are sent
- the shortcode `[orchestra_email]` and the wp-admin screens `orchestra-email` and
  `orchestra-email-log`

The PHP namespace (`Orchestra\Email`), the hooks (`orchestra_email_…`) and the text domain
(`orchestra-email`) are new. While orchestra-core 0.6 or earlier is active, orchestra-email
stays off and shows a notice, so no email is sent twice (since 0.14 it needs orchestra-core 0.24,
see orchestra-core's dependency check). orchestra-core 0.7 no longer contains
the email service, keeps the data on uninstall and asks administrators to install this plugin.
