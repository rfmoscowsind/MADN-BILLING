<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SchedulerRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());
    }

    public function test_concurrent_scheduler_processes_issue_once_and_consume_discount_once(): void
    {
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('tests/Concurrency/billing_scheduler_race.php')).' 2>&1';
        exec($command, $lines, $code);
        $output = implode("\n", $lines);
        $this->assertSame(0, $code, $output);
        $json = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($json['ok'], $output);
        $this->assertSame(1, $json['invoices']);
        $this->assertSame(1, $json['cycles']);
        $this->assertSame(1, $json['issued_total']);
        $this->assertSame(1, $json['discount_cycles_used']);
        $this->assertTrue($json['discount_closed']);
    }
}
