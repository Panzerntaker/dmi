<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Config;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class OrchGuardQueryDbTest extends TestCase
{
    public function test_query_database_dalam_db_url_dihormati_guard(): void
    {
        $method = new ReflectionMethod(TestCase::class, 'guardTestDatabaseSafety');
        $method->setAccessible(true);

        Config::set('database.default', 'mysql');
        Config::set('database.connections.mysql.database', 'dharmasagi_test');

        $this->assertGuard($method, 'mysql://u:p@127.0.0.1/dharmasagi_test?database=dharmasagi', false);
        $this->assertGuard($method, 'mysql://u:p@127.0.0.1/dharmasagi_test', true);
        $this->assertGuard($method, 'mysql://u:p@127.0.0.1/dharmasagi', false);
        $this->assertGuard($method, 'mysql://u:p@127.0.0.1?database=dharmasagi_test', true);
        $this->assertGuard($method, 'mysql://u:p@127.0.0.1?database=dharmasagi', false);
    }

    private function assertGuard(ReflectionMethod $method, string $url, bool $allowed): void
    {
        Config::set('database.connections.mysql.url', $url);

        try {
            $method->invoke(null);
            $this->assertTrue($allowed, "guard harus menolak {$url}");
        } catch (RuntimeException) {
            $this->assertFalse($allowed, "guard harus mengizinkan {$url}");
        }
    }
}
