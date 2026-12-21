<?php

declare(strict_types=1);

namespace Orchestra\Email;

use Orchestra\Email\Attachment\AttachmentService;
use PHPMailer\PHPMailer\PHPMailer;
use WP_User;

/**
 * Sends the queued emails in batches with `wp_mail()`, one email per recipient.
 *
 * Runs right after an email was queued and then with WP-Cron until the queue is empty. WP-Cron runs
 * when the site is visited; on sites with little traffic, a server cron job makes sending reliable.
 * A request sends for at most {@see SendTimeBudget::SECONDS}; the rest follows in the next batch.
 */
final class EmailSender
{
    /** Named after orchestra-core, which contained the email service before 0.7, like the lock. */
    public const CRON_HOOK = 'orchestra_core_email_send';

    /** Filter for the number of emails per batch. */
    public const BATCH_SIZE_FILTER = 'orchestra_email_batch_size';

    public const DEFAULT_BATCH_SIZE = 50;
    public const MAX_ATTEMPTS = 3;

    /** Seconds between two batches. */
    private const INTERVAL = 60;

    private readonly SendLock $lock;
    private readonly SendTimeBudget $budget;

    public function __construct(
        private readonly EmailLog $log,
        private readonly AttachmentService $attachments,
        private readonly RecipientResolver $resolver,
        ?SendLock $lock = null,
        ?SendTimeBudget $budget = null,
    ) {
        $this->lock = $lock ?? new SendLock();
        $this->budget = $budget ?? new SendTimeBudget();
    }

    /**
     * @internal Hooked to the cron event.
     */
    public function sendBatch(): void
    {
        // This request has sent long enough, e.g. reminders for several projects in one cron run.
        if ($this->budget->exhausted()) {
            $this->schedule();
            return;
        }
        if (!$this->lock->acquire()) {
            return;
        }

        try {
            $this->budget->start();
            $batchSize = \apply_filters(self::BATCH_SIZE_FILTER, self::DEFAULT_BATCH_SIZE);
            $batchSize = \is_int($batchSize) && $batchSize > 0 ? $batchSize : self::DEFAULT_BATCH_SIZE;

            $entries = $this->log->nextRecipients($batchSize);
            $messages = [];
            $userIds = [];
            foreach ($entries as $entry) {
                $message = $messages[$entry['message_id']] ??= $this->log->find($entry['message_id']);
                $userIds[$message->automatic ?? ''][] = $entry['user_id'];
            }
            // Recipients are checked again, e.g. members set inactive since the email was sent.
            $receiving = [];
            foreach ($userIds as $automaticId => $ids) {
                $automaticId = (string) $automaticId;
                $receiving[$automaticId] = \array_flip(
                    $this->resolver->stillReceiving($ids, $automaticId === '' ? null : $automaticId)
                );
            }

            $files = [];
            foreach ($entries as $entry) {
                // The entries not reached stay queued for the next batch.
                if ($this->budget->exhausted()) {
                    break;
                }
                $message = $messages[$entry['message_id']];
                if (!isset($receiving[$message->automatic ?? ''][$entry['user_id']])) {
                    $this->log->drop($entry['id'], $entry['message_id']);
                    continue;
                }
                $files[$entry['message_id']] ??= $this->attachments->filesOf($entry['message_id']);
                $user = \get_userdata($entry['user_id']);
                $body = $entry['body'] ?? $message?->body;
                if ($message === null || $body === null || !$user instanceof WP_User) {
                    $this->log->markFailed($entry['id'], $entry['message_id']);
                    continue;
                }

                $subject = $entry['subject'] ?? $message->subject;
                if ($this->deliver($message, $subject, $body, $user, $files[$message->id])) {
                    $this->log->markSent($entry['id'], $message->id);
                } elseif ($entry['attempts'] + 1 >= self::MAX_ATTEMPTS) {
                    $this->log->markFailed($entry['id'], $message->id);
                } else {
                    $this->log->retryLater($entry['id']);
                }
            }

            $this->log->completeFinished();
            $this->attachments->cleanUp();
            if ($this->log->hasQueuedRecipients()) {
                $this->schedule(self::INTERVAL);
            }
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Schedules sending again if emails are queued but no batch is scheduled. That happens when the
     * scheduled event ran while nothing handled it, e.g. after updating from orchestra-core 0.6
     * before this plugin was activated.
     */
    public function resumeIfStalled(): void
    {
        if (\wp_next_scheduled(self::CRON_HOOK) === false && $this->log->hasQueuedRecipients()) {
            $this->schedule();
        }
    }

    public function schedule(int $delay = 0): void
    {
        if (\wp_next_scheduled(self::CRON_HOOK) === false) {
            \wp_schedule_single_event(\time() + $delay, self::CRON_HOOK);
        }
    }

    /**
     * @param array<string, string> $files file name => path
     */
    private function deliver(
        EmailMessage $message,
        string $subject,
        string $body,
        WP_User $recipient,
        array $files,
    ): bool {
        $sender = $message->senderId === null ? false : \get_userdata($message->senderId);
        $senderName = $sender instanceof WP_User ? $sender->display_name : \__('Former member', 'orchestra-email');
        // Emails queued before 0.3 have no reply address; their replies go to the sender.
        $senderEmail = $message->replyTo ?? ($sender instanceof WP_User ? $sender->user_email : '');
        $blogName = \get_option('blogname');
        $siteName = \wp_specialchars_decode(\is_string($blogName) ? $blogName : '', ENT_QUOTES);

        // Automatic emails have no copy for the sender, so no footer either.
        $footer = $message->automatic === null && $message->senderId !== null && $recipient->ID === $message->senderId
            ? MessageFormatter::footer(
                $senderName,
                \array_map(EmailService::displayLabel(...), $message->groupLabels),
                $siteName
            )
            : null;
        $text = MessageFormatter::text($body, $footer);
        // wp_mail() has no parameter for the plain-text version.
        $addText = static function (mixed $mailer) use ($text): void {
            if ($mailer instanceof PHPMailer) {
                $mailer->AltBody = $text;
            }
        };

        // Only the emails of orchestra-email get the sender name; other emails of the site keep theirs.
        $fromName = static fn (): string => SenderName::current();

        \add_action('phpmailer_init', $addText);
        \add_filter('wp_mail_from_name', $fromName);
        try {
            return \wp_mail(
                $recipient->user_email,
                $subject,
                MessageFormatter::html($body, $footer),
                MessageFormatter::headers($senderName, $senderEmail),
                $files
            );
        } finally {
            \remove_action('phpmailer_init', $addText);
            \remove_filter('wp_mail_from_name', $fromName);
        }
    }
}
