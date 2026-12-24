<?php

namespace App\Console\Commands;

use App\Domain\Identity\AccountRecovery;
use App\Domain\Identity\Registration;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class RecoverAccount extends Command
{
    protected $signature = 'madn:recover-account {user} {--case=} {--phone=} {--owner-offline : Attest independent offline verification for an organization owner}';

    protected $description = 'Issue a one-time recovery code after independent manual identity and phone verification';

    public function handle(): int
    {
        $input = Validator::make(['user' => $this->argument('user'), 'phone' => Registration::normalizePhone($this->option('phone')), 'case' => $this->option('case')], [
            'user' => ['required', 'uuid'], 'phone' => Registration::phoneRules(),
            'case' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/D'],
        ]);
        if ($input->fails()) {
            $this->error('A valid account UUID, verified phone and non-sensitive case reference are required.');

            return self::FAILURE;
        }
        $data = $input->validated();
        $owner = DB::table('organization_memberships')->where('user_id', $data['user'])->where('is_owner', true)->exists();
        if ($owner && ! $this->option('owner-offline')) {
            $this->error('Owner recovery requires the explicit offline procedure.');

            return self::FAILURE;
        }
        if (! $this->confirm($owner
            ? 'Independently verified owner identity, authority and phone possession offline, recorded the case, and authorized revoking every session?'
            : 'Verified account identity and phone possession out of band, recorded the case, and authorized revoking every session?')) {
            return self::FAILURE;
        }
        try {
            $code = AccountRecovery::issue($data['user'], $data['case'], $data['phone'], offlineOwner: (bool) $this->option('owner-offline'));
        } catch (Throwable) {
            $this->error('Recovery was refused. Check the account, phone ownership and operator case.');

            return self::FAILURE;
        }
        $this->info('One-time recovery code, expires in 15 minutes. Deliver privately; never log it:');
        $this->line($code);

        return self::SUCCESS;
    }
}
