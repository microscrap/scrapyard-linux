<?php

use GeneralPurposeIO\Contracts\Digital\DigitalIOException;
use GeneralPurposeIO\Contracts\Digital\LineBias;
use GeneralPurposeIO\Contracts\Digital\SignalEdge;
use Microscrap\ScrapyardLinux\Digital\PosixDigitalIOConnectionDriver;
use Microscrap\ScrapyardLinux\Tests\Fixtures\GpioSim;
use Voyager\Contracts\IOPools\Loop;
use Voyager\Contracts\IOPools\MailHandler;

beforeEach(function () {
    if (! GpioSim::available()) {
        $this->markTestSkipped('needs gpio-sim and root: sudo modprobe gpio-sim, then run the suite with sudo');
    }

    $this->sim = new GpioSim(4);
    $this->driver = new PosixDigitalIOConnectionDriver;
    $this->driver->connectTo($this->sim->number)->consumer('scrapyard-test')->register();
});

afterEach(function () {
    if (isset($this->sim)) {
        $this->driver->disconnect($this->sim->number);
        $this->sim->remove();
    }
});

it('drives a line, and hands back the level it reports', function () {
    $led = $this->driver->output($this->sim->number, 1);

    expect($led->write(true))->toBeTrue()
        ->and($this->sim->level(1))->toBeTrue()
        ->and($led->write(false))->toBeFalse()
        ->and($this->sim->level(1))->toBeFalse();
});

it('reads an input through its bias and its active-low setting', function () {
    $button = $this->driver->input($this->sim->number, 2, LineBias::PULL_UP, active_low: true);

    expect($button->read())->toBeFalse();

    $this->sim->pull(2, up: false);

    expect($button->read())->toBeTrue();
});

it('keeps the edges nobody has read yet, in order, with the kernel\'s time and count on each', function () {
    $pin = $this->driver->input($this->sim->number, 0);

    foreach ([true, false, true] as $up) {
        $this->sim->pull(0, $up);
    }

    $edges = $pin->pollEdges(true, true);

    expect(array_map(fn ($edge) => $edge->edge, $edges))->toBe([SignalEdge::RISING, SignalEdge::FALLING, SignalEdge::RISING])
        ->and(array_map(fn ($edge) => $edge->seqno, $edges))->toBe([1, 2, 3])
        ->and($edges[2]->timestamp)->toBeGreaterThan($edges[0]->timestamp);
});

it('wakes the loop with an edge while the pin is watched, and gives the line back whole on close()', function () {
    $mail = new class implements MailHandler {
        public array $events = [];

        public function handOff(array $mail, Loop $loop): void
        {
            array_push($this->events, ...$mail);
        }
    };
    $loop = testLoop($mail);
    $this->driver->resolvesLoopWith(fn (): Loop => $loop);
    $pin = $this->driver->input($this->sim->number, 3);

    $pin->watch(rising_events: true, falling_events: false);
    $loop->at(0.02, fn () => $this->sim->pull(3, up: true));
    $loop->at(0.04, fn () => $this->sim->pull(3, up: false));
    $loop->at(0.08, fn () => $pin->close());
    $loop->run();

    expect(array_map(fn ($edge) => $edge->edge, $mail->events))->toBe([SignalEdge::RISING])
        ->and($this->driver->output($this->sim->number, 3)->write(true))->toBeTrue();
});

it('debounces a press into one edge, and keeps the line\'s bias and polarity', function () {
    $button = $this->driver->input($this->sim->number, 2, LineBias::PULL_UP, active_low: true)->debounce(20_000);

    foreach ([false, true, false, true, false] as $up) {
        $this->sim->pull(2, $up);
    }

    $pressed = $button->listen(500, true, true);
    usleep(50_000);

    expect($pressed?->edge)->toBe(SignalEdge::RISING)
        ->and($button->pollEdges(true, true))->toBe([])
        ->and($button->read())->toBeTrue();
});

it('refuses a pin already held the other way, and a line the chip does not have', function () {
    $this->driver->output($this->sim->number, 1);

    expect(fn () => $this->driver->input($this->sim->number, 1))->toThrow(DigitalIOException::class, 'is not an input')
        ->and(fn () => $this->driver->output($this->sim->number, 9))->toThrow(DigitalIOException::class, "Could not request line 9 on /dev/gpiochip{$this->sim->number}");
});
