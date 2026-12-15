<?php

namespace App\Console\Commands;

use App\Domain\Identity\IdentityAssist;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class IssueIdentityAssist extends Command
{
    protected $signature = 'madn:identity-assist {user : Registered account UUID} {purpose : verify-phone or reset-password} {--case= : Non-sensitive operator case reference}';

    protected $description = 'Issue a short-lived one-time code after manual identity verification by an authorized local operator';

    public function handle(): int
    {
        try {
            $input = Validator::make([
                'user' => $this->argument('user'), 'purpose' => $this->argument('purpose'), 'case' => $this->option('case'),
            ], [
                'user' => ['required', 'uuid'],
                'purpose' => ['required', Rule::in(IdentityAssist::PURPOSES)],
                'case' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._-]+$/D'],
            ])->validate();

            if (! User::query()->whereKey($input['user'])->exists()) {
                $this->error('Account not found.');

                return self::FAILURE;
            }
            if (! $this->confirm('Verified account identity and phone possession out of band, and authorized this exact purpose?')) {
                return self::FAILURE;
            }

            $code = IdentityAssist::issue($input['user'], $input['purpose'], $input['case']);
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('One-time code (15 minutes). Deliver privately to the verified account holder; do not log or record it:');
        $this->line($code);

        return self::SUCCESS;
    }
}
