<?php

namespace Tests\Unit;

use App\Support\ResponseFloor;
use PHPUnit\Framework\TestCase;

class ResponseFloorTest extends TestCase
{
    public function test_it_holds_the_response_until_the_floor_is_reached(): void
    {
        $start = microtime(true);

        ResponseFloor::pad($start, 120);

        $elapsedMs = (microtime(true) - $start) * 1000;

        $this->assertGreaterThanOrEqual(110, $elapsedMs);
        $this->assertLessThan(400, $elapsedMs);
    }

    public function test_it_does_not_sleep_when_work_already_exceeds_the_floor(): void
    {
        $start = microtime(true) - 0.5; // pekerjaan dianggap sudah 500 ms
        $before = microtime(true);

        ResponseFloor::pad($start, 100);

        $this->assertLessThan(0.05, microtime(true) - $before);
    }

    public function test_zero_floor_is_a_noop(): void
    {
        $start = microtime(true);
        $before = microtime(true);

        ResponseFloor::pad($start, 0);

        $this->assertLessThan(0.02, microtime(true) - $before);
    }
}
