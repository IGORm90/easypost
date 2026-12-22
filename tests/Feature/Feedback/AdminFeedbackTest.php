<?php

use App\Enums\FeedbackStatus;
use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/*
 * The platform operator's side of feedback: list, read, mark handled.
 *
 * Instance-wide like /api/admin/users — no `organization` middleware and no
 * tenant scope, because a message belongs to the platform, not to the
 * workspace it was sent from. `superadmin` (the global users.is_superadmin
 * flag, never the per-tenant SUPERADMIN role) is the whole gate.
 */

// Sanctum treats a request as the SPA's (and so starts a session, which
// `deny_while_impersonating` reads) only when it carries a matching Referer.
beforeEach(fn () => $this->withHeader('Referer', config('app.url')));

function signInAsOperator(): User
{
    $operator = User::factory()->create(['is_superadmin' => true]);
    test()->actingAs($operator);

    return $operator;
}

it('requires a session', function () {
    $this->getJson('/api/admin/feedback')->assertUnauthorized();
});

it('forbids a non-superadmin on every admin feedback route', function () {
    $this->actingAs(User::factory()->create());
    $feedback = Feedback::factory()->create();

    $this->getJson('/api/admin/feedback')->assertForbidden();
    $this->getJson("/api/admin/feedback/{$feedback->id}")->assertForbidden();
    $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'HANDLED'])->assertForbidden();

    expect($feedback->fresh()->status)->toBe(FeedbackStatus::NEW);
});

it('forbids a workspace SUPERADMIN who is not a platform admin', function () {
    $org = Organization::factory()->create();
    actingAsMember($org, 'SUPERADMIN');

    $this->getJson('/api/admin/feedback')->assertForbidden();
});

it('lists newest first with the fields the list screen needs', function () {
    signInAsOperator();
    $org = Organization::factory()->create(['name' => 'Newsroom']);
    $older = Feedback::factory()->create([
        'body' => 'Older message',
        'created_at' => now()->subDay(),
    ]);
    $newer = Feedback::factory()->for($org)->create([
        'author_name' => 'Dana Levin',
        'author_email' => 'dana@example.test',
        'body' => 'Newer message',
        'created_at' => now(),
    ]);
    FeedbackAttachment::factory()->count(2)->for($newer)->create();

    $response = $this->getJson('/api/admin/feedback')->assertOk();

    expect($response->json('data.*.id'))->toBe([$newer->id, $older->id]);

    $row = $response->json('data.0');

    expect($row['author_name'])->toBe('Dana Levin')
        ->and($row['author_email'])->toBe('dana@example.test')
        ->and($row['organization'])->toBe('Newsroom')
        ->and($row['status'])->toBe('NEW')
        ->and($row['excerpt'])->toBe('Newer message')
        ->and($row['attachments_count'])->toBe(2)
        // The list stays light: full text and file links are the detail's job.
        ->and($row)->not->toHaveKeys(['body', 'attachments']);

    expect($response->json('data.1.organization'))->toBeNull();
});

it('cuts a long message to an excerpt in the list', function () {
    signInAsOperator();
    Feedback::factory()->create(['body' => str_repeat('a', 1000)]);

    $excerpt = $this->getJson('/api/admin/feedback')->assertOk()->json('data.0.excerpt');

    expect(mb_strlen($excerpt))->toBeLessThan(200)->and($excerpt)->toStartWith('aaa');
});

it('filters the list by status', function () {
    signInAsOperator();
    $new = Feedback::factory()->create();
    $handled = Feedback::factory()->handled()->create();

    expect($this->getJson('/api/admin/feedback?status=NEW')->json('data.*.id'))->toBe([$new->id])
        ->and($this->getJson('/api/admin/feedback?status=HANDLED')->json('data.*.id'))->toBe([$handled->id])
        ->and($this->getJson('/api/admin/feedback')->json('data'))->toHaveCount(2);
});

it('rejects an unknown status filter', function () {
    signInAsOperator();

    $this->getJson('/api/admin/feedback?status=bogus')->assertStatus(422);
});

it('paginates 25 per page', function () {
    signInAsOperator();
    Feedback::factory()->count(27)->create();

    $first = $this->getJson('/api/admin/feedback')->assertOk();
    $second = $this->getJson('/api/admin/feedback?page=2')->assertOk();

    expect($first->json('data'))->toHaveCount(25)
        ->and($first->json('meta.last_page'))->toBe(2)
        ->and($second->json('data'))->toHaveCount(2);
});

it('shows one message in full with signed links to its files', function () {
    Storage::fake('media');
    Storage::disk('media')->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration) => "https://files.test/{$path}?expires={$expiration->getTimestamp()}"
    );

    signInAsOperator();
    $feedback = Feedback::factory()->create(['body' => str_repeat('Long text. ', 100)]);
    $attachment = FeedbackAttachment::factory()->for($feedback)->create([
        'path' => "feedback/{$feedback->id}/abc.png",
        'mime_type' => 'image/png',
        'size_bytes' => 1234,
        'original_filename' => 'shot.png',
    ]);

    $response = $this->getJson("/api/admin/feedback/{$feedback->id}")->assertOk();

    expect($response->json('data.body'))->toBe($feedback->body);

    $file = $response->json('data.attachments.0');

    expect($file['id'])->toBe($attachment->id)
        ->and($file['mime'])->toBe('image/png')
        ->and($file['size_bytes'])->toBe(1234)
        ->and($file['original_filename'])->toBe('shot.png')
        // Temporary and signed: never the permanent public URL a Media row gets.
        ->and($file['url'])->toStartWith("https://files.test/feedback/{$feedback->id}/abc.png?expires=");

    $expiresAt = (int) substr($file['url'], strrpos($file['url'], '=') + 1);
    expect($expiresAt)->toBeGreaterThan(now()->getTimestamp())
        ->and($expiresAt)->toBeLessThanOrEqual(now()->addHour()->getTimestamp());
});

it('returns 404 for a message that does not exist', function () {
    signInAsOperator();

    $this->getJson('/api/admin/feedback/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

it('marks a message handled and back to new', function () {
    signInAsOperator();
    $feedback = Feedback::factory()->create();

    $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'HANDLED'])
        ->assertOk()
        ->assertJsonPath('data.status', 'HANDLED');

    expect($feedback->fresh()->status)->toBe(FeedbackStatus::HANDLED);

    $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'NEW'])
        ->assertOk()
        ->assertJsonPath('data.status', 'NEW');

    expect($feedback->fresh()->status)->toBe(FeedbackStatus::NEW);
});

it('rejects an unknown status on update', function () {
    signInAsOperator();
    $feedback = Feedback::factory()->create();

    $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'bogus'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('status');
    $this->patchJson("/api/admin/feedback/{$feedback->id}", [])
        ->assertStatus(422);
});

it('changes nothing but the status', function () {
    signInAsOperator();
    $feedback = Feedback::factory()->create(['body' => 'Original']);

    $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'HANDLED', 'body' => 'Edited'])
        ->assertOk();

    expect($feedback->fresh()->body)->toBe('Original');
});

it('does not let a platform admin who is impersonating mark a message', function () {
    // An impersonated session is the *customer's*, not the operator's: the
    // superadmin gate reads the impersonated user, who is not a superadmin.
    $operator = User::factory()->create(['is_superadmin' => true]);
    $customer = User::factory()->create();
    $feedback = Feedback::factory()->create();

    $this->actingAs($customer)->withSession(['impersonator_id' => $operator->id]);

    $this->patchJson("/api/admin/feedback/{$feedback->id}", ['status' => 'HANDLED'])->assertForbidden();
});
