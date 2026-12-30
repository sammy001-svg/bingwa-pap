<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CreateStaff extends Command
{
    protected $signature = 'bingwa:staff {phone} {name} {role=admin : admin, finance or support}';

    protected $description = 'Create a staff account, or set a new password for an existing one';

    public function handle(): int
    {
        $phone = Phone::normalize($this->argument('phone'));
        $role = Role::tryFrom($this->argument('role'));
        if (! $phone || ! $role?->isStaff()) {
            $this->error('Use a Kenyan mobile number and one of: admin, finance, support.');

            return self::FAILURE;
        }

        $user = User::firstOrNew(['phone' => $phone]);
        if ($user->exists && ! $user->role->isStaff()) {
            $this->error('That number belongs to a customer or agent account.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('Password (at least 12 characters)');
        if (strlen($password) < 12 || strlen($password) > 72 || $password !== $this->secret('Type it again')) {
            $this->error('Passwords must match and be 12 to 72 characters.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $role, $password) {
            $user->forceFill(['name' => $this->argument('name'), 'password' => $password, 'role' => $role, 'phone_verified_at' => now()])->save();
            DB::table('sessions')->where('user_id', $user->id)->delete();
            AuditLog::record('staff.saved', $user, ['role' => $role->value, 'via' => 'server command']);
        });
        $this->info("Saved {$role->value} account.");

        return self::SUCCESS;
    }
}
