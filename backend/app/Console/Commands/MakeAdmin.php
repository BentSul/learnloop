<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Gives existing accounts the admin role (admins can manage every course's topics and
 * Canvas mappings). The account must already be registered.
 *
 *   php artisan learnloop:make-admin you@ashesi.edu.gh other@ashesi.edu.gh
 */
class MakeAdmin extends Command
{
    protected $signature = 'learnloop:make-admin {emails* : Email addresses of registered accounts} {--role=admin : Role to assign (admin, lecturer, or student)}';

    protected $description = 'Set the LearnLoop role (admin, lecturer, or student) on registered accounts';

    public function handle(): int
    {
        $role = strtolower(trim((string) $this->option('role')));
        if (! in_array($role, ['admin', 'lecturer', 'student'], true)) {
            $this->error('Role must be admin, lecturer, or student.');

            return self::FAILURE;
        }

        foreach ((array) $this->argument('emails') as $email) {
            $email = trim((string) $email);
            if ($email === '') {
                continue;
            }

            $user = User::where('email', $email)->first();
            if ($user === null) {
                $this->warn("No account for {$email} yet: register it first.");
                continue;
            }

            $user->forceFill(['role' => $role])->save();
            $article = $role === 'admin' ? 'an' : 'a';
            $this->info("{$email} is now {$article} {$role}.");
        }

        return self::SUCCESS;
    }
}
