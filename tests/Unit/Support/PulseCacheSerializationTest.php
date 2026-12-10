<?php

use Carbon\CarbonImmutable;
use Carbon\CarbonInterval;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Laravel\Pulse\Livewire\Concerns\RemembersQueries;

/*
 * Laravel 13 ships `cache.serializable_classes => false`, which unserializes
 * every cached object as __PHP_Incomplete_Class. Pulse's dashboard cards
 * cache their view data for 5 s through `remember()` — Collections of
 * stdClass rows holding Collections, CarbonImmutable and CarbonInterval — so
 * a poll that landed inside that window got an incomplete Collection and the
 * Livewire update answered 500 ("tried to call a method on an incomplete
 * object", pulse::livewire.servers). The first request after expiry computes
 * the value itself and works, which is why it only failed "sometimes".
 * An array store with serialize=true goes through the same unserialize path
 * as Redis, which the suite's default non-serializing array store does not.
 */
beforeEach(function () {
    config(['cache.stores.array.serialize' => true]);
    Cache::purge('array');
});

/** A stand-in for a Pulse card that runs the package's own remember(). */
function pulseCard(): object
{
    return new class
    {
        use RemembersQueries;

        public string $period = '1_hour';

        public function periodAsInterval(): CarbonInterval
        {
            return CarbonInterval::hour();
        }

        /** @return array{0: mixed, 1: float, 2: string} */
        public function load(Closure $query): array
        {
            return $this->remember($query);
        }
    };
}

it('serves a card cached by pulse back as real objects on the next poll', function () {
    $computed = 0;
    $query = function () use (&$computed) {
        $computed++;

        // The shape Servers::render() caches.
        return collect(['easypost' => (object) [
            'name' => 'easypost',
            'cpu' => collect([1 => 3.5]),
            'updated_at' => CarbonImmutable::parse('2026-12-10 12:00:00'),
            'interval' => CarbonInterval::seconds(5),
        ]]);
    };

    pulseCard()->load($query); // miss: computed in-process
    [$servers] = pulseCard()->load($query); // hit: goes through unserialize

    expect($computed)->toBe(1, 'the second poll must come from the cache')
        ->and($servers)->toBeInstanceOf(Collection::class)
        ->and($servers->first())->toBeInstanceOf(stdClass::class)
        ->and($servers->first()->cpu)->toBeInstanceOf(Collection::class)
        ->and($servers->first()->updated_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($servers->first()->interval)->toBeInstanceOf(CarbonInterval::class);
});

it('still refuses to unserialize a class outside the allow-list', function () {
    // ArrayObject stands in for any model/job/gadget: not allow-listed, so it
    // must come back inert. This is the half that keeps the list from being
    // "protection switched off".
    Cache::store('array')->put('probe', [new ArrayObject(['a' => 1])], 5);

    expect(Cache::store('array')->get('probe')[0])->toBeInstanceOf(__PHP_Incomplete_Class::class);
});
