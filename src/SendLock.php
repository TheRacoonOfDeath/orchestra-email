<?php

declare(strict_types=1);

namespace Orchestra\Email;

use Closure;

/**
 * Prevents two requests from sending the same emails at the same time.
 *
 * The lock is an option that names its owner. A lock older than {@see TIMEOUT} belongs to a
 * request that ended without releasing it (e.g. was killed) and is taken over. Since a batch stops
 * after {@see SendTimeBudget::SECONDS}, a running batch never holds it that long. Only the owner
 * releases it, so a request that ends after its lock was taken over leaves the new owner's lock.
 */
final class SendLock
{
    /** Named after orchestra-core, which contained the email service before 0.7. */
    public const OPTION = 'orchestra_core_email_lock';

    public const TIMEOUT = 300;

    /** @var Closure(): int */
    private readonly Closure $now;

    private ?string $owner = null;

    /**
     * @param (Closure(): int)|null $now The current time
     */
    public function __construct(?Closure $now = null)
    {
        $this->now = $now ?? static fn (): int => \time();
    }

    public function acquire(): bool
    {
        $token = \bin2hex(\random_bytes(8));
        $lock = ['since' => ($this->now)(), 'owner' => $token];
        if (!\add_option(self::OPTION, $lock, '', false)) {
            $since = self::since(self::stored());
            if ($since !== null && ($this->now)() - $since <= self::TIMEOUT) {
                return false;
            }
            \update_option(self::OPTION, $lock, false);
            // Another request may have taken over the same stale lock at the same moment.
            if (self::owner(self::stored()) !== $token) {
                return false;
            }
        }
        $this->owner = $token;

        return true;
    }

    public function release(): void
    {
        if ($this->owner !== null && self::owner(self::stored()) === $this->owner) {
            \delete_option(self::OPTION);
        }
        $this->owner = null;
    }

    /**
     * The stored lock, read from the database: the option cache of this request may be outdated.
     */
    private static function stored(): mixed
    {
        \wp_cache_delete(self::OPTION, 'options');

        return \get_option(self::OPTION, null);
    }

    /**
     * When the lock was taken, also from the time alone that versions up to 0.14.0 stored.
     */
    private static function since(mixed $lock): ?int
    {
        $since = \is_array($lock) ? ($lock['since'] ?? null) : $lock;

        return \is_numeric($since) ? (int) $since : null;
    }

    private static function owner(mixed $lock): ?string
    {
        $owner = \is_array($lock) ? ($lock['owner'] ?? null) : null;

        return \is_string($owner) ? $owner : null;
    }
}
