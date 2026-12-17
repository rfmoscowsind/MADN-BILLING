<?php

namespace App\Domain\Identity;

use Illuminate\Support\Facades\DB;

final class Audit
{
    public static function record(string $event, ?string $actorId, ?int $organizationId = null, ?string $subjectId = null, array $details = []): void
    {
        DB::table('audit_events')->insert([
            'organization_id' => $organizationId,
            'actor_id' => $actorId,
            'event' => $event,
            'subject_id' => $subjectId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
