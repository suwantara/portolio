<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\Console\Input\ArgvInput;

#[Signature('app:create-admin
    {email : The email address for the administrator}
    {--name=Administrator : The name for the administrator}
    {--password-stdin : Read the password from standard input}')]
#[Description('Create the administrator account')]
class CreateAdmin extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $email = (string) $this->argument('email');
        $name = (string) $this->option('name');
        $password = $this->resolvePassword();

        if ($password === null) {
            return self::FAILURE;
        }

        $validator = Validator::make(compact('name', 'email', 'password'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => [
                'required',
                'string',
                Password::min(12)->mixedCase()->letters()->numbers()->symbols(),
            ],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ]);

        $user->forceFill([
            'email_verified_at' => now(),
            'is_admin' => true,
        ])->save();

        $this->info("Administrator [{$email}] created.");

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        if ($this->option('password-stdin')) {
            $input = stream_get_contents(STDIN);

            if ($input === false || $input === '') {
                $this->error('No password received on standard input.');

                return null;
            }

            return rtrim($input, "\r\n");
        }

        $environmentPassword = getenv('ADMIN_PASSWORD');

        if (is_string($environmentPassword) && $environmentPassword !== '') {
            return $environmentPassword;
        }

        if (! $this->input->isInteractive()) {
            $this->error('No password provided. Use --password-stdin, set ADMIN_PASSWORD, or run interactively.');

            return null;
        }

        if ($this->input instanceof ArgvInput && (! defined('STDIN') || ! @stream_isatty(STDIN))) {
            $this->error('No password provided: standard input is not a TTY. Use --password-stdin, set ADMIN_PASSWORD, or pass --no-interaction in automation.');

            return null;
        }

        return (string) $this->secret('Password');
    }
}
