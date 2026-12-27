/**
 * The facts the Terms and the Privacy Policy state about WHO runs the service.
 *
 * These are PLACEHOLDERS until the operator fills them in — this is the one
 * place to do it. Both documents (and both languages) read from here, so
 * replacing a value changes every sentence that mentions it, and the
 * `{operator}` / `{country}` / `{email}` tokens in the translation files can
 * never be left half-substituted: the spec fails if a raw token reaches a reader.
 *
 * Keep `updated` in step with any edit to the legal copy in en.json / ru.json —
 * it is the "Last updated" date shown at the top of both pages.
 */
export const LEGAL = {
    /** Legal name of the person or company that operates the service. */
    operator: '[Operator name]',
    /** Country whose law governs the Terms and in which the operator is based. */
    country: '[Country]',
    /** Where people send legal, privacy and data-deletion requests. */
    email: 'legal@easy-posting.com',
    /** ISO date of the last edit to the legal copy. */
    updated: '2026-12-27',
} as const;
