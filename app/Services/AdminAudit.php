<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class AdminAudit
{
    /** @param array<string, mixed> $metadata */
    public function record(User $actor, string $action, string $text, array $metadata = []): void
    {
        DB::table('admin_activities')->insert([
            'actor_id' => $actor->id, 'actor_name' => $actor->name,
            'action' => $action, 'text' => $text,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
