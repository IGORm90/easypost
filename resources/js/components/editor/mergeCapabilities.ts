import type { ProviderCapabilities } from '../../stores/integrations';

/**
 * What the shared thread may offer: the capabilities of the strictest
 * channel, field by field. The shared thread is copied verbatim into every
 * channel still in sync, so anything looser than the tightest of them —
 * one more image, one more reply, a file type one network refuses — would
 * produce a post that channel then rejects at publish time.
 *
 * Formatting is the exception that is not a minimum: it is always empty.
 * The same marker renders as bold on one network and as literal asterisks
 * on the next (Block 3), so formatting belongs to a channel's own text.
 *
 * `null` when nothing is selected — there is nothing to be strict about.
 */
export function mergeCapabilities(list: ProviderCapabilities[]): ProviderCapabilities | null {
    if (list.length === 0) {
        return null;
    }

    const threadLimits = list.map((capabilities) => capabilities.maxThreadLength).filter((limit): limit is number => limit !== null);

    return {
        maxCharacters: Math.min(...list.map((capabilities) => capabilities.maxCharacters)),
        maxImages: Math.min(...list.map((capabilities) => capabilities.maxImages)),
        maxVideos: Math.min(...list.map((capabilities) => capabilities.maxVideos)),
        supportsThreads: list.every((capabilities) => capabilities.supportsThreads),
        supportsScheduling: list.every((capabilities) => capabilities.supportsScheduling),
        allowedMimeTypes: list[0].allowedMimeTypes.filter((mime) => list.every((capabilities) => capabilities.allowedMimeTypes.includes(mime))),
        maxFileSizeBytes: Math.min(...list.map((capabilities) => capabilities.maxFileSizeBytes)),
        allowsMixedMedia: list.every((capabilities) => capabilities.allowsMixedMedia),
        maxThreadLength: threadLimits.length > 0 ? Math.min(...threadLimits) : null,
        supportedMarks: [],
        requiresMedia: list.some((capabilities) => capabilities.requiresMedia),
        requiresAltText: list.some((capabilities) => capabilities.requiresAltText),
    };
}
