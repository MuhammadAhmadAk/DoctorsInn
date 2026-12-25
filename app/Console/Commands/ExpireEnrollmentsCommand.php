<?php

namespace App\Console\Commands;

use App\Models\Enrollment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ExpireEnrollmentsCommand extends Command
{
    protected $signature = 'enrollments:expire {--chunk=500 : Number of enrollments to process per batch} {--dry-run : Report eligible enrollments without changing status}';

    protected $description = 'Transition active enrollments whose expiry timestamp has passed to the expired status.';

    public function handle(): int
    {
        $chunkSize = max(1, min(2000, (int) $this->option('chunk')));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now();

        $eligible = 0;
        $expired = 0;

        Enrollment::query()
            ->where('status', Enrollment::STATUS_ACTIVE)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $cutoff)
            ->select(['id', 'user_id', 'course_id'])
            ->chunkById($chunkSize, function ($rows) use ($cutoff, $dryRun, &$eligible, &$expired) {
                foreach ($rows as $row) {
                    $eligible++;

                    if ($dryRun) {
                        continue;
                    }

                    $updated = Enrollment::query()
                        ->whereKey($row->id)
                        ->where('status', Enrollment::STATUS_ACTIVE)
                        ->whereNotNull('expires_at')
                        ->where('expires_at', '<=', $cutoff)
                        ->update([
                            'status' => Enrollment::STATUS_EXPIRED,
                            'updated_at' => $cutoff,
                        ]);

                    if (! $updated) {
                        continue;
                    }

                    $expired++;
                    Cache::forget('lecture-access:' . $row->user_id . ':' . (int) $row->course_id);
                    Cache::forget('lecture-access:' . $row->user_id . ':0');
                }
            }, 'id');

        if ($dryRun) {
            $this->info("{$eligible} active enrollment(s) would be marked expired.");

            return self::SUCCESS;
        }

        $this->info("{$expired} enrollment(s) marked expired ({$eligible} eligible record(s) scanned).");

        return self::SUCCESS;
    }
}
