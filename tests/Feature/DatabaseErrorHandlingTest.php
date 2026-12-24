<?php

namespace Tests\Feature;

use App\Http\Middleware\RetryTransientDatabase;
use App\Jobs\ProcessUploadJob;
use App\Models\User;
use App\Support\PersonalAccessTokenSchema;
use App\Support\SafeCache;
use App\Support\SearchCache;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use PDOException;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

class DatabaseErrorHandlingTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        PersonalAccessTokenSchema::reset();

        parent::tearDown();
    }

    public function test_mysql_1142_is_logged_in_detail_but_never_leaked_to_api_clients(): void
    {
        config(['app.debug' => true]);

        $this->registerFailingRoute('/api/__db_1142', 1142);

        Log::spy();

        $response = $this->getJson('/api/__db_1142');

        $response->assertStatus(500)
            ->assertJsonPath('status', 'error');

        $body = $response->getContent();
        $this->assertStringNotContainsString('SELECT', $body);
        $this->assertStringNotContainsString('secrets', $body);
        $this->assertStringNotContainsString('1142', $body);
        $this->assertStringNotContainsString('42000', $body);
        $this->assertStringNotContainsString('QueryException', $body);
        $this->assertStringNotContainsString('exception', $body);
        $this->assertStringNotContainsString('sqlite', $body);

        Log::shouldHaveReceived('critical')
            ->once()
            ->with('mysql_1142_permission_denied', Mockery::on(function (array $context) {
                return ($context['mysql_error_code'] ?? null) === 1142
                    && ($context['sql'] ?? null) === 'SELECT * FROM secrets WHERE id = ?'
                    && ($context['bindings'] ?? null) === [42]
                    && ($context['request_method'] ?? null) === 'GET'
                    && ($context['request_path'] ?? null) === 'api/__db_1142'
                    && (array_key_exists('db_session', $context) || array_key_exists('db_session_error', $context));
            }));
    }

    public function test_mysql_1142_is_not_shown_on_web_pages_even_with_debug_enabled(): void
    {
        config(['app.debug' => true]);

        $this->registerFailingRoute('/__db_1142_web', 1142);

        Log::spy();

        $response = $this->get('/__db_1142_web');

        $response->assertStatus(500);

        $body = $response->getContent();
        $this->assertStringNotContainsString('SELECT', $body);
        $this->assertStringNotContainsString('secrets', $body);
        $this->assertStringNotContainsString('1142', $body);
        $this->assertStringNotContainsString('QueryException', $body);
    }

    public function test_web_500_uses_safe_view_when_app_debug_is_disabled(): void
    {
        config(['app.debug' => false]);

        $this->registerFailingRoute('/__db_1142_web_prod', 1142);

        Log::spy();

        $this->get('/__db_1142_web_prod')
            ->assertStatus(500)
            ->assertSee('حدث خطأ غير متوقع', false)
            ->assertDontSee('secrets', false)
            ->assertDontSee('QueryException', false);
    }

    public function test_other_privilege_errors_are_logged_without_leaking_details(): void
    {
        $this->registerFailingRoute('/api/__db_privilege/{code}', null);

        Log::spy();

        foreach ([1143, 1044, 1045] as $code) {
            $this->getJson('/api/__db_privilege/'.$code)->assertStatus(500);
        }

        foreach ([1143, 1044, 1045] as $code) {
            Log::shouldHaveReceived('critical')
                ->with('mysql_privilege_error', Mockery::on(
                    fn (array $context) => ($context['mysql_error_code'] ?? null) === $code
                        && ($context['request_method'] ?? null) === 'GET'
                ));
        }
    }

    public function test_validation_errors_keep_their_status_and_error_bag(): void
    {
        Route::get('/api/__validation', fn () => throw ValidationException::withMessages([
            'field' => ['قيمة غير صالحة'],
        ]));

        $this->getJson('/api/__validation')
            ->assertStatus(422)
            ->assertJsonPath('errors.field.0', 'قيمة غير صالحة')
            ->assertJsonMissing(['exception' => 'Illuminate\Validation\ValidationException']);
    }

    public function test_refresh_survives_cache_failure_and_logs_it(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);
        $oldToken = $user->createToken('cache-failure-device')->plainTextToken;

        Log::spy();

        $this->mockThrowingCache();

        $response = $this->withToken($oldToken)->postJson('/api/refresh');

        $response->assertOk()->assertJsonStructure(['token']);
        $this->assertSame(2, $user->tokens()->count());

        Log::shouldHaveReceived('warning')
            ->with('cache_operation_failed', Mockery::on(
                fn (array $context) => ($context['operation'] ?? null) === 'get'
            ));
    }

    public function test_login_survives_schema_lookup_failure(): void
    {
        PersonalAccessTokenSchema::reset();

        $user = User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'is_active' => true,
            'subscription_expires_at' => now()->addYear(),
        ]);

        Log::spy();
        Schema::shouldReceive('hasColumn')
            ->andThrow(new RuntimeException('information_schema denied'));

        $this->postJson('/api/login', [
            'phone' => $user->phone,
            'password' => 'password',
            'device_name' => 'Schema Failure Phone',
            'device_fingerprint' => 'schema-failure-fingerprint',
        ])->assertOk()->assertJsonStructure(['token']);

        $this->assertSame(1, $user->tokens()->count());

        Log::shouldHaveReceived('warning')
            ->with('personal_access_tokens_schema_check_failed', Mockery::on(
                fn (array $context) => str_contains((string) ($context['message'] ?? ''), 'information_schema')
            ));
    }

    public function test_search_cache_version_and_invalidation_degrade_safely(): void
    {
        Log::spy();

        $this->mockThrowingCache();

        $this->assertSame(1, SearchCache::version());

        SearchCache::invalidate();

        Log::shouldHaveReceived('warning')
            ->with('cache_operation_failed', Mockery::on(
                fn (array $context) => ($context['operation'] ?? null) === 'forever'
            ));
    }

    public function test_safe_cache_remember_computes_fresh_value_when_cache_fails(): void
    {
        Log::spy();

        $this->mockThrowingCache();

        $value = SafeCache::remember('test:key', 60, fn () => 'computed');

        $this->assertSame('computed', $value);

        Log::shouldHaveReceived('warning')
            ->with('cache_operation_failed', Mockery::on(
                fn (array $context) => ($context['operation'] ?? null) === 'remember'
                    && ($context['key'] ?? null) === 'test:key'
            ));
    }

    public function test_database_queue_retry_after_exceeds_upload_job_timeout(): void
    {
        $timeout = (new ReflectionClass(ProcessUploadJob::class))->getDefaultProperties()['timeout'];

        $this->assertGreaterThan($timeout, config('queue.connections.database.retry_after'));
    }

    public function test_transient_database_errors_return_503_with_retry_after(): void
    {
        $this->registerFailingRoute('/api/__db_2002', 2002);

        Log::spy();

        $this->getJson('/api/__db_2002')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '3')
            ->assertJsonPath('status', 'error');

        Log::shouldHaveReceived('warning')
            ->with('db_connection_transient', Mockery::on(
                fn (array $context) => ($context['mysql_error_code'] ?? null) === 2002
            ));

        Log::shouldNotHaveReceived('error');
    }

    public function test_transient_database_errors_return_503_on_web_pages(): void
    {
        $this->registerFailingRoute('/__db_2002_web', 2002);

        Log::spy();

        $this->get('/__db_2002_web')
            ->assertStatus(503)
            ->assertHeader('Retry-After', '3');
    }

    public function test_safe_cache_remember_with_stale_writes_primary_and_stale_copies(): void
    {
        $value = SafeCache::rememberWithStale('test:pcache', 60, 600, fn () => ['ok' => true]);

        $this->assertSame(['ok' => true], $value);
        $this->assertSame(['ok' => true], SafeCache::get('test:pcache'));
        $this->assertSame(['ok' => true], SafeCache::get('test:pcache:stale'));
    }

    public function test_safe_cache_remember_with_stale_serves_stale_when_lock_is_held(): void
    {
        SafeCache::forget('test:pcache2');
        SafeCache::put('test:pcache2:stale', ['stale' => true], 600);

        $lock = SafeCache::lock('test:pcache2:lock', 60);
        $this->assertNotNull($lock);
        $this->assertTrue($lock->get());

        try {
            $value = SafeCache::rememberWithStale('test:pcache2', 60, 600, fn () => ['built' => true]);

            $this->assertSame(['stale' => true], $value);
        } finally {
            SafeCache::release($lock, 'test:pcache2:lock');
        }
    }

    public function test_safe_cache_forget_with_stale_removes_both_copies(): void
    {
        SafeCache::put('test:pcache3', 'fresh', 60);
        SafeCache::put('test:pcache3:stale', 'stale', 600);

        SafeCache::forgetWithStale('test:pcache3');

        $this->assertNull(SafeCache::get('test:pcache3'));
        $this->assertNull(SafeCache::get('test:pcache3:stale'));
    }

    public function test_retry_middleware_retries_get_within_budget_and_succeeds(): void
    {
        config([
            'database.retry_on_transient' => true,
            'database.retry_max_attempts' => 3,
            'database.retry_base_delay_ms' => 1,
            'database.retry_max_delay_ms' => 1,
        ]);

        DB::shouldReceive('disconnect')->andReturnNull();
        DB::shouldReceive('reconnect')->andReturnNull();

        $attempts = 0;
        $middleware = new RetryTransientDatabase;
        $request = Request::create('/api/retry-success', 'GET');

        $response = $middleware->handle($request, function () use (&$attempts) {
            $attempts++;

            if ($attempts < 3) {
                throw $this->transientQueryException();
            }

            return response()->json(['ok' => true]);
        });

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['ok' => true], json_decode($response->getContent(), true));
        $this->assertSame(3, $attempts);
    }

    public function test_retry_middleware_returns_503_after_exhausting_budget(): void
    {
        config([
            'database.retry_on_transient' => true,
            'database.retry_max_attempts' => 2,
            'database.retry_base_delay_ms' => 1,
            'database.retry_max_delay_ms' => 1,
        ]);

        DB::shouldReceive('disconnect')->andReturnNull();
        DB::shouldReceive('reconnect')->andReturnNull();

        Log::spy();

        $attempts = 0;
        $middleware = new RetryTransientDatabase;
        $request = Request::create('/api/retry-exhausted', 'GET');
        app()->instance('request', $request);

        $response = $middleware->handle($request, function () use (&$attempts) {
            $attempts++;
            throw $this->transientQueryException();
        });

        $this->assertSame(503, $response->getStatusCode());
        $this->assertSame('3', $response->headers->get('Retry-After'));
        $this->assertSame(2, $attempts);

        Log::shouldHaveReceived('warning')
            ->with('db_connection_retries_exhausted', Mockery::on(
                fn (array $context) => ($context['mysql_error_code'] ?? null) === 2002
                    && ($context['attempts'] ?? null) === 2
                    && ! empty($context['request_id'])
            ));
    }

    public function test_retry_middleware_does_not_replay_mutations(): void
    {
        config([
            'database.retry_on_transient' => true,
            'database.retry_max_attempts' => 3,
            'database.retry_base_delay_ms' => 1,
            'database.retry_max_delay_ms' => 1,
        ]);

        $attempts = 0;
        $middleware = new RetryTransientDatabase;
        $request = Request::create('/api/retry-post', 'POST');

        try {
            $middleware->handle($request, function () use (&$attempts) {
                $attempts++;
                throw $this->transientQueryException();
            });
            $this->fail('Expected QueryException to bubble up for mutations.');
        } catch (QueryException) {
        }

        $this->assertSame(1, $attempts);
    }

    public function test_request_id_is_generated_or_echoed_from_incoming_header(): void
    {
        $this->getJson('/api/me', ['X-Request-Id' => 'client-request-123'])
            ->assertUnauthorized()
            ->assertHeader('X-Request-Id', 'client-request-123');

        $generated = $this->getJson('/api/me')
            ->assertUnauthorized()
            ->headers->get('X-Request-Id');

        $this->assertNotEmpty($generated);
        $this->assertNotSame('client-request-123', $generated);
    }

    private function transientQueryException(): QueryException
    {
        $pdo = new PDOException(
            "SQLSTATE[HY000]: General error: 2002 Connection refused to 'localhost'"
        );
        $pdo->errorInfo = ['HY000', 2002, 'Connection refused'];

        return new QueryException('mysql', 'SELECT 1', [], $pdo);
    }

    private function mockThrowingCache(): void
    {
        $repository = Cache::driver();

        Cache::shouldReceive('driver')->andReturn($repository);
        Cache::shouldReceive('get')->andThrow(new RuntimeException('cache unavailable'));
        Cache::shouldReceive('put')->andThrow(new RuntimeException('cache unavailable'));
        Cache::shouldReceive('forever')->andThrow(new RuntimeException('cache unavailable'));
        Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache unavailable'));
        Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache unavailable'));
    }

    private function registerFailingRoute(string $uri, ?int $fixedCode): void
    {
        Route::get($uri, function ($code = null) use ($fixedCode) {
            $mysqlCode = $fixedCode ?? (int) $code;

            $pdo = new PDOException(
                "SQLSTATE[42000]: Syntax error or access violation: {$mysqlCode} SELECT command denied to user 'app'@'localhost' for table 'secrets'"
            );
            $pdo->errorInfo = ['42000', $mysqlCode, 'SELECT command denied'];

            throw new QueryException(
                'sqlite',
                'SELECT * FROM secrets WHERE id = ?',
                [42],
                $pdo
            );
        });
    }
}
