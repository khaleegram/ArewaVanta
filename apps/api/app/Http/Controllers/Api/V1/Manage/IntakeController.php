<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Domain\Competition\Intake\IntakeBoard;
use App\Domain\Competition\Intake\IntakeDrafts;
use App\Domain\Competition\Intake\PublishIntakeDraft;
use App\Domain\Competition\ResultPermissions;
use App\Http\Controllers\Controller;
use App\Models\CompetitionEvent;
use App\Models\IntakeDraft;
use App\Models\IntakeFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class IntakeController extends Controller
{
    public function __construct(private readonly ResultPermissions $permissions, private readonly IntakeDrafts $drafts) {}

    public function board(Request $request, CompetitionEvent $event, IntakeBoard $board): JsonResponse
    {
        abort_unless($this->permissions->canManage($request->user(), $event), 403);

        return response()->json(['data' => $board->forEvent($event)], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function store(Request $request, CompetitionEvent $event): JsonResponse
    {
        abort_unless($this->permissions->canManage($request->user(), $event), 403);
        $data = $request->validate([
            'match_id' => ['nullable', 'ulid'],
            'images' => ['required', 'array', 'min:1', 'max:40'],
            'images.*' => ['required', 'file', 'image', 'mimes:jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ]);
        $draft = $this->drafts->start($request->user(), $event, $request->file('images'), $data['match_id'] ?? null);
        app()->terminating(function () use ($draft): void {
            set_time_limit(240);
            $this->drafts->process($draft);
        });

        return $this->respond($draft, 202);
    }

    public function show(Request $request, IntakeDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);

        return $this->respond($draft);
    }

    public function update(Request $request, IntakeDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        $data = $request->validate(['version' => ['required', 'integer', 'min:1'], 'ops' => ['required', 'array', 'min:1', 'max:40'], 'ops.*' => ['required', 'array']]);

        return $this->respond($this->drafts->edit($request->user(), $draft, $data['version'], $data['ops']));
    }

    public function publish(Request $request, IntakeDraft $draft, PublishIntakeDraft $publish): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        $result = $publish->handle($request->user(), $draft);

        return response()->json(['data' => ['draft' => $this->drafts->resource($draft->refresh()), 'result' => $result]]);
    }

    public function destroy(Request $request, IntakeDraft $draft): JsonResponse
    {
        $this->authorizeDraft($request, $draft);
        $this->drafts->discard($request->user(), $draft);

        return $this->respond($draft->refresh());
    }

    public function file(Request $request, IntakeDraft $draft, IntakeFile $file): StreamedResponse
    {
        $this->authorizeDraft($request, $draft);
        abort_unless($file->draft_id === $draft->id, 404);

        return Storage::disk($file->disk)->response($file->path, $file->name, ['Content-Type' => $file->mime, 'Cache-Control' => 'private, max-age=3600']);
    }

    private function authorizeDraft(Request $request, IntakeDraft $draft): void
    {
        abort_unless($this->permissions->canManage($request->user(), CompetitionEvent::query()->findOrFail($draft->event_id)), 403);
    }

    private function respond(IntakeDraft $draft, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->drafts->resource($draft)], $status, ['Cache-Control' => 'private, no-store']);
    }
}
