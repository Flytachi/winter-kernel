<?php

declare(strict_types=1);

namespace Flytachi\Winter\Kernel\Process\Engine;

use Flytachi\Winter\Kernel\Concurrent\Executors;
use Flytachi\Winter\Kernel\Concurrent\Future;
use Flytachi\Winter\Kernel\Process\Internal\Termination;
use Flytachi\Winter\Kernel\Process\InterruptedException;
use Flytachi\Winter\Kernel\Process\RuntimeShutdown;

/**
 * Coroutine backend.
 *
 * The body runs inside {@see \Swoole\Coroutine\run()}, so `spawn()` yields real
 * concurrency and `sleep()` never blocks the process. Cancellation is Java-like:
 * a stop request cancels the body coroutine, so a blocked `sleep()` wakes at once
 * and throws {@see InterruptedException} instead of running to completion. A grace
 * timer force-exits if the body ignores the request and keeps yielding.
 */
final class SwooleEngine implements ProcessEngine
{
    private bool $stop = false;
    private int $inFlight = 0;
    private ?\Swoole\Coroutine\Channel $semaphore = null;
    private ?int $bodyCid = null;
    private ?int $graceTimerId = null;
    private ?int $heartbeatTimerId = null;
    private bool $interruptDelivered = false;
    /** A stop is pending for the body, now idle: its next wait is interrupted. */
    private bool $interruptPending = false;
    /** @var callable|null */
    private $onForceExit = null;

    /**
     * @param int $concurrency Maximum simultaneous tasks; 0 means unlimited.
     * @param float $grace Seconds to wait after a stop request before forcing exit; 0 disables.
     */
    public function __construct(
        private readonly int $concurrency,
        private readonly float $grace,
    ) {
    }

    /**
     * {@inheritDoc}
     */
    public function enter(
        callable $body,
        array $signals = [],
        ?callable $onForceExit = null,
        ?callable $onHeartbeat = null,
    ): void {
        $error = null;
        $this->onForceExit = $onForceExit;

        // A broken pipe must not kill a long-lived process; handle EPIPE in code. Set
        // before the coroutine starts, not inside it: from Swoole 6.3.1 `pcntl_signal()`
        // is disabled within a coroutine — a warning, and the signal left as it was. A
        // disposition belongs to the process, so it holds in the coroutine all the same.
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGPIPE, SIG_IGN);
        }

        \Swoole\Coroutine\run(function () use ($body, $signals, $onHeartbeat, &$error): void {
            $this->bodyCid = \Swoole\Coroutine::getCid();

            if ($this->concurrency > 0) {
                $this->semaphore = new \Swoole\Coroutine\Channel($this->concurrency);
                for ($i = 0; $i < $this->concurrency; $i++) {
                    $this->semaphore->push(true);
                }
            }

            foreach ($signals as $signo => $handler) {
                \Swoole\Process::signal($signo, $handler);
            }
            if ($onHeartbeat !== null) {
                $this->heartbeatTimerId = \Swoole\Timer::tick(1000, static fn() => $onHeartbeat());
            }

            $signos = array_keys($signals);

            try {
                $body();
                // Drain in-flight tasks on the normal path; skip when cancelled
                // (Coroutine\run drains the rest) to avoid busy-waiting.
                while ($this->inFlight > 0 && !\Swoole\Coroutine::isCanceled()) {
                    \Swoole\Coroutine::sleep(0.01);
                }
            } catch (InterruptedException) {
            } catch (\Throwable $e) {
                $error = $e;
            } finally {
                // Drop timers and signal listeners so the reactor can go idle and
                // Coroutine\run returns. Registered signal handlers keep the event
                // loop alive on their own — without this the process hangs after the
                // body is done, only escaping via the grace timer (or never, grace=0).
                $this->disarmGrace();
                if ($this->heartbeatTimerId !== null) {
                    \Swoole\Timer::clear($this->heartbeatTimerId);
                    $this->heartbeatTimerId = null;
                }
                foreach ($signos as $signo) {
                    \Swoole\Process::signal($signo, null);
                }

                // Timers the engine does not own keep the reactor alive just the same —
                // a connection pool's housekeeper above all — so Coroutine\run would never
                // return and the process would hang with its grace timer already gone.
                // Released only once the last spawned task is done: on the cancelled
                // path tasks may still be running, and must not lose their pool.
                \Swoole\Coroutine::create(function (): void {
                    while ($this->inFlight > 0) {
                        \Swoole\Coroutine::sleep(0.01);
                    }
                    RuntimeShutdown::runAll();
                });
            }
        });

        if ($error !== null) {
            throw $error;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function spawn(callable $task): Future
    {
        $this->semaphore?->pop();
        $this->inFlight++;

        $wrapped = function () use ($task): mixed {
            try {
                return $task();
            } finally {
                $this->inFlight--;
                $this->semaphore?->push(true);
            }
        };

        return Executors::common()->submit($wrapped);
    }

    /**
     * {@inheritDoc}
     */
    public function sleep(float $seconds): void
    {
        // The body's wait after a unit the stop let finish: interrupted at once. Only the
        // body's — a spawned task is drained, never interrupted.
        if ($this->interruptPending && !$this->interruptDelivered && \Swoole\Coroutine::getCid() === $this->bodyCid) {
            $this->interruptDelivered = true;
            throw new InterruptedException();
        }
        \Swoole\Coroutine::sleep($seconds);
        // Throw only if this coroutine was cancelled (an IDLE wait woken by a stop).
        // A BUSY unit is not cancelled, so its sleeps return normally.
        if (\Swoole\Coroutine::isCanceled() && !$this->interruptDelivered) {
            $this->interruptDelivered = true;
            throw new InterruptedException();
        }
    }

    /**
     * {@inheritDoc}
     */
    public function running(): bool
    {
        return !$this->stop;
    }

    /**
     * {@inheritDoc}
     */
    public function interruptIdle(): void
    {
        if ($this->stop) {
            $this->interruptPending = true;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function requestStop(bool $interrupt): void
    {
        if ($this->stop) {
            return;
        }
        $this->stop = true;

        // Arm the grace backstop BEFORE the cancel. Arming a timer in the same
        // handler *after* Coroutine::cancel() swallows the body's pending resume,
        // freezing it until the timer fires — so a fast IDLE drain would instead
        // always wait the full grace. Order matters here.
        if ($this->graceTimerId === null && $this->grace > 0) {
            $this->graceTimerId = \Swoole\Timer::after(
                (int) ($this->grace * 1000),
                function (): void {
                    if ($this->onForceExit !== null) {
                        ($this->onForceExit)();
                    }
                    // A timer callback runs inside a coroutine, and there `exit()` does
                    // not exit: Swoole raises Swoole\ExitException, execution continues
                    // past this line and the process lives on — so the backstop that is
                    // supposed to force a stuck body down never fired at all.
                    Termination::leave(1);
                }
            );
        }

        // Wake an IDLE body blocked in an interruptible point; leave a BUSY unit
        // to finish (do not cancel it).
        if ($interrupt && $this->bodyCid !== null) {
            \Swoole\Coroutine::cancel($this->bodyCid);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function inFlight(): int
    {
        return $this->inFlight;
    }

    /**
     * Cancels the grace timer, if armed, so a finished process exits at once.
     */
    private function disarmGrace(): void
    {
        if ($this->graceTimerId !== null) {
            \Swoole\Timer::clear($this->graceTimerId);
            $this->graceTimerId = null;
        }
    }
}
