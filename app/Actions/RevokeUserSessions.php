<?php

namespace App\Actions;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class RevokeUserSessions
{
    /**
     * Revoke the user's stored sessions for the database driver.
     *
     * File, array, and cookie drivers are invalidated by the auth.session
     * middleware when the stored password hash no longer matches.
     */
    public function handle(User $user, ?string $exceptSessionId = null): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when(
                $exceptSessionId !== null,
                fn ($query) => $query->where('id', '!=', $exceptSessionId),
            )
            ->delete();
    }
}
