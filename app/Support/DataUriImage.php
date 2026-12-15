<?php

namespace App\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Turns a picture sent inline as a base64 data URI into a file under public/, so pages and API
 * responses carry a short URL (which the browser caches and /media/optimize can shrink) instead
 * of the whole picture.
 */
class DataUriImage
{
    /**
     * Saves the picture in $value under public/$directory and returns its URL path, such as
     * "/uploads/collections/3f…9a.webp". The file is named after its content, so saving the same
     * picture again reuses the file. Anything other than a base64 JPEG, PNG, GIF, WebP or AVIF
     * comes back unchanged, and so does a picture that could not be written.
     */
    public static function store(?string $value, string $directory): ?string
    {
        if ($value === null || ! preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $value, $prefix)) {
            return $value;
        }

        $bytes = base64_decode(substr($value, strlen($prefix[0])), true);
        $extension = is_string($bytes) && $bytes !== '' ? self::extension($bytes) : null;

        if ($extension === null) {
            return $value; // not a picture we serve as a file (SVG, say, can carry scripts)
        }

        $directory = trim(str_replace('\\', '/', $directory), '/');
        $name = substr(hash('sha256', $bytes), 0, 32) . '.' . $extension;
        $absolute = public_path($directory . '/' . $name);

        if (! is_file($absolute)) {
            File::ensureDirectoryExists(dirname($absolute));

            // Written aside, then moved into place, so the file is never seen half written
            $temporary = $absolute . '.' . Str::random(8) . '.tmp';
            if (@file_put_contents($temporary, $bytes) !== strlen($bytes) || ! @rename($temporary, $absolute)) {
                @unlink($temporary);

                return $value;
            }
        }

        return '/' . $directory . '/' . $name;
    }

    private static function extension(string $bytes): ?string
    {
        $type = @getimagesizefromstring($bytes)[2] ?? null;

        return match (true) {
            $type === IMAGETYPE_JPEG => 'jpg',
            $type === IMAGETYPE_PNG => 'png',
            $type === IMAGETYPE_GIF => 'gif',
            $type === IMAGETYPE_WEBP => 'webp',
            defined('IMAGETYPE_AVIF') && $type === IMAGETYPE_AVIF => 'avif',
            default => null,
        };
    }
}
