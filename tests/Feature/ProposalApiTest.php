<?php

namespace Tests\Feature;

use App\Models\Media;
use App\Models\MediaProposal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProposalApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeEmptyKitsu();
    }

    private function fakeEmptyKitsu(): void
    {
        Http::fake([
            'https://kitsu.io/api/edge/*' => Http::response(['data' => []], 200),
        ]);
    }

    private function createUser(string $email): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password123',
        ]);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/proposals')->assertStatus(401);
        $this->postJson('/api/proposals', [])->assertStatus(401);
        $this->deleteJson('/api/proposals/1')->assertStatus(401);
    }

    public function test_user_can_create_and_list_own_proposals_with_quota(): void
    {
        $user = $this->createUser('user1@example.com');

        $createRes = $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => 'Frieren: Beyond Journey\'s End',
            'type' => 'Anime',
            'reason' => 'Cerita fantasi yang sangat bagus dan populer.',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.title', 'Frieren: Beyond Journey\'s End')
            ->assertJsonPath('data.type', 'Anime')
            ->assertJsonPath('data.user_id', $user->id)
            ->assertJsonPath('quota.max', 3)
            ->assertJsonPath('quota.used', 1)
            ->assertJsonPath('quota.remaining', 2);

        $listRes = $this->actingAs($user, 'api')->getJson('/api/proposals');
        $listRes->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('quota.used', 1)
            ->assertJsonPath('quota.remaining', 2);
    }

    public function test_validation_rules_for_title_type_and_reason(): void
    {
        $user = $this->createUser('user2@example.com');

        // Whitespace only title & reason
        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => '   ',
            'type' => 'Anime',
            'reason' => '   ',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'reason']);

        // Exceeding max lengths (title > 100, reason > 200) & invalid type
        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => str_repeat('a', 101),
            'type' => 'Podcast',
            'reason' => str_repeat('b', 201),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['title', 'type', 'reason']);
    }

    public function test_rejects_title_already_in_catalog_case_insensitively(): void
    {
        $user = $this->createUser('user3@example.com');

        Media::create([
            'title' => 'Attack on Titan',
            'type' => 'Anime',
            'format' => 'TV',
            'genre' => 'Action',
        ]);

        // Exact case
        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => 'Attack on Titan',
            'type' => 'Anime',
            'reason' => 'Ingin ada di katalog.',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['title']);

        // Different case
        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => 'attack on titan',
            'type' => 'Anime',
            'reason' => 'Ingin ada di katalog.',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['title']);
    }

    public function test_allows_same_title_proposed_by_another_user_if_not_in_catalog(): void
    {
        $userA = $this->createUser('a@example.com');
        $userB = $this->createUser('b@example.com');

        $this->actingAs($userA, 'api')->postJson('/api/proposals', [
            'title' => 'Vinland Saga',
            'type' => 'Manga',
            'reason' => 'Manga sejarah terbaik.',
        ])->assertStatus(201);

        $this->actingAs($userB, 'api')->postJson('/api/proposals', [
            'title' => 'Vinland Saga',
            'type' => 'Manga',
            'reason' => 'Setuju, wajib masuk katalog.',
        ])->assertStatus(201);
    }

    public function test_quota_max_3_and_cancel_frees_slot(): void
    {
        $user = $this->createUser('quota@example.com');

        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($user, 'api')->postJson('/api/proposals', [
                'title' => "Judul Usulan {$i}",
                'type' => 'Light Novel',
                'reason' => "Alasan usulan {$i}",
            ])->assertStatus(201);
        }

        // 4th proposal rejected
        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => 'Judul Usulan 4',
            'type' => 'Drama',
            'reason' => 'Alasan usulan 4',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['quota']);

        // Cancel one proposal
        $proposal = MediaProposal::where('user_id', $user->id)->first();
        $this->actingAs($user, 'api')
            ->deleteJson("/api/proposals/{$proposal->id}")
            ->assertStatus(200)
            ->assertJsonPath('quota.used', 2)
            ->assertJsonPath('quota.remaining', 1);

        // Now 4th proposal succeeds
        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => 'Judul Usulan 4',
            'type' => 'Drama',
            'reason' => 'Alasan usulan 4',
        ])->assertStatus(201)
            ->assertJsonPath('quota.used', 3)
            ->assertJsonPath('quota.remaining', 0);
    }

    public function test_user_cannot_view_or_cancel_other_users_proposals(): void
    {
        $owner = $this->createUser('owner@example.com');
        $other = $this->createUser('other@example.com');

        $proposal = MediaProposal::create([
            'user_id' => $owner->id,
            'title' => 'Solo Leveling',
            'type' => 'Anime',
            'reason' => 'Adaptasi populer.',
        ]);

        // Other user sees empty list
        $this->actingAs($other, 'api')->getJson('/api/proposals')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('quota.remaining', 3);

        // Other user cannot delete owner's proposal
        $this->actingAs($other, 'api')
            ->deleteJson("/api/proposals/{$proposal->id}")
            ->assertStatus(403);
    }

    public function test_rejects_title_already_in_kitsu_vibegrid_catalog_case_insensitively(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'https://kitsu.io/api/edge/anime*' => Http::response([
                'data' => [
                    [
                        'id' => '1376',
                        'type' => 'anime',
                        'attributes' => [
                            'canonicalTitle' => 'Death Note',
                            'titles' => [
                                'en' => 'Death Note',
                                'en_jp' => 'Death Note',
                                'ja_jp' => 'デスノート',
                            ],
                            'nsfw' => false,
                        ],
                    ],
                ],
            ], 200),
            'https://kitsu.io/api/edge/manga*' => Http::response(['data' => []], 200),
        ]);

        $user = $this->createUser('vibegrid@example.com');

        $this->actingAs($user, 'api')->postJson('/api/proposals', [
            'title' => 'death note',
            'type' => 'Anime',
            'reason' => 'Judul sudah ada di katalog Vibe Grid.',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['title']);
    }
}
