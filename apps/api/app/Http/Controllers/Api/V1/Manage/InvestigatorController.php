<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Competition\Investigator\Investigator;
use App\Domain\Competition\Investigator\InvestigatorActions;
use App\Domain\Competition\OrganizationPermissions;
use App\Http\Controllers\Controller;
use App\Models\InvestigatorChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class InvestigatorController extends Controller
{
    public function __construct(private readonly OrganizationPermissions $permissions) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeUser($request);
        $chats = InvestigatorChat::query()->where('user_id', $request->user()->id)->orderByDesc('updated_at')->limit(40)->get(['id', 'title', 'event_id', 'updated_at']);

        return $this->json(['data' => $chats]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeUser($request);
        $data = $request->validate(['event_id' => ['nullable', 'string', 'max:26']]);
        $chat = InvestigatorChat::query()->create(['user_id' => $request->user()->id, 'event_id' => $data['event_id'] ?? null, 'messages' => []]);

        return $this->json(['data' => $this->resource($chat)], 201);
    }

    public function show(Request $request, InvestigatorChat $chat): JsonResponse
    {
        $this->authorizeChat($request, $chat);

        return $this->json(['data' => $this->resource($chat)]);
    }

    public function destroy(Request $request, InvestigatorChat $chat): JsonResponse
    {
        $this->authorizeChat($request, $chat);
        $chat->delete();

        return $this->json(['data' => ['deleted' => true]]);
    }

    public function send(Request $request, InvestigatorChat $chat, Investigator $investigator): StreamedResponse
    {
        $this->authorizeChat($request, $chat);
        $data = $request->validate(['text' => ['required', 'string', 'max:1500'], 'event_id' => ['nullable', 'string', 'max:26']]);
        $eventId = $data['event_id'] ?? $chat->event_id;
        $history = collect($chat->messages)->map(fn (array $m): array => ['role' => $m['role'], 'content' => (string) $m['text']])->filter(fn (array $m): bool => $m['content'] !== '')->values()->all();

        return response()->stream(function () use ($chat, $investigator, $data, $eventId, $history): void {
            set_time_limit(150);
            $send = function (array $event): void {
                echo 'data: '.json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            };
            $send(['type' => 'start']);
            try {
                $answer = $investigator->answer($history, $data['text'], $eventId, $send);
                $cards = $answer['cards'];
                $messages = $chat->messages;
                $messages[] = ['role' => 'user', 'text' => $data['text'], 'at' => now()->toIso8601String()];
                $messages[] = ['role' => 'assistant', 'text' => $answer['text'], 'cards' => $cards, 'steps' => $answer['steps'], 'at' => now()->toIso8601String()];
                $chat->update(['messages' => $messages, 'event_id' => $eventId ?? $chat->event_id, 'title' => $chat->title === 'New chat' ? Str::limit($data['text'], 60, '…') : $chat->title]);
                $send(['type' => 'answer', 'text' => $answer['text'], 'cards' => $cards, 'title' => $chat->title]);
            } catch (\Throwable $exception) {
                $send(['type' => 'error', 'message' => $exception instanceof HttpExceptionInterface ? $exception->getMessage() : 'Something went wrong. Try again.']);
            }
            $send(['type' => 'done']);
        }, 200, ['Content-Type' => 'text/event-stream', 'Cache-Control' => 'no-cache, private', 'X-Accel-Buffering' => 'no', 'Connection' => 'keep-alive']);
    }

    public function confirm(Request $request, InvestigatorChat $chat, string $action, InvestigatorActions $actions): JsonResponse
    {
        $this->authorizeChat($request, $chat);

        return $this->json(['data' => $actions->confirm($request->user(), $chat, $action)]);
    }

    /** @return array<string, mixed> */
    private function resource(InvestigatorChat $chat): array
    {
        return ['id' => $chat->id, 'title' => $chat->title, 'event_id' => $chat->event_id, 'messages' => $chat->messages, 'updated_at' => $chat->updated_at?->toIso8601String()];
    }

    private function authorizeUser(Request $request): void
    {
        abort_unless($this->permissions->canManageAll($request->user()), 403, 'The assistant is for organizers.');
    }

    private function authorizeChat(Request $request, InvestigatorChat $chat): void
    {
        $this->authorizeUser($request);
        abort_unless($chat->user_id === $request->user()->id, 404);
    }

    /** @param array<string, mixed> $body */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'private, no-store']);
    }
}
