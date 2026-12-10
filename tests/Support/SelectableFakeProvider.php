<?php

namespace Tests\Support;

use App\Social\Contracts\RequiresChannelSelection;
use App\Social\Dto\AuthResultDto;
use App\Social\Exceptions\ProviderPermanentException;

/**
 * A network where one sign-in yields several possible channels (what a
 * Facebook login does with its pages). Registered by the selection tests
 * only, never in production configuration.
 *
 * `$pages` is the whole world this fake knows: value => label. Both
 * `selectableChannels()` and `channelFor()` read it live, so a test can
 * remove a page between the callback and `select` to simulate a revoked
 * grant.
 */
class SelectableFakeProvider extends FakeProvider implements RequiresChannelSelection
{
    /** @var array<string, string> value => label */
    public array $pages = [];

    public function identifier(): string
    {
        return 'fake-selectable';
    }

    /**
     * @return list<array{value: string, label: string, picture: ?string}>
     */
    public function selectableChannels(AuthResultDto $auth): array
    {
        $options = [];

        foreach ($this->pages as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => $label, 'picture' => null];
        }

        return $options;
    }

    public function channelFor(AuthResultDto $auth, string $value): AuthResultDto
    {
        if (! isset($this->pages[$value])) {
            throw new ProviderPermanentException('That page is no longer available.');
        }

        return new AuthResultDto(
            internalId: $value,
            name: $this->pages[$value],
            token: 'page-token-'.$value.'-from-'.$auth->token,
        );
    }
}
