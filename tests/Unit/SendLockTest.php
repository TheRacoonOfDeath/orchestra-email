<?php

declare(strict_types=1);

namespace Orchestra\Email\Tests\Unit;

use Orchestra\Email\SendLock;
use Orchestra\Email\Tests\Fakes\WordPress;
use PHPUnit\Framework\TestCase;

final class SendLockTest extends TestCase
{
    private int $time = 1000;

    protected function setUp(): void
    {
        WordPress::reset();
    }

    public function testOnlyOneRequestGetsTheLock(): void
    {
        $first = $this->lock();
        $second = $this->lock();

        $this->assertTrue($first->acquire());
        $this->assertFalse($second->acquire());

        $first->release();
        $this->assertArrayNotHasKey(SendLock::OPTION, WordPress::$options);
        $this->assertTrue($second->acquire());
    }

    public function testTakesOverALockLeftBehind(): void
    {
        $this->assertTrue($this->lock()->acquire());

        $this->time += SendLock::TIMEOUT;
        $this->assertFalse($this->lock()->acquire());

        $this->time += 1;
        $this->assertTrue($this->lock()->acquire());
    }

    public function testTakesOverAStaleLockOfEarlierVersions(): void
    {
        WordPress::$options[SendLock::OPTION] = (string) ($this->time - 60);
        $this->assertFalse($this->lock()->acquire());

        WordPress::$options[SendLock::OPTION] = (string) ($this->time - SendLock::TIMEOUT - 1);
        $this->assertTrue($this->lock()->acquire());
    }

    public function testKeepsTheLockOfTheRequestThatTookItOver(): void
    {
        $slow = $this->lock();
        $this->assertTrue($slow->acquire());

        $this->time += SendLock::TIMEOUT + 1;
        $next = $this->lock();
        $this->assertTrue($next->acquire());

        $slow->release();
        $this->assertFalse($this->lock()->acquire(), 'the slow request must not release the new lock');

        $next->release();
        $this->assertArrayNotHasKey(SendLock::OPTION, WordPress::$options);
    }

    public function testReleasingWithoutTheLockChangesNothing(): void
    {
        $holder = $this->lock();
        $this->assertTrue($holder->acquire());

        $other = $this->lock();
        $this->assertFalse($other->acquire());
        $other->release();

        $this->assertArrayHasKey(SendLock::OPTION, WordPress::$options);
    }

    private function lock(): SendLock
    {
        return new SendLock(fn (): int => $this->time);
    }
}
