<?php

namespace Tests\Feature;

use App\Models\SavedComparison;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SavedComparisonTest extends TestCase
{
    use RefreshDatabase;

    private function clientUser(): User
    {
        return User::factory()->create([
            'role' => User::ROLE_CLIENT,
            'subscription_expires_at' => now()->addYear(),
            'is_active' => true,
        ]);
    }

    public function test_duplicate_saved_comparison_is_deduplicated(): void
    {
        $user = $this->clientUser();
        Sanctum::actingAs($user);

        $payload = [
            'pairs' => [
                [
                    'file_a' => ['raw_name' => 'دواء', 'price' => 10],
                    'file_b' => ['raw_name' => 'دواء', 'price' => 12],
                    'similarity_percent' => 100,
                ],
            ],
            'unmatched_a' => [],
            'unmatched_b' => [],
        ];

        $first = $this->postJson('/api/saved-comparisons', [
            'title' => 'مقارنة تجريبية',
            'payload' => $payload,
        ]);

        $first->assertCreated()
            ->assertJsonPath('items_count', 1);

        $second = $this->postJson('/api/saved-comparisons', [
            'title' => 'مقارنة تجريبية',
            'payload' => $payload,
        ]);

        $second->assertOk()
            ->assertJsonPath('id', $first->json('id'));

        $this->assertSame(1, SavedComparison::query()->where('user_id', $user->id)->count());
    }

    public function test_saved_comparison_index_does_not_return_payload(): void
    {
        $user = $this->clientUser();
        Sanctum::actingAs($user);

        SavedComparison::query()->create([
            'user_id' => $user->id,
            'title' => 'مقارنة',
            'items_count' => 1,
            'payload' => ['pairs' => [['file_a' => ['price' => 10]]]],
        ]);

        $this->getJson('/api/saved-comparisons')
            ->assertOk()
            ->assertJsonPath('data.0.items_count', 1)
            ->assertJsonMissingPath('data.0.payload');
    }

    public function test_saved_comparison_rejects_invalid_type_and_oversized_payload(): void
    {
        $user = $this->clientUser();
        Sanctum::actingAs($user);

        $this->postJson('/api/saved-comparisons', [
            'title' => 'نوع خاطئ',
            'payload' => ['type' => 'arbitrary', 'pairs' => []],
        ])->assertUnprocessable();

        config(['catalog.saved_comparison_max_rows' => 1]);

        $this->postJson('/api/saved-comparisons', [
            'title' => 'كبير',
            'payload' => [
                'pairs' => [
                    ['file_a' => ['raw_name' => 'أ'], 'file_b' => ['raw_name' => 'ب']],
                    ['file_a' => ['raw_name' => 'ج'], 'file_b' => ['raw_name' => 'د']],
                ],
            ],
        ])->assertUnprocessable();
    }

    public function test_saved_comparison_payload_size_limit_is_enforced(): void
    {
        $user = $this->clientUser();
        Sanctum::actingAs($user);

        config(['catalog.saved_comparison_max_payload_bytes' => 1024]);

        $this->postJson('/api/saved-comparisons', [
            'title' => 'كبير',
            'payload' => [
                'pairs' => [
                    ['note' => str_repeat('x', 2048)],
                ],
            ],
        ])->assertUnprocessable();
    }
}
