<?php

namespace App\Http\Controllers;

use App\Actions\Memory\MemoryWriter;
use App\Models\Memory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Settings → Assistant memory: list, add, confirm a guess, remove. */
class MemoryController extends Controller
{
    public function __construct(private readonly MemoryWriter $writer) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $memories = $this->writer->ready()
            ? $user->memories()->whereNull('dismissed_at')->orderByRaw("kind = 'stated' desc")->orderByDesc('weight')->orderByDesc('id')->get()
            : collect();

        return response()->json([
            'inferences' => $user->wantsMemoryInferences(),
            'memories' => $memories->map(fn (Memory $m): array => $this->row($m))->values(),
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:' . MemoryWriter::MAX_LENGTH]]);

        return response()->json(['memory' => $this->row($this->writer->state($request->user(), $data['body'])), 'message' => 'Memory saved.'], 201, [], JSON_UNESCAPED_UNICODE);
    }

    public function confirm(Request $request, int $memory): JsonResponse
    {
        $row = $this->writer->confirm($request->user(), $this->find($request, $memory));

        return response()->json(['memory' => $this->row($row), 'message' => 'Memory kept.'], 200, [], JSON_UNESCAPED_UNICODE);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate(['inferences' => ['required', 'boolean']]);
        $user = $request->user();
        $user->preferences = [...($user->preferences ?? []), 'memoryInferences' => (bool) $data['inferences']];
        $user->save();

        return response()->json(['inferences' => $user->wantsMemoryInferences()]);
    }

    public function destroy(Request $request, int $memory): JsonResponse
    {
        $this->writer->dismiss($this->find($request, $memory));

        return response()->json(['message' => 'Memory removed.']);
    }

    private function find(Request $request, int $id): Memory
    {
        return $request->user()->memories()->whereKey($id)->firstOrFail();
    }

    /** @return array{id: int, kind: string, body: string, weight: float, band: string, supports: int} */
    private function row(Memory $memory): array
    {
        return [
            'id' => (int) $memory->id,
            'kind' => $memory->kind,
            'body' => $memory->body,
            'weight' => (float) $memory->weight,
            'band' => $memory->band(),
            'supports' => (int) $memory->supports,
        ];
    }
}
