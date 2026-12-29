<?php

namespace YSiteKit\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** SHA-256 of files (kept on each row) and the variants' file names. */
class MediaHasher
{
    public function sha256(string $path): string
    {
        return hash_file('sha256', $path);
    }

    public function uploadedFile(UploadedFile $file): string
    {
        return $this->sha256($file->getRealPath());
    }

    public function storage(string $path, ?string $disk = null): string
    {
        return $this->sha256(Storage::disk($disk ?? Media::disk())->path($path));
    }

    public function content(string $content): string
    {
        return hash('sha256', $content);
    }

    /**
     * A variant's file name from the original's hash and its options (the
     * focal point too, so a new crop gets a new name) - with its extension:
     * a web server serving the file directly picks its type by it.
     */
    public function variantFilename(?string $originalHash, array $options, string $extension): string
    {
        if (! $originalHash) {
            throw new \InvalidArgumentException('variantFilename requires a valid originalHash');
        }

        ksort($options);

        return hash('sha256', $originalHash.json_encode($options)).'.'.strtolower($extension);
    }
}
