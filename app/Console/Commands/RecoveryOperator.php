<?php

namespace App\Console\Commands;

use App\Domain\Identity\Audit;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class RecoveryOperator extends Command
{
    protected $signature = 'madn:recovery-operator {user} {--case=} {--revoke}';

    protected $description = 'Grant or revoke explicit global recovery authority from the authorized operator console';

    public function handle(): int
    {
        $validator = Validator::make(['user' => $this->argument('user'), 'case' => $this->option('case')], [
            'user' => ['required', 'uuid'], 'case' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/D'],
        ]);
        if ($validator->fails()) {
            $this->error('A registered UUID and non-sensitive case reference are required.');

            return self::FAILURE;
        }
        $data = $validator->validated();
        $user = User::find($data['user']);
        if (! $user || (! $this->option('revoke') && ($user->phone_verified_at === null || $user->mfa_secret === null))) {
            $this->error('A verified account with enrolled MFA is required for a grant.');

            return self::FAILURE;
        }
        if (! $this->confirm('Independently authorized this global recovery role and recorded the operator case?')) {
            return self::FAILURE;
        }
        DB::transaction(function () use ($data): void {
            if ($this->option('revoke')) {
                DB::table('identity_recovery_operators')->where('user_id', $data['user'])->update(['revoked_at' => now()]);
            } else {
                DB::table('identity_recovery_operators')->updateOrInsert(['user_id' => $data['user']], [
                    'case_reference' => $data['case'], 'granted_at' => now(), 'revoked_at' => null,
                ]);
            }
            Audit::record($this->option('revoke') ? 'identity.recovery_operator_revoked' : 'identity.recovery_operator_granted', null,
                subjectId: $data['user'], details: ['case' => $data['case'], 'source' => 'operator_console']);
        });
        $this->info('Recovery authority updated.');

        return self::SUCCESS;
    }
}
