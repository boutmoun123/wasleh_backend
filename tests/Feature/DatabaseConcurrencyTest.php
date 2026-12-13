<?php

namespace Tests\Feature;

use App\Events\JobPublished;
use App\Models\Application;
use App\Models\Company;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use App\Notifications\WaslaAlert;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\TestCase;

#[Group('concurrency')]
class DatabaseConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! in_array(config('database.default'), ['testing_pgsql', 'testing_mysql'], true) || ! getenv('WASLA_RUN_CONCURRENCY')) {
            $this->markTestSkipped('Use phpunit.pgsql.xml or phpunit.mysql.xml with a dedicated test database.');
        }
        $this->artisan('migrate:fresh', ['--database' => config('database.default'), '--force' => true, '--no-interaction' => true])->assertSuccessful();
        RefreshDatabaseState::$migrated = false;
    }

    /** @return array{User, Company, JobPost, User} */
    private function jobAndSeeker(): array
    {
        $owner = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $company = Company::create(['user_id' => $owner->id, 'name' => 'Test company', 'verification_status' => 'verified', 'verified_at' => now()]);
        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build products',
            'status' => 'active', 'skills_required' => ['PHP'], 'published_at' => now()]);
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        JobSeekerProfile::create(['user_id' => $seeker->id, 'basic_info' => ['job_title_en' => 'Developer'], 'skills' => ['PHP']]);

        return [$owner, $company, $job, $seeker];
    }

    public function test_two_simultaneous_applications_create_one_application(): void
    {
        config(['features' => array_fill_keys(array_keys(config('features')), false)]);
        [$owner, $company, $job, $seeker] = $this->jobAndSeeker();
        $token = $seeker->createToken('test')->plainTextToken;
        $request = ['method' => 'POST', 'uri' => '/api/seeker/jobs/'.$job->id.'/apply', 'token' => $token];

        $this->assertSame([201, 409], $this->race('companies', $company->id, [$request, $request]));

        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--no-interaction' => true])->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertSame(1, $owner->notifications()->where('data', 'like', '%new_application%')->count());
    }

    public function test_concurrent_company_uploads_cannot_exceed_the_document_quota(): void
    {
        config(['wasla.company_upload_count' => 1]);
        [$owner, $company] = $this->jobAndSeeker();
        $request = ['method' => 'POST', 'uri' => '/api/employer/company/documents',
            'token' => $owner->createToken('test')->plainTextToken, 'company_document' => true];

        $this->assertSame([201, 422], $this->race('companies', $company->id, [$request, $request]));
        $this->assertSame(1, $company->documents()->count());
    }

    public function test_accepting_and_withdrawing_simultaneously_records_only_one_final_transition(): void
    {
        [$owner, $company, $job, $seeker] = $this->jobAndSeeker();
        $application = Application::create(['job_post_id' => $job->id, 'seeker_user_id' => $seeker->id, 'status' => 'reviewing']);

        $statuses = $this->race('companies', $company->id, [
            ['method' => 'PATCH', 'uri' => '/api/employer/applications/'.$application->id.'/status', 'body' => ['status' => 'accepted'], 'token' => $owner->createToken('test')->plainTextToken],
            ['method' => 'PATCH', 'uri' => '/api/seeker/applications/'.$application->id.'/withdraw', 'token' => $seeker->createToken('test')->plainTextToken],
        ]);

        $this->assertSame([200, 409], $statuses);
        $this->assertDatabaseCount('application_status_histories', 1);
        $application->refresh();
        $this->assertContains($application->status, ['accepted', 'withdrawn']);
        $this->assertSame($application->status, $application->final_outcome);
        $this->assertDatabaseHas('application_status_histories', ['application_id' => $application->id, 'from_status' => 'reviewing', 'to_status' => $application->status]);
    }

    public function test_two_simultaneous_otp_verifications_issue_one_token(): void
    {
        $user = User::factory()->create(['is_verified' => false, 'otp_code' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(15)]);
        $request = ['method' => 'POST', 'uri' => '/api/auth/verify-otp', 'body' => ['email' => $user->email, 'otp' => '123456']];

        $this->assertSame([200, 400], $this->race('users', $user->id, [$request, $request]));

        $this->assertSame(1, $user->tokens()->count());
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_verified' => true, 'otp_code' => null]);
    }

    public function test_closing_a_job_and_applying_simultaneously_cannot_leave_unresolved_applications_on_a_closed_job(): void
    {
        [$owner, $company, $job, $seeker] = $this->jobAndSeeker();
        $statuses = $this->race('companies', $company->id, [
            ['method' => 'POST', 'uri' => '/api/employer/jobs/'.$job->id.'/close', 'token' => $owner->createToken('test')->plainTextToken],
            ['method' => 'POST', 'uri' => '/api/seeker/jobs/'.$job->id.'/apply', 'token' => $seeker->createToken('test')->plainTextToken],
        ]);

        $this->assertContains([$statuses, $job->fresh()->status, $job->applications()->count()], [
            [[200, 409], 'closed', 0], [[201, 422], 'active', 1],
        ]);
    }

    public function test_a_simultaneous_pause_cannot_reopen_a_closed_job(): void
    {
        [$owner, $company, $job] = $this->jobAndSeeker();
        $token = $owner->createToken('test')->plainTextToken;
        $statuses = $this->race('companies', $company->id, [
            ['method' => 'POST', 'uri' => '/api/employer/jobs/'.$job->id.'/close', 'token' => $token],
            ['method' => 'POST', 'uri' => '/api/employer/jobs/'.$job->id.'/pause', 'token' => $token],
        ]);

        $this->assertContains($statuses, [[200, 200], [200, 409]]);
        $this->assertDatabaseHas('job_posts', ['id' => $job->id, 'status' => 'closed']);
    }

    public function test_two_simultaneous_reviews_cannot_overwrite_the_verification_decision(): void
    {
        [, $company] = $this->jobAndSeeker();
        $company->update(['verification_status' => 'pending', 'verified_at' => null]);
        $document = $company->documents()->create(['original_name' => 'evidence.pdf', 'disk' => 'local', 'path' => 'evidence.pdf',
            'mime' => 'application/pdf', 'size' => 100, 'review_status' => 'pending']);
        $admin = User::factory()->create(['role' => 'admin', 'is_verified' => true]);
        $token = $admin->createToken('test')->plainTextToken;

        $this->assertSame([200, 409], $this->race('companies', $company->id, [
            ['method' => 'PUT', 'uri' => '/api/admin/verifications/'.$document->id.'/approve', 'token' => $token],
            ['method' => 'PUT', 'uri' => '/api/admin/verifications/'.$document->id.'/reject', 'body' => ['reason' => 'Evidence does not match.'], 'token' => $token],
        ]));

        $company->refresh();
        $this->assertDatabaseHas('company_documents', ['id' => $document->id, 'review_status' => $company->isVerified() ? 'accepted' : 'rejected']);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_the_database_worker_delivers_matching_job_notifications(): void
    {
        [, , $job, $seeker] = $this->jobAndSeeker();
        $seeker->seekerProfile->update(['preferences' => ['alerts' => true]]);
        config(['queue.default' => 'database']);

        JobPublished::dispatch($job->id);
        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--tries' => 1, '--no-interaction' => true])->assertSuccessful();

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseHas('job_notification_receipts', ['job_post_id' => $job->id, 'user_id' => $seeker->id, 'kind' => 'matching_job']);
        $this->assertDatabaseHas('notifications', ['notifiable_id' => $seeker->id, 'type' => WaslaAlert::class]);
    }

    /**
     * @param  array<int, array{method: string, uri: string, body?: array<string, mixed>, token?: string, company_document?: bool}>  $requests
     * @return array<int, int>
     */
    private function race(string $table, int $id, array $requests): array
    {
        $processes = [];
        $names = [];
        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            $connection->table($table)->where('id', $id)->lockForUpdate()->first();
            foreach ($requests as $request) {
                $name = 'wasla-test-'.bin2hex(random_bytes(8));
                $names[] = $name;
                $processes[] = $this->worker($request, $name);
            }
            $deadline = microtime(true) + 15;
            do {
                if ($connection->getDriverName() === 'pgsql') {
                    $connection->select('select pg_stat_clear_snapshot()');
                    $waiting = $connection->table('pg_stat_activity')->whereIn('application_name', $names)->where('wait_event_type', 'Lock')->count();
                } else {
                    $waiting = (int) $connection->selectOne(
                        'SELECT COUNT(DISTINCT waits.REQUESTING_ENGINE_TRANSACTION_ID) AS waiting FROM performance_schema.data_lock_waits waits JOIN performance_schema.data_locks locks ON locks.ENGINE_LOCK_ID = waits.REQUESTING_ENGINE_LOCK_ID WHERE locks.OBJECT_SCHEMA = ? AND locks.OBJECT_NAME = ?',
                        [$connection->getDatabaseName(), $table],
                    )->waiting;
                }
                if ($waiting === count($requests)) {
                    break;
                }
                foreach ($processes as $process) {
                    $this->assertTrue($process->isRunning(), 'HTTP worker exited before reaching the database lock: '.$process->getOutput().$process->getErrorOutput());
                }
                usleep(20000);
            } while (microtime(true) < $deadline);
            $this->assertSame(count($requests), $waiting, 'Both HTTP requests must contend for the locked row before releasing it.');
            $connection->commit();
            $statuses = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $result = json_decode(trim($process->getOutput()), true, 512, JSON_THROW_ON_ERROR);
                $this->assertNotSame(500, $result['status'], $result['message'] ?? 'HTTP worker failed.');
                $statuses[] = $result['status'];
            }
            sort($statuses);

            return $statuses;
        } finally {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    /** @param array{method: string, uri: string, body?: array<string, mixed>, token?: string, company_document?: bool} $request */
    private function worker(array $request, string $name): Process
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
        if (config('database.default') === 'testing_pgsql') {
            Illuminate\Support\Facades\DB::select("select set_config('application_name', ?, false)", [$payload['name']]);
        }
        $server = ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '127.0.0.1'];
        if (! empty($payload['request']['token'])) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$payload['request']['token'];
        }
        $files = empty($payload['request']['company_document']) ? [] : [
            'document' => Illuminate\Http\UploadedFile::fake()->create('document.pdf', 1, 'application/pdf'),
        ];
        $request = Illuminate\Http\Request::create($payload['request']['uri'], $payload['request']['method'], [], [], $files, $server, json_encode($payload['request']['body'] ?? []));
        $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $body = json_decode($response->getContent(), true);
        echo json_encode(['status' => $response->getStatusCode(), 'message' => $body['message'] ?? null]);
        $kernel->terminate($request, $response);
        PHP;
        $environment = [
            'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'APP_DEBUG' => 'false',
            'DB_CONNECTION' => config('database.default'), 'DB_URL' => '',
            'DB_QUEUE_CONNECTION' => config('database.default'), 'DB_CACHE_CONNECTION' => config('database.default'),
            'DB_CACHE_LOCK_CONNECTION' => config('database.default'), 'PAO_DISABLE' => '1',
            'WASLA_PHASE_2_ENABLED' => config('features.job_alerts') ? 'true' : 'false',
            'CACHE_STORE' => 'database', 'CACHE_LIMITER' => 'database', 'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'database', 'SESSION_DRIVER' => 'array', 'PREVIEW_ACCESS_KEY' => '',
            'WASLA_COMPANY_UPLOAD_COUNT' => (string) config('wasla.company_upload_count'),
        ];
        foreach (['host', 'port', 'database', 'username', 'password', 'sslmode'] as $key) {
            $prefix = config('database.default') === 'testing_mysql' ? 'TEST_MYSQL_' : 'TEST_PGSQL_';
            $environment[$prefix.strtoupper($key)] = (string) config('database.connections.'.config('database.default').'.'.$key);
        }
        $command = [PHP_BINARY];
        if (PHP_OS_FAMILY === 'Windows' && config('database.default') === 'testing_pgsql') {
            array_push($command, '-d', 'extension=pdo_pgsql');
        }
        array_push($command, '-r', $code);
        $process = new Process($command, base_path(), $environment, json_encode(['request' => $request, 'name' => $name], JSON_THROW_ON_ERROR), 30);
        $process->start();

        return $process;
    }
}
