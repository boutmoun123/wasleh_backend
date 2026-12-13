<?php

namespace Tests\Feature;

use Tests\TestCase;

class PreviewAccessKeyTest extends TestCase
{
    public function test_api_remains_accessible_when_preview_key_is_disabled(): void
    {
        config(['preview.access_key' => null]);

        $this->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    public function test_api_returns_forbidden_when_preview_key_is_missing_or_invalid(): void
    {
        config(['preview.access_key' => 'expected-preview-key']);

        $this->getJson('/api/health')
            ->assertForbidden()
            ->assertExactJson([
                'status' => 'error',
                'message' => 'Preview access key is missing or invalid.',
            ]);

        $this->withHeader('X-Preview-Key', 'invalid-preview-key')
            ->getJson('/api/health')
            ->assertForbidden();
    }

    public function test_api_accepts_the_configured_preview_key(): void
    {
        config(['preview.access_key' => 'expected-preview-key']);

        $this->withHeader('X-Preview-Key', 'expected-preview-key')
            ->getJson('/api/health')
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }
}
