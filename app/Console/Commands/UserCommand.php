<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

#[Signature('migrator:user {email? : The email address to sign in with} {--name= : Display name}')]
#[Description('Create a login for the tool, or reset an existing user\'s password')]
class UserCommand extends Command
{
    public function handle(): int
    {
        $email = strtolower($this->argument('email') ?? text('Email address', required: true));
        $existing = User::where('email', $email)->first();

        $name = $this->option('name') ?? ($existing?->name ?? text('Name', default: ucfirst(strtok($email, '@')), required: true));
        $secret = password($existing ? 'New password' : 'Password', required: true);

        $validator = Validator::make(
            ['email' => $email, 'password' => $secret],
            ['email' => ['required', 'email'], 'password' => ['required', Password::defaults()]],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        // There is no self-registration, so there is nobody to verify the address but us.
        $user = $existing ?? new User;
        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'password' => $secret,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $this->components->info($existing ? "Password reset for {$email}." : "User {$email} created.");

        return self::SUCCESS;
    }
}
