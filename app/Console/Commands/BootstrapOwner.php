<?php

namespace App\Console\Commands;

use App\Domain\Identity\Audit;
use App\Domain\Identity\Registration;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class BootstrapOwner extends Command
{
    protected $signature = 'madn:bootstrap-owner';

    protected $description = 'Create the first organization and owner via an authorized local console';

    public function handle(): int
    {
        if (DB::table('organization_memberships')->where('is_owner', true)->exists()) {
            $this->error('An owner already exists. Bootstrap is disabled.');

            return self::FAILURE;
        }

        $organization = $this->ask('Organization name');
        $slug = $this->ask('Organization slug');
        $name = $this->ask('Owner name');
        $phone = $this->ask('Owner phone');
        $password = $this->secret('Owner password (at least 12 characters)');
        $confirmation = $this->secret('Confirm password');

        if (! $this->confirm('Verified the owner identity and phone possession out of band?')) {
            return self::FAILURE;
        }

        try {
            $data = Validator::make(['name' => $organization, 'slug' => $slug], [
                'name' => ['required', 'string', 'max:160'],
                'slug' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/D'],
            ])->validate();

            DB::transaction(function () use ($data, $name, $phone, $password, $confirmation): void {
                DB::statement('LOCK TABLE organization_memberships IN SHARE ROW EXCLUSIVE MODE');
                if (DB::table('organization_memberships')->where('is_owner', true)->exists()) {
                    throw ValidationException::withMessages(['owner' => 'An owner already exists.']);
                }

                $user = Registration::create(['name' => $name, 'phone' => $phone, 'password' => $password, 'password_confirmation' => $confirmation]);
                $user->forceFill(['phone_verified_at' => now()])->save();
                $id = DB::table('organizations')->insertGetId([...$data, 'created_at' => now(), 'updated_at' => now()]);
                DB::table('organization_memberships')->insert([
                    'organization_id' => $id,
                    'user_id' => $user->id,
                    'is_owner' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                Audit::record('owner.bootstrapped', $user->id, $id, $user->id);
            });
        } catch (ValidationException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (UniqueConstraintViolationException) {
            $this->error('Organization or phone already exists; no account was changed.');

            return self::FAILURE;
        }

        $this->info('Owner created. Sign in using the registered phone.');

        return self::SUCCESS;
    }
}
