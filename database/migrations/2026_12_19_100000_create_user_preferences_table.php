<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the app remembers about a person: the channels last picked, the
     * scheduling mode last used. One row per (user, organization, key).
     *
     * `organization_id` is NULL for a setting that follows the person
     * everywhere, and set for one that belongs to the person inside a single
     * organization. Which of the two a key is, is decided by `PreferenceKey`
     * in code — never by the caller.
     *
     * The unique constraint is `NULLS NOT DISTINCT` on purpose. A plain
     * unique index treats two NULLs as different, so two concurrent writes of
     * the same organization-less key would both insert and the person would
     * have two answers to one question. With it, `upsert()` has a single
     * conflict target in both scopes.
     *
     * Both foreign keys cascade: a preference means nothing without its owner.
     */
    public function up(): void
    {
        Schema::create('user_preferences', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('organization_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('key');
            $table->jsonb('value');
            $table->timestampsTz();
        });

        DB::statement(
            'alter table user_preferences add constraint user_preferences_user_org_key_unique '
            .'unique nulls not distinct (user_id, organization_id, key)'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('user_preferences');
    }
};
