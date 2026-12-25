<?php

namespace Tests\Feature;

use App\Models\JobSeekerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MigrateProfileSectionsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_import_verifies_both_languages_order_dates_and_ids_and_never_resurrects_deleted_rows(): void
    {
        $user = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $profile = JobSeekerProfile::create([
            'user_id' => $user->id, 'skills' => ['PHP', ['name' => 'Laravel', 'level' => 'خبير']],
            'languages' => ['Arabic', 'English'], 'education' => [['degree' => 'History', 'year' => 2018]],
            'experience' => [['titleAr' => 'مهندس', 'titleEn' => 'Engineer', 'from' => '2019-01-01', 'isCurrent' => true, 'years' => 3.5, 'achievements' => ['أ', 'B'], 'created_at' => '2020-03-01 09:00:00']],
            'references' => [['name' => 'Manager', 'phone' => '0012']],
            'portfolio' => [['title' => 'مشروع', 'id' => 'old-project', 'url' => 'javascript:alert(1)']],
            'certificates' => [['id' => '5432a68e-6a14-4951-80f3-916ecd6a40a6', 'issuer' => 'جامعة', 'title' => 'Degree', 'date' => '2020-03-01']],
        ]);
        $source = $profile->fresh()->getRawOriginal('skills');
        $this->artisan('wasla:profile-sections')->assertSuccessful();
        $this->assertDatabaseCount('seeker_skills', 0);
        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/skills', ['name' => 'Rust', 'level' => 'خبير'])->assertStatus(503);

        $this->artisan('wasla:profile-sections --apply')->assertSuccessful();
        $this->artisan('wasla:profile-sections --verify')->assertSuccessful();
        $this->assertSame($source, $profile->fresh()->getRawOriginal('skills'));
        $this->assertSame('2020-03-01 09:00:00', $profile->experienceEntries()->sole()->created_at->toDateTimeString());
        $this->getJson('/api/seeker/profile')->assertOk()->assertJsonPath('data.skills', ['PHP', 'Laravel'])
            ->assertJsonPath('data.experience.0.titleAr', 'مهندس')->assertJsonPath('data.experience.0.titleEn', 'Engineer')
            ->assertJsonPath('data.experience.0.achievements', ['أ', 'B'])->assertJsonPath('data.languages', ['Arabic', 'English'])
            ->assertJsonPath('data.certificates.0.id', '5432a68e-6a14-4951-80f3-916ecd6a40a6')->assertJsonPath('data.portfolio.0.url', null)
            ->assertJsonPath('data.portfolio.0.id', 'old-project')->assertJsonPath('data.references.0.phone', '0012');
        $this->deleteJson('/api/seeker/profile/portfolio/old-project')->assertOk();
        $this->artisan('wasla:profile-sections --apply')->assertSuccessful();
        $this->assertDatabaseCount('seeker_skills', 2);
        $this->assertDatabaseCount('seeker_portfolios', 0);
        $this->getJson('/api/seeker/profile')->assertJsonCount(0, 'data.portfolio');
        $this->artisan('wasla:profile-sections --verify')->assertFailed();
    }

    public function test_malformed_data_rolls_back_one_profile_and_retry_after_repair_is_safe(): void
    {
        $profile = JobSeekerProfile::create(['user_id' => User::factory()->create()->id, 'skills' => ['PHP'], 'languages' => [null]]);
        $empty = JobSeekerProfile::create(['user_id' => User::factory()->create()->id, 'languages' => [], 'skills' => null]);
        $this->artisan('wasla:profile-sections --apply')->assertFailed();
        $this->assertDatabaseCount('seeker_skills', 0);
        $this->assertNull($profile->fresh()->sections_migrated_at);
        $this->assertNotNull($empty->fresh()->sections_migrated_at);
        DB::table('job_seeker_profiles')->where('id', $profile->id)->update(['languages' => json_encode(['English'])]);
        $this->artisan('wasla:profile-sections --apply')->assertSuccessful();
        $this->artisan('wasla:profile-sections --apply')->assertSuccessful();
        $this->artisan('wasla:profile-sections --verify')->assertSuccessful();
        $this->assertDatabaseCount('seeker_skills', 1);
        $this->assertDatabaseCount('seeker_languages', 1);
    }

    public function test_private_attachments_survive_migration_and_only_the_owner_can_read_them(): void
    {
        $user = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $disk = Storage::fake('local');
        $path = "wasla/profile/{$user->id}/certificates/original.pdf";
        $disk->put($path, 'certificate');
        $profile = JobSeekerProfile::create(['user_id' => $user->id, 'certificates' => [[
            'id' => 'original', 'title' => 'Degree', 'issuer' => 'University', 'date' => '2020-03-01',
            'files' => [['id' => 'db89ab17-e1d0-429c-a677-dac11f9afb70', 'path' => $path, 'disk' => 'local', 'name' => 'Degree.pdf', 'size' => 11, 'mime' => 'application/pdf']],
        ]]]);

        $this->artisan('wasla:profile-sections --apply')->assertSuccessful();
        $this->artisan('wasla:profile-sections --verify')->assertSuccessful();
        $url = "/api/profiles/{$profile->id}/certificates/original/files/db89ab17-e1d0-429c-a677-dac11f9afb70";
        $this->actingAs($user, 'sanctum')->getJson('/api/seeker/profile/certificates/original')
            ->assertJsonMissingPath('data.files.0.path')->assertJsonMissingPath('data.files.0.disk')
            ->assertJsonPath('data.files.0.download_url', url($url));
        $this->get($url)->assertOk()->assertDownload('Degree.pdf');
        $other = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($other, 'sanctum')->getJson($url)->assertForbidden();
        $disk->assertExists($path);
    }

    public function test_duplicate_ids_and_foreign_paths_block_the_cutover(): void
    {
        $user = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        JobSeekerProfile::create(['user_id' => $user->id, 'languages' => [
            ['id' => 'same', 'name' => 'Arabic'], ['id' => 'same', 'name' => 'English'],
        ]]);
        JobSeekerProfile::create(['user_id' => User::factory()->create()->id, 'portfolio' => [[
            'title' => 'Example', 'files' => [['id' => 'file', 'name' => 'photo.png', 'disk' => 'local', 'path' => "wasla/profile/{$user->id}/portfolio/photo.png"]],
        ]]]);

        $this->artisan('wasla:profile-sections --apply')->expectsOutput('Profiles checked=0 failed=2')->assertFailed();
        $this->assertDatabaseCount('seeker_languages', 0);
        $this->assertDatabaseCount('seeker_portfolios', 0);
        $this->artisan('wasla:profile-sections --verify')->assertFailed();
    }
}
