/**
 * Types for generate.mjs. The SPA's tsconfig only includes resources/js, and
 * a bare .mjs import would be an implicit-any error under `strict`, so the
 * shape the guard spec relies on is declared here.
 */
export function buildOutputs(root: string): Record<string, string>
export function writeOutputs(root: string): string[]
