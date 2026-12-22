<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Messages from signed-in people to the platform operator, and the
     * images/videos attached to them.
     *
     * A message belongs to the platform, not to a workspace, so there is no
     * tenant scope on it. `organization_id` is context for the operator
     * ("which workspace was this sent from") and nothing more; it is
     * nullable because a person may have no workspace, and it is nulled
     * rather than cascaded when the workspace goes, because the complaint
     * outlives the workspace.
     *
     * `user_id` is nulled when the author is deleted for the same reason, so
     * `author_name` / `author_email` are copied at send time: without them a
     * message from a deleted account would have no way to be answered.
     *
     * Attachments cascade with their message. They are a separate table from
     * `media` on purpose: `media` rows are organization-owned, spend the
     * organization's storage limit and show up in its library.
     */
    public function up(): void
    {
        Schema::create('feedback', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->string('author_email');
            $table->text('body');
            $table->string('status')->default('NEW');
            $table->timestampsTz();

            // The admin list is "newest first", optionally one status.
            $table->index(['status', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('feedback_attachments', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('feedback_id')->constrained('feedback')->cascadeOnDelete();
            $table->string('disk')->default('media');
            $table->string('path');
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            $table->string('original_filename');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedback_attachments');
        Schema::dropIfExists('feedback');
    }
};
