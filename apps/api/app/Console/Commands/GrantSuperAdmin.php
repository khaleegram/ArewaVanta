<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Enums\RoleScope;
use App\Models\AuditLog;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class GrantSuperAdmin extends Command
{
    protected $signature = 'arewavanta:grant-super-admin {email : Existing account email}';

    protected $description = 'Grant super administrator access to an existing account';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user === null) {
            $this->error('No account exists with that email. Create the account first, then grant super admin.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user): void {
            $assignment = RoleAssignment::query()->firstOrCreate(
                ['user_id' => $user->id, 'role' => Role::SuperAdmin->value, 'scope_type' => RoleScope::Global->value, 'scope_id' => '*'],
                ['assigned_by' => null],
            );
            if ($assignment->wasRecentlyCreated) {
                AuditLog::query()->create([
                    'actor_user_id' => null,
                    'action' => 'super_admin_granted',
                    'entity_type' => 'user',
                    'entity_id' => (string) $user->id,
                    'after_data' => ['role' => Role::SuperAdmin->value, 'scope_type' => RoleScope::Global->value],
                    'occurred_at' => now(),
                ]);
            }
        });

        $this->info('Super administrator access granted to '.$user->email.'.');

        return self::SUCCESS;
    }
}
