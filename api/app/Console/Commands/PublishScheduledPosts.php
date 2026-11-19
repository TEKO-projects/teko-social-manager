<?php

namespace App\Console\Commands;

use App\Http\Controllers\ScheduledPostController;
use App\Models\ScheduledPost;
use Illuminate\Console\Command;

class PublishScheduledPosts extends Command
{
    protected $signature   = 'posts:publish-scheduled';
    protected $description = 'Publish scheduled posts that are due';

    public function handle(ScheduledPostController $controller): void
    {
        // Vencidos: a su hora, o a la hora de su reintento si falló antes por un error temporal.
        $due = ScheduledPost::where('status', 'pending')
            ->where(fn ($q) => $q->where(fn ($q) => $q->whereNull('retry_at')->where('scheduled_at', '<=', now()))
                ->orWhere('retry_at', '<=', now()))
            ->get();

        if ($due->isEmpty()) {
            $this->line('No posts due.');
            return;
        }

        foreach ($due as $post) {
            // Atomic claim: only proceed if THIS process sets the error_message flag
            $claimed = ScheduledPost::where('id', $post->id)
                ->where('status', 'pending')
                ->whereNull('error_message')
                ->update(['error_message' => '__publishing__']);

            if ($claimed === 0) {
                $this->line("Post #{$post->id} already claimed, skipping.");
                continue;
            }

            // Clear the flag before actual publish
            $post->update(['error_message' => null]);

            try {
                $controller->publishNow($post, retry: true);
                $this->info("Published post #{$post->id}");
            } catch (\Throwable $e) {
                $this->error("Failed post #{$post->id}: {$e->getMessage()}");
            }
        }
    }
}
