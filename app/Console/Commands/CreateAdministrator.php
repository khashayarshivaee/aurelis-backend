<?php

namespace App\Console\Commands;

use App\Models\User;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

class CreateAdministrator extends Command
{
    protected $signature = 'aurelis:create-admin';

    protected $description = 'Create the first active administrator interactively';

    public function handle(): int
    {
        if (! $this->input->isInteractive() || User::where('role', 'administrator')->exists()) {
            $this->error('Requires interactive input and no existing administrator.');

            return self::FAILURE;
        }
        $name = trim((string) $this->ask('Name'));
        $email = mb_strtolower(trim((string) $this->ask('Email')));
        $password = $this->secret('Password', false);
        $password_confirmation = $this->secret('Confirm password', false);
        $validator = Validator::make(compact('name', 'email', 'password', 'password_confirmation'), [
            'name' => 'required|string|max:255', 'email' => 'required|email|max:255|unique:users',
            'password' => ['required', 'string', 'min:12', 'confirmed', fn (string $attribute, string $value, Closure $fail) => strlen($value) > 72 ? $fail('Use at most 72 bytes.') : null],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        return Cache::lock('provision-first-admin', 30)->block(5, function () use ($name, $email, $password): int {
            if (User::where('role', 'administrator')->exists()) {
                return self::FAILURE;
            }
            $user = new User(compact('name', 'email', 'password'));
            $user->role = 'administrator';
            $user->is_active = true;
            $user->saveOrFail();
            $this->info('Administrator created.');

            return self::SUCCESS;
        });
    }
}
