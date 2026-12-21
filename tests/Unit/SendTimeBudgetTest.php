<?php

declare(strict_types=1);

namespace Orchestra\Email\Tests\Unit;

use Orchestra\Email\SendTimeBudget;
use PHPUnit\Framework\TestCase;

final class SendTimeBudgetTest extends TestCase
{
    private float $time = 100.0;

    public function testIsNotExhaustedBeforeItStarts(): void
    {
        $budget = $this->budget();
        $this->time += 1000;

        $this->assertFalse($budget->exhausted());
    }

    public function testIsExhaustedAfterItsSeconds(): void
    {
        $budget = $this->budget();
        $budget->start();

        $this->time += SendTimeBudget::SECONDS - 0.5;
        $this->assertFalse($budget->exhausted());

        $this->time += 0.5;
        $this->assertTrue($budget->exhausted());
    }

    public function testCountsAllBatchesOfTheRequest(): void
    {
        $budget = $this->budget();
        $budget->start();
        $this->time += 15;

        // The next batch of the same request keeps the start of the first.
        $budget->start();
        $this->time += 5;

        $this->assertTrue($budget->exhausted());
    }

    private function budget(): SendTimeBudget
    {
        return new SendTimeBudget(fn (): float => $this->time);
    }
}
