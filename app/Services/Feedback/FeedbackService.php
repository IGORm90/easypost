<?php

namespace App\Services\Feedback;

use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\Organization;
use App\Models\User;
use App\Services\Media\Exceptions\MediaStorageException;
use App\Services\Media\Exceptions\UnsupportedMediaTypeException;
use App\Services\Media\MediaUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * Turns "a person wrote to the platform, maybe with files" into a stored
 * `Feedback`.
 *
 * Files are NOT routed through `MediaUploadService::store()`: that creates an
 * organization-owned `Media` row, spends the organization's storage limit
 * and puts the file in its library. It is reused only for the one thing both
 * need to agree on — what a file really is: `sniffMime()` and
 * `ALLOWED_MIME_TYPES`, so feedback can never accept a type the media
 * library would refuse (or the other way round).
 *
 * ## All or nothing
 *
 * The message and its files are written in one transaction, and a file that
 * fails to write (or a row that fails to insert) deletes the files already
 * written before the error propagates. Without that, a failed submit would
 * leave orphaned objects in the bucket with no row pointing at them and
 * nothing that would ever sweep them up.
 *
 * ## Private objects
 *
 * Attachments are written `private`: they are reachable only through the
 * short-lived signed links the admin screen asks for, never through the
 * permanent public URL a `Media` object gets.
 */
final class FeedbackService
{
    /**
     * @param  list<UploadedFile>  $files
     */
    public function submit(User $author, ?Organization $organization, string $body, array $files): Feedback
    {
        // Sniffed before anything is written, so a file that is not an
        // allowed type fails the whole message rather than half of it.
        $sniffed = array_map(function (UploadedFile $file): array {
            $realPath = $file->getRealPath();

            if ($realPath === false) {
                throw UnsupportedMediaTypeException::forMime('unknown');
            }

            $mime = MediaUploadService::sniffMime($realPath);

            if (! array_key_exists($mime, MediaUploadService::ALLOWED_MIME_TYPES)) {
                throw UnsupportedMediaTypeException::forMime($mime);
            }

            return ['file' => $file, 'path' => $realPath, 'mime' => $mime];
        }, $files);

        /** @var Feedback */
        return DB::transaction(function () use ($author, $organization, $body, $sniffed): Feedback {
            $feedback = Feedback::query()->create([
                'user_id' => $author->id,
                'organization_id' => $organization?->id,
                'author_name' => $author->name,
                'author_email' => $author->email,
                'body' => $body,
            ]);

            /** @var list<string> $written */
            $written = [];

            try {
                foreach ($sniffed as $item) {
                    $key = "feedback/{$feedback->id}/".Str::ulid().'.'.MediaUploadService::ALLOWED_MIME_TYPES[$item['mime']];

                    $this->write($key, $item['path'], $item['mime']);
                    $written[] = $key;

                    FeedbackAttachment::query()->create([
                        'feedback_id' => $feedback->id,
                        'disk' => 'media',
                        'path' => $key,
                        'mime_type' => $item['mime'],
                        'size_bytes' => (int) $item['file']->getSize(),
                        // Display only; the stored key never uses it.
                        'original_filename' => Str::limit(basename($item['file']->getClientOriginalName()), 255, ''),
                    ]);
                }
            } catch (Throwable $e) {
                $this->discard($written);

                throw $e;
            }

            return $feedback;
        });
    }

    private function write(string $key, string $localPath, string $mime): void
    {
        $stream = fopen($localPath, 'rb');

        if ($stream === false) {
            throw MediaStorageException::forFailedWrite();
        }

        try {
            $written = Storage::disk('media')->writeStream($key, $stream, [
                'visibility' => 'private',
                'mimetype' => $mime,
            ]);

            if ($written === false) {
                throw MediaStorageException::forFailedWrite();
            }
        } catch (FilesystemException) {
            // Never let a raw Flysystem/S3 message reach the client.
            throw MediaStorageException::forFailedWrite();
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Best-effort: this runs while another error is already on its way out,
     * so a second failure here must not replace it.
     *
     * @param  list<string>  $paths
     */
    private function discard(array $paths): void
    {
        if ($paths === []) {
            return;
        }

        try {
            Storage::disk('media')->delete($paths);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
