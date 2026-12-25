<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\TestCase;

class RelationalProfileTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const BASE = '/api/seeker/profile';

    private function user(string $role = 'seeker'): User
    {
        return User::factory()->create(['role' => $role, 'is_verified' => true]);
    }

    /** @param array<string,mixed> $payload */
    #[DataProviderExternal(FrontendProfileTest::class, 'sections')]
    public function test_item_reads_are_scoped_and_edits_preserve_siblings_and_privacy(string $section, array $payload): void
    {
        $owner = $this->user();
        $other = $this->user();
        $url = self::BASE.'/'.$section;
        $this->actingAs($owner, 'sanctum')->putJson(self::BASE.'/privacy', ['is_public' => true, 'show_contact' => false])->assertOk();
        $id = $this->postJson($url, $payload + ['id' => 'chosen', 'user_id' => $other->id, 'profile_id' => 9000])->assertCreated()->json('data.id');
        $this->assertTrue(Str::isUuid($id));
        $sibling = $this->postJson($url, $payload)->assertCreated()->json('data');
        $this->assertNotSame($id, $sibling['id']);
        $field = array_key_first($payload);
        $payload[$field] = 'Changed جديد';

        $this->putJson("$url/$id", $payload)->assertOk()->assertJsonPath("data.$field", 'Changed جديد');
        $this->getJson("$url/$id")->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath("data.$field", 'Changed جديد')->assertJsonMissingPath('data.profile_id');
        $this->getJson("$url/".$sibling['id'])->assertExactJson(['status' => 'success', 'data' => $sibling]);
        $this->getJson(self::BASE.'/privacy')->assertJsonPath('data.is_public', true)->assertJsonPath('data.show_contact', false);
        $this->assertNull($owner->seekerProfile->getRawOriginal($section));
        $this->getJson("$url/invalid")->assertNotFound();
        $this->getJson("$url/".Str::uuid())->assertNotFound();
        $this->actingAs($other, 'sanctum')->getJson("$url/$id")->assertNotFound();
        $this->getJson($url)->assertJsonCount(0, 'data');
        $this->actingAs($owner, 'sanctum')->deleteJson("$url/$id")->assertOk();
        $this->getJson("$url/$id")->assertNotFound();
        $this->getJson($url)->assertExactJson(['status' => 'success', 'data' => [$sibling]]);
    }

    /** @param array<string,mixed> $payload */
    #[DataProviderExternal(FrontendProfileTest::class, 'sections')]
    public function test_item_routes_return_401_for_guests_403_for_employers_and_422_for_missing_fields(string $section, array $payload): void
    {
        $url = self::BASE.'/'.$section;
        $this->getJson("$url/unknown")->assertUnauthorized();
        $this->actingAs($this->user('employer'), 'sanctum')->getJson("$url/unknown")->assertForbidden();
        $this->actingAs($this->user(), 'sanctum')->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(array_key_first($payload));
        $this->getJson($url)->assertJsonCount(0, 'data');
    }

    public function test_summary_updates_one_translation_without_erasing_basic_info_or_preferences(): void
    {
        $this->actingAs($this->user(), 'sanctum')->putJson(self::BASE.'/basic-info', [
            'cvName' => 'Developer', 'titleAr' => 'مهندس', 'jobType' => 'remote', 'summaryAr' => 'تطوير', 'summaryEn' => 'Before',
        ])->assertOk();
        $this->putJson(self::BASE.'/preferences', ['preferences' => ['city' => 'Riyadh', 'alerts' => true]])->assertOk();
        $this->putJson(self::BASE.'/summary', ['summaryEn' => 'After', 'is_public' => true])->assertOk();
        $this->getJson(self::BASE.'/summary')->assertExactJson(['status' => 'success', 'data' => ['summaryAr' => 'تطوير', 'summaryEn' => 'After']]);
        $this->getJson(self::BASE.'/basic-info')->assertJsonPath('data.cvName', 'Developer')->assertJsonPath('data.summary_en', 'After');
        $this->getJson(self::BASE.'/preferences')->assertJsonPath('data.preferences.city', 'Riyadh');
        $this->getJson(self::BASE.'/privacy')->assertJsonPath('data.is_public', false);
        $this->putJson(self::BASE.'/summary', [])->assertUnprocessable();
        $this->putJson(self::BASE.'/summary', ['summaryAr' => null])->assertOk();
        $this->getJson(self::BASE)->assertJsonPath('data.basic_info.summary_ar', null)->assertJsonPath('data.basic_info.summaryEn', 'After');
    }

    public function test_legacy_replacement_keeps_matching_ids_levels_and_other_sections(): void
    {
        $this->actingAs($this->user(), 'sanctum');
        $id = $this->postJson(self::BASE.'/skills', ['name' => 'PHP', 'level' => 'خبير'])->assertCreated()->json('data.id');
        $this->putJson(self::BASE.'/section/languages', ['languages' => ['Arabic']])->assertOk();
        $this->putJson(self::BASE.'/section/education', ['education' => [['degree' => 'BSc', 'year' => 2020]]])->assertOk();
        $this->putJson(self::BASE.'/section/experience', ['experience' => [['title' => 'Dev', 'years' => 2, 'achievements' => ['Team lead']]]])->assertOk();
        $this->putJson(self::BASE.'/section/skills', ['skills' => ['Java', 'PHP']])->assertOk();
        $this->getJson(self::BASE)->assertJsonPath('data.skills', ['Java', 'PHP'])->assertJsonPath('data.skill_details.1.id', $id)
            ->assertJsonPath('data.skill_details.1.level', 'خبير')->assertJsonPath('data.education.0.year', 2020)
            ->assertJsonPath('data.experience.0.achievements.0', 'Team lead')->assertJsonPath('data.languages', ['Arabic']);
        $this->putJson(self::BASE.'/section/experience', ['experience' => [['title' => 'Dev', 'years' => 2, 'start_date' => '2025-12', 'end_date' => '2024-01']]])->assertUnprocessable();
        $this->assertDatabaseHas('seeker_skills', ['entry_id' => $id, 'sort_order' => 1]);
    }

    public function test_relational_skills_reach_recommendations_and_pdf_and_reference_contacts_stay_private(): void
    {
        $user = $this->user();
        $employer = $this->user('employer');
        $company = Company::create(['user_id' => $employer->id, 'name' => 'Company', 'verification_status' => 'verified', 'verified_at' => now()]);
        JobPost::create(['company_id' => $company->id, 'title' => 'Dev', 'description' => 'Build', 'skills_required' => ['PHP'], 'status' => 'active']);
        $this->actingAs($user, 'sanctum')->postJson(self::BASE.'/skills', ['name' => 'PHP', 'level' => 'خبير'])->assertCreated();
        $this->postJson(self::BASE.'/references', ['name' => 'Person', 'company' => 'Company', 'position' => 'Lead', 'email' => 'person@example.org', 'phone' => '123'])->assertCreated();
        $this->putJson(self::BASE.'/privacy', ['is_public' => true, 'show_contact' => false])->assertOk();
        $this->getJson('/api/seeker/recommendations')->assertOk()->assertJsonPath('data.0.match.matched_skills', ['PHP']);
        $this->get(self::BASE.'/generate-cv')->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($employer, 'sanctum')->getJson('/api/employer/candidates/'.$user->seekerProfile->id)->assertOk()
            ->assertJsonPath('data.references.0.name', 'Person')->assertJsonMissingPath('data.references.0.phone')->assertJsonMissingPath('data.references.0.email');
    }

    public function test_html_in_profile_text_returns_422_and_phase_one_hides_extended_items(): void
    {
        $this->actingAs($this->user(), 'sanctum')->postJson(self::BASE.'/portfolio', ['title' => '<img src=x onerror=alert(1)>'])->assertUnprocessable()->assertJsonValidationErrors('title');
        $this->putJson(self::BASE.'/summary', ['summaryEn' => '<script>alert(1)</script>'])->assertUnprocessable()->assertJsonValidationErrors('summaryEn');
        $this->assertDatabaseCount('seeker_portfolios', 0);
        config(['features.extended_profile' => false]);
        foreach (['portfolio', 'certificates', 'references'] as $section) {
            $this->getJson(self::BASE."/$section/any")->assertNotFound();
            $this->postJson(self::BASE."/$section", [])->assertNotFound();
        }
    }
}
