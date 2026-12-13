<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FrontendProfileTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'seeker'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_verified' => true])->save();

        return $user;
    }

    private function image(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII='));
    }

    public function test_basic_info_accepts_the_pdf_contract_and_keeps_the_legacy_response(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/basic-info', [
            'cvName' => 'My resume', 'jobType' => 'parttime', 'titleAr' => 'مطور',
            'titleEn' => 'Developer', 'summaryAr' => 'ملخص', 'summaryEn' => 'Summary',
            'country' => 'Syria', 'city' => 'Damascus',
        ])->assertOk()->assertJsonPath('data.cvName', 'My resume');

        $profile = $user->seekerProfile()->firstOrFail();
        $this->assertSame('part_time', $profile->preferences['employment_type']);
        $this->getJson('/api/seeker/profile')->assertOk()->assertJsonPath('data.basic_info.job_title_en', 'Developer');
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function sections(): array
    {
        return [
            'experience' => ['experience', ['titleAr' => 'مطور', 'titleEn' => 'Developer', 'companyAr' => 'شركة', 'companyEn' => 'Company', 'from' => '2020-01-15', 'to' => '2022-05-20', 'isCurrent' => false, 'descAr' => 'تطوير', 'descEn' => 'Development']],
            'education' => ['education', ['degreeAr' => 'بكالوريوس', 'degreeEn' => 'Bachelor', 'instAr' => 'جامعة', 'instEn' => 'University', 'majorAr' => 'حاسوب', 'majorEn' => 'Computing', 'from' => 2017, 'to' => 2021, 'isCurrent' => false]],
            'skills' => ['skills', ['name' => 'PHP', 'level' => 'خبير']],
            'languages' => ['languages', ['name' => 'Arabic', 'level' => 'لغة أم / طليق']],
            'portfolio' => ['portfolio', ['title' => 'Shop', 'url' => 'https://example.com', 'description' => 'A shop']],
            'certificates' => ['certificates', ['title' => 'Certificate', 'issuer' => 'University', 'date' => '2021-01-01']],
            'references' => ['references', ['name' => 'Reference', 'position' => 'Manager', 'company' => 'Company', 'phone' => '123456789', 'email' => 'ref@example.com']],
        ];
    }

    #[DataProvider('sections')]
    public function test_sections_support_append_edit_delete_and_owner_isolation(string $section, array $payload): void
    {
        $owner = $this->user();
        $other = $this->user();
        $response = $this->actingAs($owner, 'sanctum')->postJson('/api/seeker/profile/'.$section, $payload)->assertCreated();
        $id = $response->json('data.id');
        $this->assertCount(1, $owner->seekerProfile()->firstOrFail()->$section);
        $this->postJson('/api/seeker/profile/'.$section, $payload)->assertCreated();
        $this->getJson('/api/seeker/profile/'.$section)->assertOk()->assertJsonCount(2, 'data');

        $this->actingAs($other, 'sanctum')->putJson('/api/seeker/profile/'.$section.'/'.$id, $payload)->assertNotFound();
        $this->deleteJson('/api/seeker/profile/'.$section.'/'.$id)->assertNotFound();
        $this->actingAs($owner, 'sanctum')->putJson('/api/seeker/profile/'.$section.'/'.$id, $payload)->assertOk()->assertJsonPath('data.id', $id);
        $this->deleteJson('/api/seeker/profile/'.$section.'/'.$id)->assertOk();
        $this->assertCount(1, $owner->seekerProfile()->firstOrFail()->$section);
    }

    public function test_current_experience_accepts_no_end_date_and_rejects_invalid_ranges_and_levels(): void
    {
        $this->freezeTime();
        $user = $this->user();
        $payload = ['titleAr' => 'مطور', 'titleEn' => 'Developer', 'from' => '2020-01-15', 'isCurrent' => true];
        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/experience', $payload)
            ->assertCreated()->assertJsonPath('data.to', null)->assertJsonPath('data.start_date', '2020-01-15');
        $this->postJson('/api/seeker/profile/experience', array_merge($payload, ['isCurrent' => false, 'to' => '2019-01-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->postJson('/api/seeker/profile/skills', ['name' => 'PHP', 'level' => 'unknown'])
            ->assertUnprocessable()->assertJsonValidationErrors('level');
        $this->postJson('/api/seeker/profile/portfolio', ['title' => 'Bad', 'url' => 'javascript:alert(1)'])
            ->assertUnprocessable()->assertJsonValidationErrors('url');
    }

    public function test_media_is_private_downloadable_by_owner_and_deleted_with_entry(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $other = $this->user();
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/portfolio', [
            'title' => 'Project', 'media' => [$this->image('project.png')],
        ])->assertCreated()->assertJsonMissingPath('data.files.0.path')->assertJsonMissingPath('data.files.0.disk');
        $profile = $user->seekerProfile()->firstOrFail();
        $entry = $profile->portfolio[0];
        $file = $entry['files'][0];
        Storage::disk('local')->assertExists($file['path']);
        $url = '/api/profiles/'.$profile->id.'/portfolio/'.$entry['id'].'/files/'.$file['id'];
        $this->get($url)->assertOk()->assertDownload('project.png');
        $this->actingAs($other, 'sanctum')->getJson($url)->assertForbidden();
        $this->actingAs($user, 'sanctum')->deleteJson('/api/seeker/profile/portfolio/'.$entry['id'])->assertOk();
        Storage::disk('local')->assertMissing($file['path']);
        $this->getJson($url)->assertNotFound();
    }

    public function test_certificate_replacement_removes_old_file_and_rejects_executable_uploads(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $payload = ['title' => 'Training', 'issuer' => 'Company', 'date' => '2020-01-01'];
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/certificates', $payload + [
            'certificateFile' => $this->image('certificate.png'),
        ])->assertCreated();
        $old = $user->seekerProfile()->firstOrFail()->certificates[0]['files'][0]['path'];
        $id = $response->json('data.id');
        $this->putJson('/api/seeker/profile/certificates/'.$id, $payload + [
            'certificateFile' => $this->image('new.png'),
        ])->assertOk();
        Storage::disk('local')->assertMissing($old);
        $this->postJson('/api/seeker/profile/certificates', $payload + [
            'certificateFile' => UploadedFile::fake()->create('payload.php', 1, 'application/x-php'),
        ])->assertUnprocessable()->assertJsonValidationErrors('certificateFile');
    }

    public function test_portfolio_supports_multiple_media_and_explicit_attachment_removal(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $response = $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/portfolio', [
            'title' => 'Project', 'media' => [$this->image('one.png'), UploadedFile::fake()->create('clip.mp4', 10, 'video/mp4')],
        ])->assertCreated()->assertJsonCount(2, 'data.files');
        $id = $response->json('data.id');
        $entry = $user->seekerProfile()->firstOrFail()->portfolio[0];
        $this->putJson('/api/seeker/profile/portfolio/'.$id, [
            'title' => 'Edited', 'removeFiles' => [$entry['files'][0]['id']],
        ])->assertOk()->assertJsonCount(1, 'data.files');
        Storage::disk('local')->assertMissing($entry['files'][0]['path']);
        Storage::disk('local')->assertExists($entry['files'][1]['path']);
        $this->putJson('/api/seeker/profile/portfolio/'.$id, [
            'title' => 'Edited', 'removeFiles' => null,
        ])->assertOk()->assertJsonCount(1, 'data.files');
        $this->putJson('/api/seeker/profile/portfolio/'.$id, [
            'title' => 'Edited', 'removeFiles' => ['00000000-0000-4000-8000-000000000000'],
        ])->assertUnprocessable();
        $this->assertCount(1, $user->seekerProfile()->firstOrFail()->portfolio[0]['files']);
    }

    public function test_public_profile_attachments_are_available_only_to_verified_employers(): void
    {
        Storage::fake('local');
        $seeker = $this->user();
        $employer = $this->user('employer');
        Company::create(['user_id' => $employer->id, 'name' => 'Verified', 'verification_status' => 'verified', 'verified_at' => now()]);
        $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/profile/portfolio', [
            'title' => 'Project', 'media' => [$this->image('one.png')],
        ])->assertCreated();
        $profile = $seeker->seekerProfile()->firstOrFail();
        $entry = $profile->portfolio[0];
        $url = '/api/profiles/'.$profile->id.'/portfolio/'.$entry['id'].'/files/'.$entry['files'][0]['id'];
        $this->actingAs($employer, 'sanctum')->getJson($url)->assertNotFound();
        $profile->update(['is_public' => true]);
        $this->get($url)->assertOk()->assertDownload('one.png');
        $this->actingAs($this->user('employer'), 'sanctum')->getJson($url)->assertForbidden();
    }

    public function test_avatar_upload_replacement_and_removal_update_completion(): void
    {
        Storage::fake('local');
        $user = $this->user();
        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/avatar', ['avatar' => $this->image('avatar.png')])->assertCreated();
        $profile = $user->seekerProfile()->firstOrFail();
        $oldPath = $profile->avatar_path;
        $this->get('/api/profiles/'.$profile->id.'/avatar')->assertOk()->assertHeader('content-type', 'image/png');
        $this->getJson('/api/seeker/profile')->assertOk()->assertJsonPath('data.checks.avatar', true);
        $this->postJson('/api/seeker/profile/avatar', ['avatar' => $this->image('new.png')])->assertCreated();
        Storage::disk('local')->assertMissing($oldPath);
        $this->deleteJson('/api/seeker/profile/avatar')->assertOk();
        $this->getJson('/api/seeker/profile')->assertOk()->assertJsonPath('data.checks.avatar', false);
    }

    public function test_structured_skills_work_with_matching_ats_and_legacy_consumers(): void
    {
        $user = $this->user();
        $employer = $this->user('employer');
        $company = Company::create(['user_id' => $employer->id, 'name' => 'Company', 'verification_status' => 'verified', 'verified_at' => now()]);
        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build', 'status' => 'active', 'skills_required' => ['PHP']]);
        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/skills', ['name' => 'PHP', 'level' => 'خبير'])->assertCreated();
        $this->getJson('/api/seeker/profile')->assertOk()->assertJsonPath('data.skills', ['PHP'])->assertJsonPath('data.skill_details.0.level', 'خبير');
        $this->getJson('/api/seeker/profile/ats-analysis')->assertOk()->assertJsonPath('data.detected_skills', ['PHP']);
        $this->getJson('/api/seeker/jobs/'.$job->id.'/match')->assertOk()->assertJsonPath('data.score', 100);
        $user->seekerProfile()->firstOrFail()->update(['is_public' => true]);
        $this->actingAs($employer, 'sanctum')->getJson('/api/employer/candidates?skill=PHP')->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_legacy_sections_remain_readable_and_get_stable_entry_identifiers(): void
    {
        $user = $this->user();
        $this->actingAs($user, 'sanctum')->putJson('/api/seeker/profile/section/skills', ['skills' => ['PHP']])->assertOk();
        $response = $this->getJson('/api/seeker/profile/skills')->assertOk()->assertJsonPath('data.0.name', 'PHP');
        $id = $response->json('data.0.id');
        $this->getJson('/api/seeker/profile/skills')->assertJsonPath('data.0.id', $id);
        $this->deleteJson('/api/seeker/profile/skills/'.$id)->assertOk();
    }

    public function test_new_profile_routes_require_authentication_and_seeker_role(): void
    {
        $this->postJson('/api/seeker/profile/skills', ['name' => 'PHP', 'level' => 'خبير'])->assertUnauthorized();
        $this->actingAs($this->user('employer'), 'sanctum')->postJson('/api/seeker/profile/skills', ['name' => 'PHP', 'level' => 'خبير'])->assertForbidden();
    }

    public function test_resume_includes_new_sections_and_localized_fields_without_rendering_html(): void
    {
        $user = $this->user();
        $profile = new JobSeekerProfile([
            'basic_info' => ['job_title_ar' => 'مطور', 'job_title_en' => 'Developer'],
            'skills' => [['name' => 'PHP', 'level' => 'خبير']],
            'portfolio' => [['title' => '<script>Project</script>', 'description' => 'Shop']],
            'certificates' => [['title' => 'Training', 'issuer' => 'Company', 'date' => '2020-01-01']],
            'references' => [['name' => 'Reference', 'position' => 'Manager', 'company' => 'Company']],
        ]);
        $html = view('cv.profile', ['user' => $user, 'profile' => $profile, 'language' => 'ar'])->render();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('معرض الأعمال', $html);
        $this->assertStringContainsString('&lt;script&gt;Project&lt;/script&gt;', $html);
        $this->assertStringContainsString('Training', $html);
        $this->assertStringContainsString('Reference', $html);
    }
}
