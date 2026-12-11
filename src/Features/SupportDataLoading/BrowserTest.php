<?php

namespace Livewire\Features\SupportDataLoading;

use Livewire\Livewire;

class BrowserTest extends \Tests\BrowserTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        @unlink(static::releasedRequestFile());
        @unlink(static::heldRequestsFile());
    }

    // The tests below hold their Livewire request open on the server until the test releases it, so data-loading is
    // asserted while a request is known to be in flight instead of racing a fixed sleep against Dusk's own timing...
    public static function holdRequestUntilReleased()
    {
        file_put_contents(static::heldRequestsFile(), "held\n", FILE_APPEND | LOCK_EX);

        // Give up eventually so a request that is never released can't block the test server forever...
        $giveUpAt = microtime(true) + 10;

        // Each release lets exactly one held request through...
        while (! @unlink(static::releasedRequestFile()) && microtime(true) < $giveUpAt) {
            usleep(10 * 1000);
        }
    }

    public static function releaseHeldRequest()
    {
        // Not touch(): the held request may delete the file between touch()'s create and its timestamp update...
        file_put_contents(static::releasedRequestFile(), '');

        // Wait until the held request has taken the release, so it can't be left over for another request...
        $giveUpAt = microtime(true) + 5;

        while (file_exists(static::releasedRequestFile()) && microtime(true) < $giveUpAt) {
            usleep(10 * 1000);
        }
    }

    public static function heldRequestCount()
    {
        return count(@file(static::heldRequestsFile()) ?: []);
    }

    protected static function releasedRequestFile()
    {
        return sys_get_temp_dir().'/livewire-data-loading-released-request';
    }

    protected static function heldRequestsFile()
    {
        return sys_get_temp_dir().'/livewire-data-loading-held-requests';
    }

    public function test_data_loading_follows_an_event_origin_into_a_different_listener_component()
    {
        Livewire::visit([
            new class extends \Livewire\Component {
                public function render()
                {
                    return <<<'HTML'
                    <div>
                        <button x-on:click="$el.dispatchEvent(new CustomEvent('toast-action', { bubbles: true }))" dusk="toast-action">Retry</button>
                        <livewire:receiver />
                    </div>
                    HTML;
                }
            },
            'receiver' => new class extends \Livewire\Component {
                #[\Livewire\Attributes\On('toast-action')]
                public function handleToastAction()
                {
                    BrowserTest::holdRequestUntilReleased();
                }

                public function render()
                {
                    return '<div dusk="receiver">Receiver</div>';
                }
            },
        ])
        ->waitForLivewireToLoad()
        ->assertAttributeMissing('@toast-action', 'data-loading')
        ->click('@toast-action')
        // Wait for the listener's request to reach the server (it is held there until released)...
        ->waitUsing(5, 25, fn () => static::heldRequestCount() === 1)
        ->assertAttribute('@toast-action', 'data-loading', 'true')

        // Let the request finish...
        ->tap(fn () => static::releaseHeldRequest())
        ->waitUntilMissing('[dusk="toast-action"][data-loading]')
        ->assertAttributeMissing('@toast-action', 'data-loading')
        ;
    }

    public function test_data_loading_attribute_is_added_to_an_element_when_it_triggers_a_request()
    {
        Livewire::visit([
            new class extends \Livewire\Component {
                public function hydrate() {
                    BrowserTest::holdRequestUntilReleased();
                }
                public function render() { return <<<'HTML'
                <div>
                    <button wire:click="$refresh" dusk="refresh1">Refresh</button>
                    <button wire:click="$refresh" dusk="refresh2">Refresh</button>
                </div>
                HTML; }
            }
        ])
        ->waitForLivewireToLoad()
        ->assertAttributeMissing('@refresh1', 'data-loading')
        ->assertAttributeMissing('@refresh2', 'data-loading')
        ->click('@refresh1')
        // Wait for the first request to reach the server (it is held there until released)...
        ->waitUsing(5, 25, fn () => static::heldRequestCount() === 1)
        ->assertAttribute('@refresh1', 'data-loading', 'true')
        ->assertAttributeMissing('@refresh2', 'data-loading')

        // Let the first request finish...
        ->tap(fn () => static::releaseHeldRequest())
        ->waitUntilMissing('[dusk="refresh1"][data-loading]')

        ->click('@refresh2')
        // Wait for the second request to reach the server (it is held there until released)...
        ->waitUsing(5, 25, fn () => static::heldRequestCount() === 2)
        ->assertAttributeMissing('@refresh1', 'data-loading')
        ->assertAttribute('@refresh2', 'data-loading', 'true')

        // Let the second request finish...
        ->tap(fn () => static::releaseHeldRequest())
        ->waitUntilMissing('[dusk="refresh2"][data-loading]')

        ->assertAttributeMissing('@refresh1', 'data-loading')
        ->assertAttributeMissing('@refresh2', 'data-loading')
        ;
    }

    public function test_data_loading_attribute_is_removed_from_an_element_when_its_request_has_finished_but_not_other_elements()
    {
        Livewire::visit([
            new class extends \Livewire\Component {
                public function slowRequest() {
                    BrowserTest::holdRequestUntilReleased();
                }

                public function slowRequest2() {
                    BrowserTest::holdRequestUntilReleased();
                }

                public function render() { return <<<'HTML'
                <div>
                    <button wire:click="slowRequest" dusk="slow-request">Slow request</button>
                    <button wire:click="slowRequest2" dusk="slow-request2">Slow request 2</button>
                </div>
                HTML; }
            }
        ])
        ->waitForLivewireToLoad()
        ->assertAttributeMissing('@slow-request', 'data-loading')
        ->assertAttributeMissing('@slow-request2', 'data-loading')

        ->click('@slow-request')

        // Wait for the first request to reach the server (it is held there until released)...
        ->waitUsing(5, 25, fn () => static::heldRequestCount() === 1)
        ->assertAttribute('@slow-request', 'data-loading', 'true')
        ->assertAttributeMissing('@slow-request2', 'data-loading')

        // Trigger the second request while the first one is still running (Livewire sends it once the first finishes)...
        ->click('@slow-request2')

        // Let the first request finish, and wait for the second one to reach the server...
        ->tap(fn () => static::releaseHeldRequest())
        ->waitUsing(5, 25, fn () => static::heldRequestCount() === 2)
        ->assertAttributeMissing('@slow-request', 'data-loading')
        ->assertAttribute('@slow-request2', 'data-loading', 'true')

        // Let the second request finish...
        ->tap(fn () => static::releaseHeldRequest())
        ;
    }

    public function test_data_loading_attribute_is_removed_from_an_element_when_its_request_is_cancelled()
    {
        Livewire::visit([
            new class extends \Livewire\Component {
                public function slowRequest() {
                    BrowserTest::holdRequestUntilReleased();
                }

                public function render() {
                    return <<<'HTML'
                    <div>
                        <button wire:click="slowRequest" dusk="slow-request">Slow Request</button>
                    </div>

                    @script
                    <script>
                        this.interceptMessage(({ message }) => {
                            window.cancelMessage = () => message.cancel()
                        })
                    </script>
                    @endscript
                    HTML;
                }
            }
        ])
        ->waitForLivewireToLoad()
        ->assertAttributeMissing('@slow-request', 'data-loading')

        ->click('@slow-request')

        // Wait for the request to reach the server (it is held there until released)...
        ->waitUsing(5, 25, fn () => static::heldRequestCount() === 1)
        ->assertAttribute('@slow-request', 'data-loading', 'true')

        // Cancel the request while it is still held on the server...
        ->tap(fn ($browser) => $browser->script('window.cancelMessage()'))
        ->assertAttributeMissing('@slow-request', 'data-loading')

        // Let the cancelled request finish on the server...
        ->tap(fn () => static::releaseHeldRequest())
        ;
    }

    public function test_data_loading_attribute_is_not_added_to_poll_directives()
    {
        Livewire::visit([
            new class extends \Livewire\Component {
                public function hydrate() {
                    usleep(250 * 1000); // 250ms
                }
                public function render() { return <<<'HTML'
                <div wire:poll.500ms dusk="container">
                    <div wire:loading dusk="loading">Loading...</div>
                </div>
                HTML; }
            }
        ])
        ->waitForLivewireToLoad()
        ->assertAttributeMissing('@container', 'data-loading')

        ->waitForText('Loading...')
        ->assertAttributeMissing('@container', 'data-loading')
        ;
    }
}
