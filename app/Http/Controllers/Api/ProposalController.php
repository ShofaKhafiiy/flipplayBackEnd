<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreProposalRequest;
use App\Http\Resources\ProposalResource;
use App\Models\Media;
use App\Models\MediaProposal;
use App\Models\User;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

class ProposalController extends Controller
{
    private function buildQuotaSummary(User $user): array
    {
        $used = $user->mediaProposals()->count();
        $max = MediaProposal::MAX_PER_USER;

        return [
            'max' => $max,
            'used' => $used,
            'remaining' => max(0, $max - $used),
        ];
    }

    /**
     * Memeriksa apakah judul sudah tersedia di katalog lokal FlipPlay atau katalog Kitsu (Vibe Grid).
     */
    private function existsInCatalog(string $title): bool
    {
        $normalized = mb_strtolower(trim($title));

        $existsLocally = Media::query()
            ->whereRaw('LOWER(title) = ?', [$normalized])
            ->exists();

        if ($existsLocally) {
            return true;
        }

        try {
            $responses = Http::pool(fn (Pool $pool) => [
                $pool->as('anime')
                    ->timeout(5)
                    ->accept('application/vnd.api+json')
                    ->withHeaders(['User-Agent' => 'FlipPlay/1.0'])
                    ->get('https://kitsu.io/api/edge/anime', [
                        'filter[text]' => $title,
                        'page[limit]' => 10,
                    ]),
                $pool->as('manga')
                    ->timeout(5)
                    ->accept('application/vnd.api+json')
                    ->withHeaders(['User-Agent' => 'FlipPlay/1.0'])
                    ->get('https://kitsu.io/api/edge/manga', [
                        'filter[text]' => $title,
                        'page[limit]' => 10,
                    ]),
            ]);

            foreach ($responses as $response) {
                if (!$response instanceof \Illuminate\Http\Client\Response || !$response->successful()) {
                    continue;
                }

                foreach ($response->json('data', []) as $item) {
                    $attrs = $item['attributes'] ?? [];
                    if (!empty($attrs['nsfw'])) {
                        continue;
                    }

                    $candidates = [];
                    if (!empty($attrs['canonicalTitle'])) {
                        $candidates[] = $attrs['canonicalTitle'];
                    }
                    if (!empty($attrs['titles']) && is_array($attrs['titles'])) {
                        foreach ($attrs['titles'] as $t) {
                            if (is_string($t) && $t !== '') {
                                $candidates[] = $t;
                            }
                        }
                    }

                    foreach ($candidates as $candidate) {
                        if (mb_strtolower(trim($candidate)) === $normalized) {
                            return true;
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Jika Kitsu tidak dapat dijangkau, lanjutkan tanpa menggagalkan permintaan.
        }

        return false;
    }

    /**
     * Menampilkan daftar usulan milik pengguna yang sedang login beserta sisa kuota.
     */
    public function index(): AnonymousResourceCollection
    {
        /** @var User $authUser */
        $authUser = auth('api')->user();

        $proposals = $authUser->mediaProposals()->latest()->get();

        return ProposalResource::collection($proposals)->additional([
            'quota' => $this->buildQuotaSummary($authUser),
            'message' => 'Daftar usulan media Anda berhasil diambil.',
        ]);
    }

    /**
     * Mengirimkan usulan media baru.
     */
    public function store(StoreProposalRequest $request): JsonResponse
    {
        /** @var User $authUser */
        $authUser = auth('api')->user();
        $validated = $request->validated();

        if ($this->existsInCatalog($validated['title'])) {
            return response()->json([
                'message' => 'Judul media sudah tersedia di katalog FlipPlay.',
                'errors' => [
                    'title' => ['Judul media sudah tersedia di katalog FlipPlay.'],
                ],
            ], 422);
        }

        $proposal = DB::transaction(function () use ($authUser, $validated) {
            $usedCount = $authUser->mediaProposals()->lockForUpdate()->count();
            if ($usedCount >= MediaProposal::MAX_PER_USER) {
                return null;
            }

            return $authUser->mediaProposals()->create($validated);
        });

        if (!$proposal) {
            return response()->json([
                'message' => 'Kuota usulan Anda sudah penuh (maksimal 3 usulan). Batalkan salah satu usulan untuk mengirim usulan baru.',
                'errors' => [
                    'quota' => ['Maksimal 3 usulan per pengguna.'],
                ],
            ], 422);
        }

        return (new ProposalResource($proposal))
            ->additional([
                'quota' => $this->buildQuotaSummary($authUser),
                'message' => 'Usulan media berhasil dikirim.',
            ])
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Membatalkan usulan milik pengguna yang sedang login.
     */
    public function destroy(MediaProposal $proposal): JsonResponse
    {
        /** @var User $authUser */
        $authUser = auth('api')->user();

        if ($proposal->user_id !== $authUser->id) {
            return response()->json([
                'message' => 'Forbidden. Anda hanya dapat membatalkan usulan milik sendiri.',
            ], 403);
        }

        $proposal->delete();

        return response()->json([
            'quota' => $this->buildQuotaSummary($authUser),
            'message' => 'Usulan media berhasil dibatalkan.',
        ]);
    }
}
