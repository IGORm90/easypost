import { mergeCapabilities } from '../mergeCapabilities';
import type { ProviderCapabilities } from '../../../stores/integrations';

function capabilities(overrides: Partial<ProviderCapabilities> = {}): ProviderCapabilities {
    return {
        maxCharacters: 500,
        maxImages: 10,
        maxVideos: 1,
        supportsThreads: true,
        supportsScheduling: true,
        allowedMimeTypes: ['image/png', 'image/jpeg', 'video/mp4'],
        maxFileSizeBytes: 50_000_000,
        allowsMixedMedia: true,
        maxThreadLength: null,
        supportedMarks: ['BOLD'],
        requiresMedia: false,
        requiresAltText: false,
        ...overrides,
    };
}

/**
 * The shared thread goes to every channel still in sync, so it may only
 * offer what ALL of them accept: the tightest limit, the intersection of
 * file types, threads only if every one threads. Anything looser and the
 * shared field happily produces a post one of the channels refuses.
 */
it('takes the strictest value of every limit across the channels', () => {
    const merged = mergeCapabilities([
        capabilities(),
        capabilities({ maxCharacters: 300, maxImages: 4, maxThreadLength: 25, allowedMimeTypes: ['image/png', 'video/mp4'], allowsMixedMedia: false }),
        capabilities({ maxVideos: 0, maxFileSizeBytes: 1_000_000, requiresAltText: true }),
    ]);

    expect(merged).toMatchObject({
        maxCharacters: 300,
        maxImages: 4,
        maxVideos: 0,
        maxThreadLength: 25,
        allowedMimeTypes: ['image/png', 'video/mp4'],
        maxFileSizeBytes: 1_000_000,
        allowsMixedMedia: false,
        requiresAltText: true,
        supportsThreads: true,
    });
});

it('offers a thread only when every channel threads, and no formatting at all', () => {
    const merged = mergeCapabilities([capabilities(), capabilities({ supportsThreads: false })]);

    expect(merged?.supportsThreads).toBe(false);
    // Block 3: the same marker renders as bold on one network and as literal asterisks on the next.
    expect(merged?.supportedMarks).toEqual([]);
});

it('has nothing to merge when no channel is selected', () => {
    expect(mergeCapabilities([])).toBeNull();
});
