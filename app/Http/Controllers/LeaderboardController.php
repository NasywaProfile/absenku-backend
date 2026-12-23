<?php

namespace App\Http\Controllers;

use App\Models\MonthlyWinner;
use App\Models\PointEntry;
use App\Models\User;
use App\Support\InputSanitizer;
use App\Support\LeaderboardService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaderboardController extends Controller
{
    public function __construct(private LeaderboardService $leaderboardService) {}

    /**
     * Peringkat poin karyawan untuk satu periode (default bulan berjalan).
     */
    public function index(Request $request): JsonResponse
    {
        $period = $this->resolvePeriod($request);
        if ($period === null) {
            return response()->json(['message' => 'Format periode tidak valid (gunakan YYYY-MM).'], 422);
        }

        $winners = MonthlyWinner::query()
            ->where('periode', $period)
            ->orderBy('peringkat')
            ->get();

        return response()->json([
            'periode' => $period,
            'periode_berjalan' => $period === $this->leaderboardService->currentPeriod(),
            'peringkat' => $this->leaderboardService->rankingWithMovement($period),
            'pemenang' => $winners,
            'aturan_poin' => $this->leaderboardService->pointRules(),
        ]);
    }

    /**
     * Riwayat pemenang 3 besar dari bulan-bulan sebelumnya.
     */
    public function winners(): JsonResponse
    {
        $winners = MonthlyWinner::query()
            ->orderByDesc('periode')
            ->orderBy('peringkat')
            ->limit(36)
            ->get()
            ->groupBy('periode')
            ->map(fn ($periodWinners, string $period): array => [
                'periode' => $period,
                'pemenang' => $periodWinners->values(),
            ])
            ->values();

        return response()->json($winners);
    }

    /**
     * Rincian poin per kejadian. Karyawan hanya dapat melihat poin miliknya sendiri.
     */
    public function points(Request $request): JsonResponse
    {
        $period = $this->resolvePeriod($request);
        if ($period === null) {
            return response()->json(['message' => 'Format periode tidak valid (gunakan YYYY-MM).'], 422);
        }

        $actor = $request->user();
        $targetUserId = (string) $request->query('user_id', (string) $actor->id);
        if (! $this->isAdmin($actor)) {
            $targetUserId = (string) $actor->id;
        }

        $targetUser = User::query()->find($targetUserId);
        if (! $targetUser) {
            return response()->json(['message' => 'Karyawan tidak ditemukan.'], 404);
        }

        $events = $this->leaderboardService->pointEventsFor($targetUser, $period);

        return response()->json([
            'periode' => $period,
            'user_id' => (string) $targetUser->id,
            'nama' => $targetUser->nama,
            'total_poin' => max(0, array_sum(array_column($events, 'poin'))),
            'riwayat' => $events,
        ]);
    }

    /**
     * Poin baru milik pengguna sejak waktu tertentu, untuk notifikasi "kamu dapat poin".
     */
    public function notifications(Request $request): JsonResponse
    {
        $validated = $request->validate(['sejak' => ['nullable', 'date']]);

        $now = CarbonImmutable::now();
        $since = isset($validated['sejak'])
            ? CarbonImmutable::parse($validated['sejak'])->max($now->subDays(7))->min($now)
            : $now;

        $actor = $request->user();
        $points = in_array(strtoupper((string) $actor->peran), ['EMPLOYEE', 'ADMIN'], true)
            ? $this->leaderboardService->recentPointsFor($actor, $since)
            : [];

        return response()->json([
            'sekarang' => $now->toIso8601String(),
            'poin_baru' => $points,
        ]);
    }

    /**
     * Koreksi poin manual oleh Admin, wajib disertai alasan.
     */
    public function storeAdjustment(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'string', 'max:50'],
            'poin' => ['required', 'integer', 'between:-100,100', 'not_in:0'],
            'keterangan' => ['required', 'string', 'min:3', 'max:255'],
            'tanggal' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $targetUser = User::query()->find($validated['user_id']);
        if (! $targetUser || ! in_array(strtoupper((string) $targetUser->peran), ['EMPLOYEE', 'ADMIN'], true)) {
            return response()->json(['message' => 'Koreksi poin hanya berlaku untuk karyawan dan admin.'], 422);
        }

        $actor = $request->user();
        $entry = PointEntry::create([
            'pengguna_id' => (string) $targetUser->id,
            'sumber' => PointEntry::SOURCE_ADJUSTMENT,
            'referensi' => 'adj_'.now()->format('YmdHisv').'_'.bin2hex(random_bytes(3)),
            'poin' => (int) $validated['poin'],
            'keterangan' => 'Koreksi oleh '.InputSanitizer::truncateStr((string) $actor->nama, 100).': '.trim($validated['keterangan']),
            'tanggal' => $validated['tanggal'] ?? now(LeaderboardService::TIMEZONE)->toDateString(),
            'dibuat_oleh' => (string) $actor->id,
        ]);

        return response()->json([
            'message' => 'Koreksi poin berhasil disimpan.',
            'koreksi' => $entry,
        ], 201);
    }

    private function resolvePeriod(Request $request): ?string
    {
        $period = (string) $request->query('periode', $this->leaderboardService->currentPeriod());

        return $this->leaderboardService->isValidPeriod($period) ? $period : null;
    }

    private function isAdmin(User $user): bool
    {
        return in_array(strtoupper((string) $user->peran), ['SUPER_ADMIN', 'ADMIN'], true);
    }
}
