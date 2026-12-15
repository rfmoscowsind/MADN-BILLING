<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

final class FoundationTest extends TestCase
{
    public function test_liveness_and_frontend_shell(): void
    {
        $this->get('/up')->assertOk();
        $this->withoutVite()->get('/')->assertOk()->assertSee('MADN ISP OS');
    }

    public function test_postgresql_schema_and_readiness(): void
    {
        $this->assertSame('pgsql', DB::connection()->getDriverName());
        $this->assertSame('madn_test', DB::connection()->getDatabaseName());

        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson(['data' => ['status' => 'ready']]);

        DB::beginTransaction();
        try {
            $slug = 'test-'.bin2hex(random_bytes(8));
            DB::table('organizations')->insert(['name' => 'Synthetic ISP', 'slug' => $slug]);
            $this->expectException(QueryException::class);
            DB::table('organizations')->insert(['name' => 'Duplicate', 'slug' => $slug]);
        } finally {
            DB::rollBack();
        }
    }

    public function test_readiness_failure_does_not_expose_connection_details(): void
    {
        DB::shouldReceive('table')
            ->once()
            ->with('organizations')
            ->andThrow(new PDOException('synthetic private connection details'));

        $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertExactJson(['error' => [
                'code' => 'NOT_READY',
                'message' => 'Service unavailable.',
            ]]);
    }
}
