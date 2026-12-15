<?php

namespace App\Console\Commands;

use App\Support\Mp4Faststart;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class FaststartVideos extends Command
{
    protected $signature = 'media:faststart-videos';

    protected $description = 'Put the index of every uploaded MP4/MOV video first, so it starts playing while it downloads';

    public function handle(): int
    {
        $rewritten = 0;
        $unchanged = 0;

        foreach (File::allFiles(public_path('uploads')) as $file) {
            if (! in_array(strtolower($file->getExtension()), ['mp4', 'm4v', 'mov'], true)) {
                continue;
            }

            if (Mp4Faststart::apply($file->getPathname())) {
                $rewritten++;
                $this->line('  fixed: ' . $file->getRelativePathname());
            } else {
                $unchanged++;
            }
        }

        $this->info("Videos: {$rewritten} fixed, {$unchanged} already playable while downloading (or not convertible).");

        return self::SUCCESS;
    }
}
