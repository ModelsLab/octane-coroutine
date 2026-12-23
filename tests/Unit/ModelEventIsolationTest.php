<?php

namespace Tests\Unit;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Events\NullDispatcher;
use Laravel\Octane\Swoole\Coroutine\ModelEventDispatcher;
use Laravel\Octane\Swoole\Coroutine\MutedModelEventDispatcher;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Tests\TestCase;

class ModelEventIsolationTest extends TestCase
{
    private array $fired = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(MutedModelEventDispatcher::replaceNullDispatcher(), 'NullDispatcher was loaded before tests/bootstrap.php replaced it.');

        $events = new Dispatcher($this->app);
        $events->listen('eloquent.probe: *', function (string $event, array $payload) {
            $this->fired[] = $payload[0]->name;
        });
        Model::setEventDispatcher($events);
        ModelEventDispatcher::install();
    }

    protected function tearDown(): void
    {
        Model::unsetEventDispatcher();

        parent::tearDown();
    }

    public function test_a_quiet_save_does_not_mute_other_requests(): void
    {
        Coroutine\run(function () {
            Coroutine::create(fn () => QuietProbe::withoutEvents(function () {
                Coroutine::sleep(0.01);
                QuietProbe::fire('quiet');
            }));
            Coroutine::create(fn () => QuietProbe::fire('other request'));
        });

        $this->assertSame(['other request'], $this->fired);
    }

    public function test_overlapping_quiet_saves_stay_quiet_and_leave_events_working(): void
    {
        Coroutine\run(function () {
            $firstDone = new Channel(1);

            Coroutine::create(function () use ($firstDone) {
                QuietProbe::withoutEvents(fn () => Coroutine::sleep(0.01));
                $firstDone->push(true);
                Coroutine::sleep(0.02);
                QuietProbe::fire('first request, later');
            });
            Coroutine::create(fn () => QuietProbe::withoutEvents(function () use ($firstDone) {
                // The first request has now put its own dispatcher back.
                $firstDone->pop();
                QuietProbe::fire('second request, quiet');
            }));
        });

        Coroutine\run(fn () => QuietProbe::fire('next request'));

        $this->assertSame(['first request, later', 'next request'], $this->fired);
    }

    public function test_events_return_within_the_same_request(): void
    {
        Coroutine\run(function () {
            QuietProbe::fire('before');
            QuietProbe::withoutEvents(function () {
                QuietProbe::withoutEvents(fn () => QuietProbe::fire('nested'));
                QuietProbe::fire('quiet');
            });
            QuietProbe::fire('after');
        });

        $this->assertSame(['before', 'after'], $this->fired);
    }

    public function test_it_works_outside_a_coroutine(): void
    {
        QuietProbe::withoutEvents(fn () => QuietProbe::fire('quiet'));
        QuietProbe::fire('after');

        $this->assertSame(['after'], $this->fired);
    }

    public function test_a_null_dispatcher_made_for_another_purpose_never_fires(): void
    {
        $fired = 0;
        $events = new Dispatcher($this->app);
        $events->listen('something', function () use (&$fired) {
            $fired++;
        });
        $null = new NullDispatcher($events);

        $this->assertNull($null->dispatch('something'));
        $this->assertNull($null->until('something'));
        $this->assertTrue($null->hasListeners('something'));
        $this->assertSame(0, $fired);
    }

    public function test_only_a_muted_dispatcher_is_a_null_dispatcher(): void
    {
        $this->assertNotInstanceOf(NullDispatcher::class, Model::getEventDispatcher());

        Model::withoutEvents(fn () => $this->assertInstanceOf(NullDispatcher::class, Model::getEventDispatcher()));

        $this->assertInstanceOf(ModelEventDispatcher::class, Model::getEventDispatcher());
        $this->assertNotInstanceOf(NullDispatcher::class, Model::getEventDispatcher());
    }

    public function test_the_result_of_a_halting_listener_still_cancels_a_save(): void
    {
        Model::getEventDispatcher()->listen('eloquent.saving: '.QuietProbe::class, fn () => false);

        $this->assertFalse((new QuietProbe)->save());
    }
}

class QuietProbe extends Model
{
    protected $guarded = [];

    public static function fire(string $name): void
    {
        (new static(['name' => $name]))->fireModelEvent('probe', false);
    }
}
