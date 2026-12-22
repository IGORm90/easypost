<?php

namespace App\Http\Requests;

use App\Services\Media\MediaUploadService;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

/**
 * Validates POST /api/feedback.
 *
 * Limits come from config/feedback.php. The file type is decided by the
 * sniffed content (`MediaUploadService::sniffMime()`), never by the client's
 * Content-Type or filename, and against the same allow-list the media
 * library uses.
 *
 * The per-file `max` alone is not enough: five files at the per-file cap
 * would exceed the web tier's body limit and come back as an opaque HTML
 * 413, so the combined size is checked here too and reported as an ordinary
 * validation error on `attachments`.
 */
class SubmitFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.(int) config('feedback.max_body_length')],
            'attachments' => ['sometimes', 'nullable', 'array', 'max:'.(int) config('feedback.max_attachments')],
            'attachments.*' => [
                'file',
                // `max` is in kilobytes.
                'max:'.intdiv((int) config('feedback.max_file_bytes'), 1024),
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile || $value->getRealPath() === false) {
                        $fail('The file could not be read.');

                        return;
                    }

                    $mime = MediaUploadService::sniffMime($value->getRealPath());

                    if (! array_key_exists($mime, MediaUploadService::ALLOWED_MIME_TYPES)) {
                        $fail("The file type [{$mime}] is not supported.");
                    }
                },
            ],
        ];
    }

    /**
     * @return array<int, Closure>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $total = array_sum(array_map(
                    fn (UploadedFile $file) => (int) $file->getSize(),
                    $this->attachmentFiles(),
                ));

                if ($total > (int) config('feedback.max_total_bytes')) {
                    $validator->errors()->add('attachments', __('validation.feedback_total_size', [
                        'max' => (int) floor((int) config('feedback.max_total_bytes') / 1048576),
                    ]));
                }
            },
        ];
    }

    /**
     * The uploaded files, in the order they were sent. Only meaningful after
     * validation: `attachments.*` is a `file` rule, so by then nothing here
     * can be anything but an upload.
     *
     * @return list<UploadedFile>
     */
    public function attachmentFiles(): array
    {
        $files = $this->file('attachments');

        /** @var list<UploadedFile> */
        return is_array($files) ? array_values($files) : [];
    }
}
