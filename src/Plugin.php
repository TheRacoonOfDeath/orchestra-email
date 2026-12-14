<?php

declare(strict_types=1);

namespace Orchestra\Email;

use LogicException;
use Orchestra\Core\Dependencies;
use Orchestra\Core\Files\PrivateDirectoryCheck;
use Orchestra\Core\Plugin as Core;
use Orchestra\Core\Ui\Menu;
use Orchestra\Core\Ui\MenuItem;
use Orchestra\Email\Admin\ComposePage;
use Orchestra\Email\Attachment\AttachmentRepository;
use Orchestra\Email\Attachment\AttachmentService;
use Orchestra\Email\Attachment\AttachmentStorage;
use Orchestra\Email\Privacy\PersonalData;
use Orchestra\Email\Ui\AutomaticEmailsController;
use Orchestra\Email\Ui\SenderNameController;
use Orchestra\Email\Ui\AutomaticEmailsView;
use Orchestra\Email\Ui\EmailController;
use Orchestra\Email\Ui\EmailShortcode;
use Orchestra\Email\Ui\EmailView;
use wpdb;
use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

final class Plugin
{
    /** The version in the plugin header, checked by orchestra-core's {@see Dependencies}. */
    public const VERSION = '0.13.2';

    /** Plugins and minimum versions without which this plugin stays switched off. */
    public const REQUIRES = [Core::class => '0.24.0'];

    /**
     * Update metadata, attached to every GitHub release by build-plugin.sh. This download link
     * always points to the latest release and, unlike the GitHub API, has no rate limit for
     * requests without a token.
     */
    private const UPDATE_METADATA_URL =
        'https://github.com/TheRacoonOfDeath/orchestra-email/releases/latest/download/update.json';

    private static ?self $instance = null;

    private readonly EmailSchema $schema;
    private readonly EmailSender $sender;
    private readonly EmailService $email;
    private readonly AttachmentStorage $storage;

    private function __construct(private readonly string $pluginFile, wpdb $wpdb)
    {
        $this->schema = new EmailSchema($wpdb);
        $log = new EmailLog($wpdb, $this->schema);
        $this->storage = AttachmentStorage::fromWordPress();
        $attachments = new AttachmentService(new AttachmentRepository($wpdb, $this->schema), $this->storage);
        $resolver = new RecipientResolver();
        $this->sender = new EmailSender($log, $attachments, $resolver);
        $this->email = new EmailService($log, $this->sender, $resolver, $attachments);
    }

    /**
     * Starts the plugin, unless orchestra-core is missing or too old (before 0.7, core sent the
     * emails itself, and two email services would send every queued email twice). Core is loaded
     * before this plugin, so the check can run while the plugin file is loaded: other plugins use
     * the email service on `plugins_loaded`.
     */
    public static function boot(string $pluginFile): ?self
    {
        if (self::$instance !== null) {
            return self::$instance;
        }

        PucFactory::buildUpdateChecker(self::UPDATE_METADATA_URL, $pluginFile, 'orchestra-email');
        if (!\class_exists(Dependencies::class)) {
            \add_action('admin_notices', [self::class, 'showCoreNotice']);
            return null;
        }
        if (!Dependencies::check(self::class, [EmailShortcode::TAG])) {
            return null;
        }

        $wpdb = $GLOBALS['wpdb'] ?? null;
        if (!$wpdb instanceof wpdb) {
            throw new LogicException('orchestra-email requires a WordPress database connection.');
        }

        self::$instance = new self($pluginFile, $wpdb);
        self::$instance->register();

        return self::$instance;
    }

    /**
     * The running plugin. Other plugins check that this class exists, then use {@see email()}.
     */
    public static function instance(): self
    {
        return self::$instance ?? throw new LogicException('orchestra-email is not running.');
    }

    /**
     * Whether the email service runs; false while orchestra-core is missing or too old.
     */
    public static function running(): bool
    {
        return self::$instance !== null;
    }

    public function email(): EmailService
    {
        return $this->email;
    }

    private function register(): void
    {
        \add_action('init', [$this, 'loadTextDomain'], 0);
        \add_action('init', [$this, 'setUp'], 1);
        \add_action(EmailSender::CRON_HOOK, [$this->sender, 'sendBatch']);
        \add_action(EmailService::PURGE_CRON_HOOK, [$this->email, 'purgeLog']);
        \add_action('deleted_user', [$this->email, 'forgetDeletedUser']);
        \add_action(Core::REGISTER_CAPABILITIES_ACTION, [Capabilities::class, 'register']);
        (new PersonalData($this->email))->register();

        $view = new EmailView($this->email);
        $automatic = new AutomaticEmailsView($this->email);
        (new EmailController($this->email))->register();
        (new AutomaticEmailsController($this->email))->register();
        (new SenderNameController())->register();
        (new EmailShortcode($view, $automatic))->register();
        \add_action(Menu::REGISTER_ACTION, function (Menu $menu): void {
            $menu->add(new MenuItem(
                EmailShortcode::TAG,
                \__('Email', 'orchestra-email'),
                \__('Write to members and project participants.', 'orchestra-email'),
                fn (int $userId): bool => $this->email->groups()->listedForUser($userId) !== []
                    || $this->email->automaticEmails()->editableBy($userId) !== [],
                80
            ));
        });
        if (\class_exists(PrivateDirectoryCheck::class)) {
            \add_action(PrivateDirectoryCheck::REGISTER_ACTION, function (PrivateDirectoryCheck $check): void {
                $check->add(
                    'orchestra_email',
                    \__('Email attachments', 'orchestra-email'),
                    'ORCHESTRA_EMAIL_STORAGE_DIR',
                    function (): string {
                        $this->storage->ensureDirectory();

                        return $this->storage->directory();
                    }
                );
            });
        }
        if (\is_admin()) {
            (new ComposePage($view, $automatic))->register();
        }
    }

    /**
     * @internal Hooked to `init`, before anything is translated.
     */
    public function loadTextDomain(): void
    {
        \load_plugin_textdomain('orchestra-email', false, \dirname(\plugin_basename($this->pluginFile)) . '/languages');
    }

    /**
     * @internal Hooked to `init`.
     */
    public function setUp(): void
    {
        $this->schema->migrateIfOutdated();
        $nextPurge = \wp_next_scheduled(EmailService::PURGE_CRON_HOOK);
        if ($nextPurge === false) {
            \wp_schedule_event(\time() + HOUR_IN_SECONDS, 'daily', EmailService::PURGE_CRON_HOOK);
        } elseif (\is_admin() && $nextPurge < \time() - DAY_IN_SECONDS) {
            // WP-Cron does not run (e.g. DISABLE_WP_CRON without a server cron): purge anyway, so
            // that the log is not kept longer than its retention period.
            \wp_unschedule_event($nextPurge, EmailService::PURGE_CRON_HOOK);
            $this->email->purgeLog();
            \wp_schedule_event(\time() + DAY_IN_SECONDS, 'daily', EmailService::PURGE_CRON_HOOK);
        }
        // Not on every page view: the check queries the queue.
        if (\is_admin() || \wp_doing_cron()) {
            $this->sender->resumeIfStalled();
        }
    }

    /**
     * @internal Hooked to `admin_notices` when the plugin cannot run.
     */
    public static function showCoreNotice(): void
    {
        if (!\current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>' . \esc_html__(
            'Orchestra Email needs Orchestra Core 0.24 or later. Please install, activate or update it.',
            'orchestra-email'
        ) . '</p></div>';
    }
}
