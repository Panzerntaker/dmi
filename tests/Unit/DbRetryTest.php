<?php

namespace Tests\Unit;

use App\Support\DbRetry;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class DbRetryTest extends TestCase
{
    private function lockError(string $message = 'database is locked'): QueryException
    {
        return new QueryException('sqlite', 'update program_batches set seats = seats - 1', [], new \PDOException($message));
    }

    public function test_retries_when_sqlite_reports_locked_then_succeeds(): void
    {
        $attempts = 0;

        $result = DbRetry::run(function () use (&$attempts) {
            $attempts++;

            if ($attempts < 3) {
                throw $this->lockError();
            }

            return 'ok';
        }, 3, 1);

        $this->assertSame('ok', $result);
        $this->assertSame(3, $attempts);
    }

    public function test_gives_up_after_the_attempt_budget(): void
    {
        $attempts = 0;

        try {
            DbRetry::run(function () use (&$attempts) {
                $attempts++;
                throw $this->lockError();
            }, 3, 1);

            $this->fail('Harus melempar setelah percobaan habis.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }

        $this->assertSame(3, $attempts);
    }

    public function test_does_not_swallow_other_query_errors(): void
    {
        $attempts = 0;

        $this->expectException(QueryException::class);

        try {
            DbRetry::run(function () use (&$attempts) {
                $attempts++;

                throw new QueryException('sqlite', 'select 1', [], new \PDOException('no such table: nope'));
            }, 3, 1);
        } finally {
            // Galat non-lock tidak boleh diulang: satu percobaan saja.
            $this->assertSame(1, $attempts);
        }
    }

    public function test_ignores_non_query_exceptions(): void
    {
        $attempts = 0;

        $this->expectException(RuntimeException::class);

        try {
            DbRetry::run(function () use (&$attempts) {
                $attempts++;
                throw new RuntimeException('boom');
            }, 3, 1);
        } finally {
            $this->assertSame(1, $attempts);
        }
    }
}
