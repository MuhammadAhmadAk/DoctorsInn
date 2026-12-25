<?php

namespace App\Console\Commands;

use App\Models\Announcement;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PublishDueAnnouncementsCommand extends Command
{
    protected $signature = 'announcements:publish-due {--chunk=200 : Number of announcements to scan per batch} {--dry-run : Report due announcements without publishing them}';

    protected $description = 'Publish scheduled announcements whose publication time has been reached and that have not expired.';

    public function handle(AuditLogger $audit): int
    {
        $chunkSize = max(1, min(2000, (int) $this->option('chunk')));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now();

        $eligible = 0;
        $published = 0;

        $this->dueQuery($cutoff)
            ->select(['id'])
            ->chunkById($chunkSize, function ($rows) use ($cutoff, $dryRun, $audit, &$eligible, &$published) {
                foreach ($rows as $row) {
                    $eligible++;

                    if ($dryRun) {
                        continue;
                    }

                    $didPublish = DB::transaction(function () use ($row, $cutoff, $audit) {
                        $announcement = $this->dueQuery($cutoff)
                            ->whereKey($row->id)
                            ->lockForUpdate()
                            ->first();

                        if (! $announcement) {
                            return false;
                        }

                        $before = $this->snapshot($announcement);
                        $announcement->status = Announcement::STATUS_PUBLISHED;
                        $announcement->save();

                        $audit->recordFor(null, 'announcement.auto_published', $announcement, $before, $this->snapshot($announcement), [
                            'title' => $announcement->title,
                            'source' => 'system',
                            'trigger' => 'scheduled_publication',
                        ]);

                        return true;
                    });

                    if ($didPublish) {
                        $published++;
                    }
                }
            }, 'id');

        if ($dryRun) {
            $this->info("{$eligible} scheduled announcement(s) would be published.");

            return self::SUCCESS;
        }

        $this->info("{$published} scheduled announcement(s) published ({$eligible} eligible record(s) scanned).");

        return self::SUCCESS;
    }

    protected function dueQuery($cutoff)
    {
        return Announcement::query()
            ->where('status', Announcement::STATUS_SCHEDULED)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $cutoff)
            ->where(function ($query) use ($cutoff) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', $cutoff);
            });
    }

    protected function snapshot(Announcement $announcement): array
    {
        return [
            'title' => $announcement->title,
            'status' => $announcement->status,
            'audience_type' => $announcement->audience_type,
            'course_id' => $announcement->course_id,
            'published_at' => $announcement->published_at?->toDateTimeString(),
            'expires_at' => $announcement->expires_at?->toDateTimeString(),
        ];
    }
}
