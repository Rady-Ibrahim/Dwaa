<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RevokePersonalAccessTokenCommand extends Command
{
    protected $signature = 'sanctum:revoke-token
        {token?* : Personal access token ID(s) to revoke}
        {--user= : Revoke all tokens for the given user ID}
        {--device= : Revoke all tokens linked to the given user_device_id}
        {--dry-run : Show how many tokens would be revoked without deleting them}';

    protected $description = 'Revoke specific abusive personal access tokens without affecting other clients';

    public function handle(): int
    {
        $tokenIds = collect($this->argument('token'))
            ->flatMap(fn ($value) => explode(',', (string) $value))
            ->map(fn ($value) => (int) trim($value))
            ->filter(fn ($value) => $value > 0)
            ->unique()
            ->values();

        $userId = $this->option('user');
        $deviceId = $this->option('device');

        if ($tokenIds->isEmpty() && $userId === null && $deviceId === null) {
            $this->error('Provide a token ID, --user=<id>, or --device=<id>.');

            return self::FAILURE;
        }

        $query = DB::table('personal_access_tokens');

        if ($tokenIds->isNotEmpty()) {
            $query->whereIn('id', $tokenIds->all());
        }

        if ($userId !== null) {
            $query->where('tokenable_id', (int) $userId);
        }

        if ($deviceId !== null) {
            $query->where('user_device_id', (int) $deviceId);
        }

        if ($this->option('dry-run')) {
            $this->info("Would revoke {$query->count()} personal access token(s).");

            return self::SUCCESS;
        }

        $revoked = $query->delete();
        $this->info("Revoked {$revoked} personal access token(s).");

        return self::SUCCESS;
    }
}
