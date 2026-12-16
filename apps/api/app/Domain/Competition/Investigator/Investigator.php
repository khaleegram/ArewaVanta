<?php

namespace App\Domain\Competition\Investigator;

use App\Models\CompetitionEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The organizer's chat. The model decides which read-only questions to ask the database, in as many rounds as it
 * needs, then explains what it found. It cannot write: a fix is only ever proposed, and runs when the organizer confirms.
 */
final class Investigator
{
    private const MAX_ROUNDS = 8;

    private const MAX_LOOKUPS = 7;

    private const WRAP_UP = 'Stop looking things up now. Answer the organizer from what you have already found: lead with the answer, give the evidence in short bullets, say what is still unknown, and propose a fix only if the evidence supports it. Do not call any tool.';

    public function __construct(private readonly InvestigatorTools $tools) {}

    /**
     * @param  list<array{role: string, content: string}>  $history
     * @param  callable(array<string, mixed>): void  $emit
     * @return array{text: string, cards: list<array<string, mixed>>, steps: list<string>}
     */
    public function answer(array $history, string $question, ?string $eventId, callable $emit): array
    {
        $key = trim((string) config('services.deepseek.key'));
        abort_if($key === '', 503, 'The assistant is not configured. Add DEEPSEEK_API_KEY to the API environment.');
        $event = $eventId === null ? null : CompetitionEvent::query()->find($eventId);
        $messages = [['role' => 'system', 'content' => $this->prompt($event)], ...array_slice($history, -12), ['role' => 'user', 'content' => $question]];
        $state = new InvestigatorState;
        $cards = [];
        $steps = [];
        $calls = 0;
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $last = $round >= self::MAX_ROUNDS - 1 || $calls >= self::MAX_LOOKUPS;
            if ($last) {
                $messages[] = ['role' => 'user', 'content' => self::WRAP_UP];
            }
            $message = $this->complete($key, $messages, ! $last);
            if ($this->leakedToolCall($message)) {
                $messages[] = ['role' => 'user', 'content' => self::WRAP_UP];
                $message = $this->complete($key, $messages, false);
                if ($this->leakedToolCall($message)) {
                    return ['text' => 'I found the records shown above but could not finish the explanation. Ask me about one specific game or player and I will go through it.', 'cards' => $cards, 'steps' => $steps];
                }
            }
            $toolCalls = (array) ($message['tool_calls'] ?? []);
            if ($toolCalls === []) {
                return ['text' => trim((string) ($message['content'] ?? '')) ?: 'I could not put an answer together. Try asking it another way.', 'cards' => $cards, 'steps' => $steps];
            }
            $messages[] = ['role' => 'assistant', 'content' => $message['content'] ?? '', 'tool_calls' => $toolCalls];
            foreach (array_slice($toolCalls, 0, 4) as $call) {
                $name = (string) ($call['function']['name'] ?? '');
                $args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true);
                $args = is_array($args) ? $args : [];
                $calls++;
                try {
                    $result = $this->tools->run($name, $args, $eventId, $state);
                } catch (Throwable $exception) {
                    Log::warning('Investigator tool failed.', ['tool' => $name, 'message' => $exception->getMessage()]);
                    $result = ['data' => ['error' => 'That lookup failed. Try a different way.'], 'card' => null, 'label' => 'A lookup failed'];
                }
                $steps[] = $result['label'];
                $emit(['type' => 'step', 'label' => $result['label']]);
                if ($result['card'] !== null) {
                    $cards[] = $result['card'];
                    $emit(['type' => 'card', 'card' => $result['card']]);
                }
                $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($call['id'] ?? ''), 'content' => mb_substr((string) json_encode($result['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 14000)];
            }
        }

        return ['text' => 'I looked at '.$calls.' things but could not finish. Ask me about one player, team or game at a time.', 'cards' => $cards, 'steps' => $steps];
    }

    /** @param array<string, mixed> $message */
    private function leakedToolCall(array $message): bool
    {
        return empty($message['tool_calls']) && str_contains((string) ($message['content'] ?? ''), 'DSML');
    }

    /** @return array<string, mixed> */
    private function complete(string $key, array $messages, bool $allowTools): array
    {
        try {
            $payload = ['model' => config('services.deepseek.model'), 'temperature' => 0.2, 'max_tokens' => 1800, 'thinking' => ['type' => 'disabled'], 'messages' => $messages];
            if ($allowTools) {
                $payload['tools'] = InvestigatorTools::definitions();
                $payload['tool_choice'] = 'auto';
            }
            $response = Http::withToken($key)->acceptJson()->connectTimeout(10)->timeout(60)
                ->post(rtrim((string) config('services.deepseek.base_url'), '/').'/chat/completions', $payload);
            abort_unless($response->successful(), 503, 'The language service did not answer. Try again in a moment.');

            return (array) $response->json('choices.0.message', []);
        } catch (Throwable $exception) {
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
            Log::warning('Investigator request failed.', ['message' => $exception->getMessage()]);
            abort(503, 'I could not reach the language service just now. Try again.');
        }
    }

    private function prompt(?CompetitionEvent $event): string
    {
        $scope = $event === null ? 'No competition is selected; ask for event_id only if a tool needs it.' : "The organizer is looking at the competition “{$event->title}” (event_id {$event->id}); tools use it by default.";

        return <<<PROMPT
You are the results investigator for ArewaVanta, a Call of Duty Mobile scrim platform. The organizer talks to you on a phone. {$scope}

How you work
- You answer from the database through your tools, never from memory or guesses. Search first (find_players, find_squads), then open the report you need. Chain the lookups the question needs, but be efficient: at most six, then answer. Do not open every game; open the few that explain the gap.
- To explain a missing or low number, trace it: compare a player's games with his squad's games (squad_games_without_him), team kills versus credited players (kills_without_a_player), look-alike profiles (the same person recorded under two profiles), aliases, and who saved the game and when (history). Say what you found, where the evidence is, and the most likely cause.
- Platform rules: a printed name can be a different spelling of a player; kills belong to a profile; team totals are kept even when player kills are unknown. Never invent kills, placements or identities. If the evidence is thin, say what is unknown.
- Teams register day by day: registration_report shows who registered a day (slot and starting four) and who did not, or one team's recent registrations and no-shows. Use it for "who is playing Saturday" and for a player or team that seems to be missing.
- You can propose a fix with propose_action (merge duplicate profiles, remember an alias). It is only a proposal until the organizer taps Confirm: never say it was done. Propose only when the evidence supports it, and say why in one sentence.
- Tables of games are already shown to the organizer as cards, so do not repeat whole tables. Summarise: lead with the answer, then the evidence in short bullets, then what to do next.

Style: short, plain, warm, phone-sized. Use **bold** for names and numbers that matter and "- " bullets. No headings, no markdown tables, no preamble like "Sure!". Dates as e.g. Fri 4 Dec · G2. If the question is not about the results data, say you only help with the results.
PROMPT;
    }
}
