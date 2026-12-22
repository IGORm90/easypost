<?php

use App\Enums\FeedbackStatus;
use App\Enums\OrganizationRole;
use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\Media;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToWriteFile;
use Mockery\Expectation;

/*
 * POST /api/feedback — a signed-in person writes to the platform operator.
 *
 * A Feedback belongs to its author and to the platform, never to an
 * organization: the organization it was sent from is remembered only as
 * context. So the route carries no `organization` middleware (a person with
 * no workspace, or a workspace whose plan is exhausted, must still be able
 * to write), and its files never become `Media` rows — those would land in
 * a customer's library and spend a customer's plan limit.
 */

// Sanctum treats a request as the SPA's (and so starts a session, which
// `deny_while_impersonating` reads) only when it carries a matching Referer.
beforeEach(fn () => $this->withHeader('Referer', config('app.url')));

function feedbackMp4(string $name = 'clip.mp4'): UploadedFile
{
    $bytes = hex2bin('0000001C6674797069736F6D0000020069736F6D69736F326D703431').str_repeat("\0", 200);

    return UploadedFile::fake()->createWithContent($name, $bytes);
}

it('requires a session', function () {
    $this->postJson('/api/feedback', ['body' => 'Hello'])->assertUnauthorized();
});

it('stores a text-only message with a snapshot of its author', function () {
    Storage::fake('media');
    $user = User::factory()->create(['name' => 'Dana Levin', 'email' => 'dana@example.test']);
    $this->actingAs($user);

    $this->postJson('/api/feedback', ['body' => 'The calendar is slow.'])
        ->assertCreated();

    $feedback = Feedback::query()->sole();

    expect($feedback->body)->toBe('The calendar is slow.')
        ->and($feedback->status)->toBe(FeedbackStatus::NEW)
        ->and($feedback->user_id)->toBe($user->id)
        // Copied at send time so the message stays readable after the
        // author's account is gone.
        ->and($feedback->author_name)->toBe('Dana Levin')
        ->and($feedback->author_email)->toBe('dana@example.test')
        ->and($feedback->organization_id)->toBeNull();
});

it('records the workspace it was sent from as context only', function () {
    Storage::fake('media');
    $org = Organization::factory()->create();
    actingAsMember($org, 'USER');

    $this->postJson('/api/feedback', ['body' => 'Hi'])->assertCreated();

    expect(Feedback::query()->sole()->organization_id)->toBe($org->id);
});

it('works for a person who has no workspace and sends no header', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', ['body' => 'Hi'])->assertCreated();
});

it('ignores a workspace header the sender does not belong to', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());
    $stranger = Organization::factory()->create();

    $this->withHeader('X-Organization', $stranger->id)
        ->postJson('/api/feedback', ['body' => 'Hi'])
        ->assertCreated();

    expect(Feedback::query()->sole()->organization_id)->toBeNull();
});

it('ignores a malformed workspace header instead of failing', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    $this->withHeader('X-Organization', 'not-a-ulid')
        ->postJson('/api/feedback', ['body' => 'Hi'])
        ->assertCreated();

    expect(Feedback::query()->sole()->organization_id)->toBeNull();
});

it('stores attachments outside the media library', function () {
    Storage::fake('media');
    $org = Organization::factory()->create();
    actingAsMember($org, 'USER');

    $this->postJson('/api/feedback', [
        'body' => 'See the screenshot and the clip.',
        'attachments' => [UploadedFile::fake()->image('shot.png', 40, 30), feedbackMp4()],
    ])->assertCreated();

    $feedback = Feedback::query()->sole();
    $attachments = FeedbackAttachment::query()->orderBy('mime_type')->get();

    expect($attachments)->toHaveCount(2)
        ->and($attachments->pluck('mime_type')->all())->toBe(['image/png', 'video/mp4'])
        // Never a Media row: no organization, no plan limit, no library entry.
        ->and(Media::query()->count())->toBe(0);

    foreach ($attachments as $attachment) {
        expect($attachment->feedback_id)->toBe($feedback->id)
            ->and($attachment->path)->toStartWith("feedback/{$feedback->id}/");

        Storage::disk('media')->assertExists($attachment->path);
    }
});

it('takes the stored extension from the sniffed content, not the client filename', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    $real = UploadedFile::fake()->image('a.jpg', 10, 10);
    $renamed = new UploadedFile($real->getPathname(), 'photo.php', 'application/x-httpd-php', null, true);

    $this->postJson('/api/feedback', ['body' => 'Hi', 'attachments' => [$renamed]])->assertCreated();

    $attachment = FeedbackAttachment::query()->sole();

    expect($attachment->mime_type)->toBe('image/jpeg')
        ->and($attachment->path)->toEndWith('.jpg')
        ->and($attachment->size_bytes)->toBe(filesize($real->getPathname()));
});

it('writes attachments as private objects', function () {
    $visibilities = [];
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('writeStream')
        ->withArgs(function (string $path, $stream, array $options) use (&$visibilities) {
            $visibilities[] = $options['visibility'] ?? null;

            return true;
        })
        ->andReturn(true);
    Storage::shouldReceive('disk')->with('media')->andReturn($disk);

    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', [
        'body' => 'Hi',
        'attachments' => [UploadedFile::fake()->image('a.jpg', 10, 10)],
    ])->assertCreated();

    expect($visibilities)->toBe(['private']);
});

it('rejects an empty message', function (mixed $body) {
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', ['body' => $body])
        ->assertStatus(422)
        ->assertJsonValidationErrors('body');

    expect(Feedback::query()->count())->toBe(0);
})->with([[''], ['   '], [null]]);

it('rejects a message over 5000 characters', function () {
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', ['body' => str_repeat('a', 5001)])
        ->assertStatus(422)
        ->assertJsonValidationErrors('body');
});

it('accepts a message of exactly 5000 characters', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', ['body' => str_repeat('a', 5000)])->assertCreated();
});

it('rejects more than five attachments', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    $files = array_map(fn (int $i) => UploadedFile::fake()->image("a{$i}.jpg", 10, 10), range(1, 6));

    $this->postJson('/api/feedback', ['body' => 'Hi', 'attachments' => $files])
        ->assertStatus(422)
        ->assertJsonValidationErrors('attachments');

    expect(Feedback::query()->count())->toBe(0);
});

it('rejects a file type that is not an allowed image or video', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', [
        'body' => 'Hi',
        'attachments' => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')],
    ])->assertStatus(422)->assertJsonValidationErrors('attachments.0');

    expect(Feedback::query()->count())->toBe(0)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

it('rejects a file larger than the per-file cap', function () {
    Storage::fake('media');
    config(['feedback.max_file_bytes' => 1024]);
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', [
        'body' => 'Hi',
        'attachments' => [UploadedFile::fake()->image('big.jpg', 600, 600)->size(5)],
    ])->assertStatus(422)->assertJsonValidationErrors('attachments.0');
});

it('rejects attachments whose combined size is over the total cap', function () {
    Storage::fake('media');
    // Each file fits on its own; together they do not. This cap exists so
    // the whole request stays under the web tier's body limit.
    config(['feedback.max_file_bytes' => 4096, 'feedback.max_total_bytes' => 6144]);
    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', [
        'body' => 'Hi',
        'attachments' => [
            UploadedFile::fake()->image('a.jpg', 10, 10)->size(3),
            UploadedFile::fake()->image('b.jpg', 10, 10)->size(3),
            UploadedFile::fake()->image('c.jpg', 10, 10)->size(3),
        ],
    ])->assertStatus(422)->assertJsonValidationErrors('attachments');

    expect(Feedback::query()->count())->toBe(0);
});

it('is closed to an impersonated session', function () {
    Storage::fake('media');
    $operator = User::factory()->create(['is_superadmin' => true]);
    $this->actingAs(User::factory()->create())
        ->withSession(['impersonator_id' => $operator->id]);

    $this->postJson('/api/feedback', ['body' => 'Written as someone else'])->assertForbidden();

    expect(Feedback::query()->count())->toBe(0);
});

it('allows five messages an hour per person and refuses the sixth', function () {
    Storage::fake('media');
    $this->actingAs(User::factory()->create());

    foreach (range(1, 5) as $i) {
        $this->postJson('/api/feedback', ['body' => "Message {$i}"])->assertCreated();
    }

    $this->postJson('/api/feedback', ['body' => 'Message 6'])->assertStatus(429);

    expect(Feedback::query()->count())->toBe(5);
});

it('counts the limit per person, not per address', function () {
    Storage::fake('media');

    foreach (range(1, 5) as $i) {
        $this->actingAs(User::factory()->create())
            ->postJson('/api/feedback', ['body' => "Message {$i}"])
            ->assertCreated();
    }
});

it('creates nothing and removes already written files when a later write fails', function () {
    $written = [];
    $deleted = [];
    $disk = Mockery::mock(Filesystem::class);
    /** @var Expectation $write */
    $write = $disk->shouldReceive('writeStream');
    $write->andReturnUsing(function (string $path) use (&$written) {
        if ($written !== []) {
            throw UnableToWriteFile::atLocation($path, 'simulated failure');
        }

        $written[] = $path;

        return true;
    });
    /** @var Expectation $delete */
    $delete = $disk->shouldReceive('delete');
    $delete->andReturnUsing(function ($paths) use (&$deleted) {
        $deleted[] = (array) $paths;

        return true;
    });
    Storage::shouldReceive('disk')->with('media')->andReturn($disk);

    $this->actingAs(User::factory()->create());

    $this->postJson('/api/feedback', [
        'body' => 'Hi',
        'attachments' => [
            UploadedFile::fake()->image('a.jpg', 10, 10),
            UploadedFile::fake()->image('b.jpg', 10, 10),
        ],
    ])->assertStatus(500);

    expect(Feedback::query()->count())->toBe(0)
        ->and(FeedbackAttachment::query()->count())->toBe(0)
        ->and($written)->toHaveCount(1)
        // Exactly the file that did land is removed — not nothing, not more.
        ->and($deleted)->toBe([$written]);
});

it('keeps the message readable after its author is deleted', function () {
    Storage::fake('media');
    $user = User::factory()->create(['name' => 'Dana Levin', 'email' => 'dana@example.test']);
    $this->actingAs($user)->postJson('/api/feedback', ['body' => 'Hi'])->assertCreated();

    $user->delete();

    $feedback = Feedback::query()->sole();

    expect($feedback->user_id)->toBeNull()
        ->and($feedback->author_email)->toBe('dana@example.test');
});

it('keeps the message when the workspace it was sent from is deleted', function () {
    Storage::fake('media');
    $org = Organization::factory()->create();
    $user = actingAsMember($org, OrganizationRole::USER->value);
    $this->postJson('/api/feedback', ['body' => 'Hi'])->assertCreated();

    $org->delete();

    expect(Feedback::query()->sole()->organization_id)->toBeNull();
});
