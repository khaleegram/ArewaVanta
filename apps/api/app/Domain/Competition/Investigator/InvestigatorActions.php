<?php

namespace App\Domain\Competition\Investigator;

use App\Domain\Competition\OrganizationPermissions;
use App\Domain\Competition\PlayerNameSearch;
use App\Domain\Directory\MergePlayerProfiles;
use App\Models\AuditLog;
use App\Models\InvestigatorChat;
use App\Models\Player;
use App\Models\PlayerAlias;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Runs a fix the organizer confirmed in the chat. */
final class InvestigatorActions
{
    public function __construct(private readonly MergePlayerProfiles $merge, private readonly OrganizationPermissions $permissions) {}

    /** @return array<string, mixed> the updated card */
    public function confirm(User $actor, InvestigatorChat $chat, string $actionId): array
    {
        abort_unless($this->permissions->canManageAll($actor), 403);

        return DB::transaction(function () use ($actor, $chat, $actionId): array {
            $chat = InvestigatorChat::query()->lockForUpdate()->findOrFail($chat->id);
            $messages = $chat->messages;
            foreach ($messages as $mi => $message) {
                foreach ($message['cards'] ?? [] as $ci => $card) {
                    if (($card['type'] ?? null) !== 'action' || ($card['id'] ?? null) !== $actionId) {
                        continue;
                    }
                    abort_unless(($card['status'] ?? '') === 'pending', 409, 'That fix was already handled.');
                    $params = (array) $card['params'];
                    $done = match ($card['kind']) {
                        'merge_players' => $this->mergePlayers($actor, $params),
                        'add_alias' => $this->addAlias($actor, $params),
                        default => abort(422, 'Unknown fix.'),
                    };
                    $card['status'] = 'done';
                    $card['result'] = $done;
                    $messages[$mi]['cards'][$ci] = $card;
                    $chat->update(['messages' => $messages]);

                    return $card;
                }
            }
            abort(404, 'That fix is no longer in this chat.');
        });
    }

    /** @param array<string, mixed> $params */
    private function mergePlayers(User $actor, array $params): string
    {
        $source = Player::query()->findOrFail((string) $params['source_id']);
        $target = Player::query()->findOrFail((string) $params['target_id']);
        $result = $this->merge->handle($source, $target);
        $this->audit($actor, 'investigator.players_merged', $target->id, ['source' => $source->current_ign, 'source_id' => $source->id], ['target' => $target->current_ign, 'result' => $result]);

        return "Merged {$source->current_ign} into {$target->current_ign}: {$result['results']} game result(s) moved.";
    }

    /** @param array<string, mixed> $params */
    private function addAlias(User $actor, array $params): string
    {
        $player = Player::query()->findOrFail((string) $params['player_id']);
        $alias = mb_substr(trim((string) $params['alias']), 0, 100);
        PlayerAlias::query()->updateOrCreate(['player_id' => $player->id, 'alias_key' => PlayerNameSearch::key($alias)], ['alias' => $alias, 'source' => 'organizer']);
        $this->audit($actor, 'investigator.alias_added', $player->id, [], ['alias' => $alias]);

        return "“{$alias}” now always means {$player->current_ign}.";
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function audit(User $actor, string $action, string $entityId, array $before, array $after): void
    {
        AuditLog::query()->create(['actor_user_id' => $actor->id, 'action' => $action, 'entity_type' => 'player', 'entity_id' => $entityId, 'before_data' => $before, 'after_data' => $after, 'reason' => 'Confirmed in the assistant chat', 'occurred_at' => now()]);
    }
}
