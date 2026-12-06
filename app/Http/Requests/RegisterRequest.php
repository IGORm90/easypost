<?php

namespace App\Http\Requests;

use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Validates POST /api/auth/register.
 *
 * Only {name, email, password, locale, timezone} are ever read via `validated()`, so a caller
 * that also posts `is_superadmin`, `api_key`, `email_verified_at` or any
 * other column has those fields silently dropped — mass-assignment
 * protection against privilege escalation at registration.
 */
class RegisterRequest extends FormRequest
{
    /**
     * Registration can be switched off (REGISTRATION_ENABLED=false). It lives in
     * authorize(), which FormRequest runs before validation, so a closed door
     * answers the same 403 whether or not the email is already taken instead of
     * leaking that through a 422.
     */
    public function authorize(): bool
    {
        return (bool) config('auth.registration_enabled');
    }

    /**
     * Normalises the email to lowercase before validation runs, so
     * uniqueness is enforced case-insensitively in effect (the `email`
     * column itself is a plain case-sensitive unique index) and the stored
     * value is always lowercase.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower($this->input('email'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::min(8)],
            // The language the visitor was looking at when they registered
            // (the SPA's guest choice or browser guess). Optional: absent, the
            // column keeps its default. Without it, a Russian-speaking visitor
            // landed on an English interface after their first login.
            'locale' => ['sometimes', 'string', Rule::in(SetLocale::SUPPORTED)],
            // The IANA zone the visitor's browser reported. Optional: absent,
            // the column keeps its 'UTC' default. Without it, a post
            // scheduled for 12:00 in Tbilisi was stored as 12:00 UTC and went
            // out at 16:00 local time.
            'timezone' => ['sometimes', 'string', 'timezone:all'],
        ];
    }
}
