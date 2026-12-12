<?php

namespace Tests\Feature;

use App\Support\DbRetry;
use Illuminate\Database\QueryException;
use Tests\TestCase;

class OrchDbRetryCoverageTest extends TestCase
{
    public function test_every_write_transaction_is_wrapped_in_db_retry(): void
    {
        $violations = [];
        $appDir = base_path('app');
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($appDir));
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $lines = file($file->getPathname());
            $lastRetryLine = -10;
            foreach ($lines as $i => $line) {
                if (str_contains($line, 'DbRetry::run')) {
                    $lastRetryLine = $i;
                }
                if (str_contains($line, 'DB::transaction') && ! str_contains($line, 'DbRetry::run')) {
                    $trim = ltrim($line);
                    if (str_starts_with($trim, '*') || str_starts_with($trim, '//')) {
                        continue;
                    }
                    if ($i - $lastRetryLine > 2) {
                        $violations[] = $file->getRelativePathname().':'.($i + 1);
                    }
                }
            }
        }
        $this->assertSame([], $violations, 'Transaksi tanpa DbRetry: '.implode(', ', $violations));
    }

    public function test_db_retry_retries_mariadb_deadlock_code_1213(): void
    {
        $attempts = 0;
        $result = DbRetry::run(function () use (&$attempts) {
            $attempts++;
            if ($attempts === 1) {
                throw new QueryException('mysql', 'UPDATE t SET x=1', [], new \PDOException('Deadlock found when trying to get lock'));
            }
            return 'ok';
        }, 3, 1);
        $this->assertSame('ok', $result);
        $this->assertSame(2, $attempts);
    }

    public function test_db_retry_does_not_retry_unrelated_errors(): void
    {
        $this->expectException(\RuntimeException::class);
        DbRetry::run(fn () => throw new \RuntimeException('boom'), 3, 1);
    }
}
