<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfilePostmanTest extends TestCase
{
    use LazilyRefreshDatabase;

    /** @return array<string,array<string,mixed>> */
    private function profileExamples(): array
    {
        $collection = json_decode(file_get_contents(base_path('postman/WASLA-API.postman_collection.json')), true, 512, JSON_THROW_ON_ERROR);
        $frontend = collect($collection['item'])->firstWhere('name', 'Frontend Integration');
        $profile = collect($frontend['item'])->firstWhere('name', 'Profile');

        return collect($profile['item'])->keyBy('name')->all();
    }

    public function test_documented_json_crud_examples_match_the_local_api(): void
    {
        $folders = $this->profileExamples();
        $this->actingAs(User::factory()->create(['role' => 'seeker', 'is_verified' => true]), 'sanctum');

        foreach (['experience', 'education', 'skills', 'languages', 'portfolio', 'certificates', 'references'] as $section) {
            $requests = collect($folders[ucfirst($section)]['item'])->keyBy('name');
            $id = '';
            foreach (['Add', 'List', 'Read one', 'Update', 'Delete'] as $action) {
                $example = $requests["$action $section"];
                $request = $example['request'];
                $expected = $example['response'][0];
                $url = str_replace(['{{base_url}}', '{{'.$section.'_entry_id}}'], ['/api', $id], $request['url']);
                $payload = json_decode($request['body']['raw'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);

                $response = $this->json($request['method'], $url, $payload)->assertStatus($expected['code']);
                if ($action === 'Add') {
                    $id = $response->json('data.id');
                }
                $body = str_replace('11111111-2222-4333-8444-555555555555', $id, $expected['body']);
                $response->assertExactJson(json_decode($body, true, 512, JSON_THROW_ON_ERROR));
            }
        }
    }

    public function test_postman_singleton_saves_and_reads_match_the_saved_responses(): void
    {
        $examples = $this->profileExamples();
        $user = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($user, 'sanctum');
        foreach (['basic-info', 'summary', 'preferences', 'privacy'] as $section) {
            $requests = collect($examples[ucwords($section, '-')]['item'])->keyBy('name');
            $methods = $section === 'basic-info' ? ['POST', 'PUT'] : ['PUT'];
            foreach ($methods as $method) {
                $this->assertExample($requests["Save $section ($method)"]);
            }
            $this->assertExample($requests["Read $section"]);
            if ($section === 'basic-info') {
                $this->assertExample($examples['Get Profile'], $user->seekerProfile->id);
            }
        }
    }

    public function test_all_legacy_postman_bodies_update_the_aggregate_profile(): void
    {
        $examples = $this->profileExamples();
        $this->actingAs(User::factory()->create(['role' => 'seeker', 'is_verified' => true]), 'sanctum');
        foreach (['basic-info', 'experience', 'education', 'skills', 'languages', 'preferences', 'privacy', 'summary'] as $section) {
            $folder = $examples[ucwords($section, '-')];
            $legacy = collect($folder['item'])->firstWhere('name', "Legacy save $section");
            $this->assertExample($legacy);
        }
        $this->getJson('/api/seeker/profile')->assertOk()
            ->assertJsonPath('data.basic_info.first_name', 'Postman')
            ->assertJsonPath('data.basic_info.summary_en', 'Engineer')
            ->assertJsonPath('data.experience.0.title', 'Backend Developer')
            ->assertJsonPath('data.education.0.year', 2024)
            ->assertJsonPath('data.skills', ['PHP', 'Laravel', 'MySQL'])
            ->assertJsonPath('data.languages', ['Arabic', 'English'])
            ->assertJsonPath('data.preferences.min_salary', 5000)
            ->assertJsonPath('data.is_public', false)
            ->assertJsonPath('data.show_contact', false);
    }

    public function test_postman_multipart_overrides_replace_attachments_and_allow_private_downloads(): void
    {
        $disk = Storage::fake('local');
        $user = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($user, 'sanctum')->withHeader('Accept', 'application/json');
        $examples = $this->profileExamples();

        foreach (['portfolio', 'certificates'] as $section) {
            $requests = collect($examples[ucfirst($section)]['item'])->keyBy('name');
            $itemId = $fileId = '';
            foreach (['Create', 'Replace'] as $operation) {
                $request = $requests[$operation.' with optional upload']['request'];
                $url = str_replace(['{{base_url}}', '{{'.$section.'_entry_id}}'], ['/api', $itemId], $request['url']);
                $payload = [];
                foreach ($request['body']['formdata'] as $field) {
                    if ($field['type'] === 'file') {
                        $file = UploadedFile::fake()->create($operation.'.png', 1, 'image/png');
                        if ($field['key'] === 'media[]') {
                            $payload['media'] = [$file];
                        } else {
                            $payload[$field['key']] = $file;
                        }
                    } elseif ($field['key'] === 'removeFiles[]') {
                        $payload['removeFiles'] = [$fileId];
                    } else {
                        $payload[$field['key']] = $field['value'];
                    }
                }
                $response = $this->post($url, $payload)->assertStatus($operation === 'Create' ? 201 : 200)
                    ->assertJsonCount(1, 'data.files')->assertJsonMissingPath('data.files.0.path')
                    ->assertJsonPath('data.files.0.name', $operation.'.png');
                if ($operation === 'Replace') {
                    $response->assertJsonPath('data.id', $itemId);
                    $this->assertNotSame($fileId, $response->json('data.files.0.id'));
                }
                $itemId = $response->json('data.id');
                $fileId = $response->json('data.files.0.id');
            }
            $download = $requests["Download $section file"]['request']['url'];
            $path = str_replace(
                ['{{base_url}}', '{{profile_id}}', '{{'.$section.'_entry_id}}', '{{profile_file_id}}'],
                ['/api', $user->seekerProfile->id, $itemId, $fileId], $download,
            );
            $this->get($path)->assertOk()->assertDownload('Replace.png');
            $this->assertCount(1, $disk->allFiles("wasla/profile/{$user->id}/$section"));
        }
    }

    /** @param array<string,mixed> $example */
    private function assertExample(array $example, ?int $profileId = null): void
    {
        $request = $example['request'];
        $url = str_replace('{{base_url}}', '/api', $request['url']);
        $body = json_decode($request['body']['raw'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $expected = $example['response'][0];
        $json = json_decode($expected['body'], true, 512, JSON_THROW_ON_ERROR);
        if ($profileId !== null) {
            $json['data']['id'] = $profileId;
        }
        $this->json($request['method'], $url, $body)->assertStatus($expected['code'])->assertExactJson($json);
    }
}
