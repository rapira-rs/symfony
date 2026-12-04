<?php

declare(strict_types=1);

namespace Rapira\Symfony\Tests\Feature;

use Rapira\Exception\WorkDiscardedException;
use Rapira\Http\Exchange;
use Rapira\Http\Multipart;
use Rapira\Http\UploadedFile;
use Rapira\LogLevel;
use Rapira\Mode;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
use Rapira\Symfony\Tests\Support\BootRecordingKernel;
use Rapira\Symfony\Tests\Support\FakeRuntimeLifecycle;
use Rapira\Symfony\Tests\Support\ForeignDispatcher;
use Rapira\Symfony\Tests\Support\ScriptedExchange;
use Rapira\Symfony\Tests\Support\TestKernel;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Expect;
use Testo\Test;

/**
 * The Runtime's receive loop in {@see Mode::Dispatcher}, with the host replaced by a scripted dispatcher.
 */
#[Test]
final class DispatcherModeTest
{
    use FakeRuntimeLifecycle;

    public function servesEveryExchangeAndTerminatesEachBeforeTheNextReceive(): void
    {
        $first = FakeExchange::for('/one');
        $second = FakeExchange::for('/two');
        $dispatcher = new FakeHttpDispatcher($first, $second);
        $kernel = new TestKernel();
        $dispatcher->beforeReceive = static function () use ($kernel): void {
            $kernel->events[] = 'receive';
        };

        $this->serve($kernel, $dispatcher);

        Assert::same($kernel->events, [
            'receive', 'handle:/one', 'terminate:/one',
            'receive', 'handle:/two', 'terminate:/two',
            'receive',
        ]);
        Assert::same($first->getBody(), '/one');
        Assert::same($second->getBody(), '/two');
        Assert::true($first->isFinalized());
        Assert::true($second->isFinalized());
        Assert::notSame($kernel->requests[0], $kernel->requests[1]);
    }

    public function cancelledExchangeIsSkipped(): void
    {
        $cancelled = FakeExchange::for('/cancelled');
        $cancelled->discard();
        $healthy = FakeExchange::for('/healthy');
        $kernel = new TestKernel();

        $this->serve($kernel, new FakeHttpDispatcher($cancelled, $healthy));

        Assert::same($kernel->events, ['handle:/healthy', 'terminate:/healthy']);
        Assert::null($cancelled->status);
        Assert::true($healthy->isFinalized());
    }

    public function exchangeClosedByTheHostMidResponseStillTerminatesAndTheLoopGoesOn(): void
    {
        $gone = FakeExchange::for('/gone');
        $gone->discardOnWrite();
        $healthy = FakeExchange::for('/healthy');
        $kernel = new TestKernel();

        $this->serve($kernel, new FakeHttpDispatcher($gone, $healthy));

        Assert::same($kernel->events, ['handle:/gone', 'terminate:/gone', 'handle:/healthy', 'terminate:/healthy']);
        Assert::true($healthy->isFinalized());
    }

    public function discardRaisedByTheApplicationItselfEndsTheLoop(): void
    {
        $dispatcher = new FakeHttpDispatcher(FakeExchange::for('/terminate-fail'), FakeExchange::for('/must-not-run'));
        $kernel = new TestKernel(
            terminate: static fn() => throw new WorkDiscardedException('application terminate discard'),
        );

        $host = $this->serve($kernel, $dispatcher, result: 1);

        Assert::same($dispatcher->receives, 1);
        Assert::count($host->logs, 1);
        Assert::instanceOf($host->logs[0]['context']['exception'], WorkDiscardedException::class);
    }

    public function kernelBootsBeforeTheFirstReceive(): void
    {
        $dispatcher = new FakeHttpDispatcher(FakeExchange::for('/one'));
        $kernel = new BootRecordingKernel(new TestKernel());
        $dispatcher->beforeReceive = static function () use ($dispatcher, $kernel): void {
            $kernel->inner->events[] = 'receive:' . $dispatcher->receives;
        };

        $this->serve($kernel, $dispatcher);

        Assert::same(\array_slice($kernel->inner->events, 0, 3), ['boot', 'receive:1', 'handle:/one']);
    }

    public function bootFailurePropagatesBeforeAnyExchangeIsTaken(): never
    {
        $dispatcher = new FakeHttpDispatcher(FakeExchange::for('/must-not-run'));
        $kernel = new BootRecordingKernel(new TestKernel(), new \RuntimeException('container broken'));
        (new FakeRuntime(Mode::Dispatcher, $dispatcher))->install();

        Expect::exception(\RuntimeException::class)->withMessage('container broken');
        try {
            self::runtime()->getRunner($kernel)->run();
        } finally {
            Assert::same($dispatcher->receives, 0);
        }
    }

    public function kernelFailureIsAnsweredWithA500LoggedAndEndsTheLoop(): void
    {
        $failing = FakeExchange::for('/fail');
        $next = FakeExchange::for('/must-not-run');
        $dispatcher = new FakeHttpDispatcher($failing, $next);
        $failure = new \RuntimeException('kernel failed');
        $kernel = new TestKernel(static function () use ($failure): never {
            echo 'printed before';

            throw $failure;
        });

        $host = $this->serve($kernel, $dispatcher, result: 1);

        Assert::same($failing->status, 500);
        Assert::true($failing->isFinalized());
        Assert::same($failing->getBody(), 'Internal Server Error');
        Assert::same($kernel->events, ['handle:/fail']);
        Assert::same($dispatcher->receives, 1);
        Assert::null($next->status);
        Assert::count($host->logs, 1);
        Assert::same($host->logs[0]['level'], LogLevel::Error);
        Assert::same($host->logs[0]['context']['exception'], $failure);
    }

    public function kernelFailureIsAnsweredByAnExtendingRuntime(): void
    {
        $failing = FakeExchange::for('/fail');
        $kernel = new TestKernel(static fn() => throw new \RuntimeException('kernel failed'));

        $this->serve(
            $kernel,
            new FakeHttpDispatcher($failing),
            result: 1,
            failurePage: static fn(\Throwable $exception, Request $request): Response => new Response(
                \sprintf('%s at %s', $exception->getMessage(), $request->getPathInfo()),
                503,
                ['Retry-After' => '30'],
            ),
        );

        Assert::same($failing->status, 503);
        Assert::same($failing->header('Retry-After'), '30');
        Assert::same($failing->getBody(), 'kernel failed at /fail');
    }

    public function failureResponseThatFailsFallsBackToA500(): void
    {
        $failing = FakeExchange::for('/fail');
        $kernel = new TestKernel(static fn() => throw new \RuntimeException('kernel failed'));

        $host = $this->serve(
            $kernel,
            new FakeHttpDispatcher($failing),
            result: 1,
            failurePage: static fn(): never => throw new \LogicException('page failed'),
        );

        Assert::same($failing->status, 500);
        Assert::true($failing->isFinalized());
        Assert::count($host->logs, 1);
    }

    public function exchangeIsReleasedBeforeTheNextReceive(): void
    {
        $exchange = FakeExchange::for('/');
        $reference = \WeakReference::create($exchange);
        $dispatcher = new FakeHttpDispatcher($exchange);
        unset($exchange);
        $released = null;
        $dispatcher->beforeReceive = static function () use ($dispatcher, $reference, &$released): void {
            $dispatcher->receives === 2 and $released = $reference->get() === null;
        };

        $this->serve(new TestKernel(), $dispatcher);

        Assert::true($released);
    }

    public function refusesADispatcherOfAnotherPlugin(): never
    {
        (new FakeRuntime(Mode::Dispatcher, new ForeignDispatcher()))->install();

        Expect::exception(\LogicException::class)
            ->withMessage('Rapira Dispatcher mode requires an HTTP dispatcher; got ' . ForeignDispatcher::class . '.');

        self::runtime()->getRunner(new TestKernel());
    }

    /**
     * Holds whether the loop survives the rejection or not.
     */
    public function terminalInterimStatusNeverReachesTheClient(): void
    {
        $exchange = new ScriptedExchange(FakeExchange::for('/'));
        $kernel = new TestKernel(static fn(): Response => new Response('', 103));

        try {
            $this->serve($kernel, new FakeHttpDispatcher($exchange));
        } catch (\LogicException) {
        }

        Assert::false(\in_array(103, $exchange->heads, true));
    }

    /**
     * Holds whether the loop survives the rejection or not.
     */
    public function eventStreamResponseIsNeverStreamed(): void
    {
        if (!\class_exists(EventStreamResponse::class)) {
            throw new SkipTest('EventStreamResponse requires Symfony 7.3 or newer.');
        }

        $exchange = new ScriptedExchange(FakeExchange::for('/'));
        $kernel = new TestKernel(
            static fn(): Response => new EventStreamResponse(static fn(): iterable => yield 'event'),
        );

        try {
            $this->serve($kernel, new FakeHttpDispatcher($exchange));
        } catch (\LogicException) {
        }

        Assert::false(\in_array(200, $exchange->heads, true));
        Assert::string($exchange->exchange->getBody())->notContains('event');
    }

    public function requestConversionFailureIsAnsweredWithAnErrorAndTheLoopGoesOn(): void
    {
        $missing = \sys_get_temp_dir() . '/rapira-missing-' . \bin2hex(\random_bytes(8));
        $failing = FakeExchange::for('/upload', 'POST', body: new Multipart([], [
            new UploadedFile('file', 'named.txt', 'text/plain', [], $missing, 10),
        ]));

        $this->assertAnsweredWith500AndTheNextServed($failing, $failing, new TestKernel());
    }

    public function eventStreamResponseIsAnsweredWithAnErrorAndTheLoopGoesOn(): void
    {
        if (!\class_exists(EventStreamResponse::class)) {
            throw new SkipTest('EventStreamResponse requires Symfony 7.3 or newer.');
        }

        $failing = FakeExchange::for('/events');
        $kernel = new TestKernel(static fn(Request $request): Response => $request->getPathInfo() === '/events'
            ? new EventStreamResponse(static fn(): iterable => yield 'event')
            : new Response($request->getPathInfo()));

        $this->assertAnsweredWith500AndTheNextServed($failing, $failing, $kernel);
    }

    public function terminalInterimStatusIsAnsweredWithAnErrorAndTheLoopGoesOn(): void
    {
        $failing = FakeExchange::for('/early');
        $kernel = new TestKernel(static fn(Request $request): Response => $request->getPathInfo() === '/early'
            ? new Response('', 103)
            : new Response($request->getPathInfo()));

        $this->assertAnsweredWith500AndTheNextServed($failing, $failing, $kernel);
    }

    public function headerValueTheHostRejectsIsAnsweredWithAnErrorAndTheLoopGoesOn(): void
    {
        $failing = new ScriptedExchange(FakeExchange::for('/bad-header'));
        $kernel = new TestKernel(static fn(Request $request): Response => $request->getPathInfo() === '/bad-header'
            ? new Response('body', 200, ['X-Bad' => "one\r\ntwo"])
            : new Response($request->getPathInfo()));

        $this->assertAnsweredWith500AndTheNextServed($failing, $failing->exchange, $kernel);
    }

    public function streamFailingBeforeItPrintsIsAnsweredWithAnErrorAndStillTerminated(): void
    {
        $failing = FakeExchange::for('/stream');
        $kernel = new TestKernel(static fn(Request $request): Response => $request->getPathInfo() === '/stream'
            ? new StreamedResponse(static fn() => throw new \RuntimeException('stream failed'))
            : new Response($request->getPathInfo()));

        $this->assertAnsweredWith500AndTheNextServed($failing, $failing, $kernel);

        Assert::same($kernel->events, ['handle:/stream', 'terminate:/stream', 'handle:/next', 'terminate:/next']);
    }

    public function streamFailingAfterItsHeadIsOutIsLoggedTerminatesAndKeepsServing(): void
    {
        $failing = FakeExchange::for('/stream');
        $next = FakeExchange::for('/next');
        $failure = new \RuntimeException('stream failed');
        $kernel = new TestKernel(static fn(Request $request): Response => $request->getPathInfo() === '/next'
            ? new Response('healthy')
            : new StreamedResponse(static function () use ($failure): void {
                echo 'partial';
                \ob_flush();

                throw $failure;
            }));

        $host = $this->serve($kernel, new FakeHttpDispatcher($failing, $next));

        Assert::same($failing->status, 200);
        Assert::same($failing->getBody(), 'partial');
        Assert::false($failing->isFinalized());
        Assert::same($kernel->events, ['handle:/stream', 'terminate:/stream', 'handle:/next', 'terminate:/next']);
        Assert::same($next->getBody(), 'healthy');
        Assert::true($next->isFinalized());
        Assert::count($host->logs, 1);
        Assert::same($host->logs[0]['context']['exception'], $failure);
    }

    public function requestConversionFailureOnAClosedExchangeIsLoggedAndTheLoopGoesOn(): void
    {
        $missing = \sys_get_temp_dir() . '/rapira-missing-' . \bin2hex(\random_bytes(8));
        $gone = FakeExchange::for('/upload', 'POST', body: new Multipart([], [
            new UploadedFile('file', 'named.txt', 'text/plain', [], $missing, 10),
        ]));
        $gone->discardOnWrite();
        $kernel = new TestKernel();

        $host = $this->serve($kernel, new FakeHttpDispatcher($gone, FakeExchange::for('/next')));

        Assert::null($gone->status);
        Assert::same($kernel->events, ['handle:/next', 'terminate:/next']);
        Assert::count($host->logs, 1);
    }

    public function failureResponseFailingAfterItsHeadIsOutIsNotAnsweredTwice(): void
    {
        $failing = new ScriptedExchange(FakeExchange::for('/fail'));
        $failure = new \RuntimeException('kernel failed');
        $kernel = new TestKernel(static fn() => throw $failure);

        $host = $this->serve(
            $kernel,
            new FakeHttpDispatcher($failing),
            result: 1,
            failurePage: static fn(): Response => new StreamedResponse(static function (): never {
                echo 'partial';
                \ob_flush();

                throw new \LogicException('page failed');
            }, 503),
        );

        Assert::same($failing->heads, [503]);
        Assert::same($failing->exchange->getBody(), 'partial');
        Assert::false($failing->isFinalized());
        Assert::count($host->logs, 1);
        Assert::same($host->logs[0]['context']['exception'], $failure);
    }

    public function applicationRemovingTheDispatcherOutputBufferEndsTheLoop(): void
    {
        $dispatcher = new FakeHttpDispatcher(FakeExchange::for('/'), FakeExchange::for('/must-not-run'));
        $kernel = new TestKernel(static function (): Response {
            \ob_end_clean();

            return new Response('body');
        });
        $level = \ob_get_level();

        $host = $this->serve($kernel, $dispatcher, result: 1);

        Assert::same(\ob_get_level(), $level);
        Assert::same($dispatcher->receives, 1);
        Assert::same($kernel->events, ['handle:/']);
        Assert::count($host->logs, 1);
        Assert::same(
            $host->logs[0]['context']['exception']->getMessage(),
            'The application removed the Dispatcher output buffer.',
        );
    }

    public function responseRemovingTheDispatcherOutputBufferEndsTheLoopOverAFailedWrite(): void
    {
        $exchange = new ScriptedExchange(FakeExchange::for('/'));
        $exchange->bodyFailure = new \RuntimeException('write failed');
        $dispatcher = new FakeHttpDispatcher($exchange, FakeExchange::for('/must-not-run'));
        $kernel = new TestKernel(static fn(): Response => new StreamedResponse(static function (): void {
            echo 'partial';
            \ob_flush();
            \ob_end_clean();
        }));
        $level = \ob_get_level();

        $host = $this->serve($kernel, $dispatcher, result: 1);

        Assert::same(\ob_get_level(), $level);
        Assert::same($dispatcher->receives, 1);
        Assert::same($kernel->events, ['handle:/']);
        Assert::count($host->logs, 1);
        Assert::same(
            $host->logs[0]['context']['exception']->getMessage(),
            'The response removed the Dispatcher output buffer.',
        );
    }

    public function responseRemovingAnOutputBufferItDoesNotOwnEndsTheLoop(): void
    {
        $dispatcher = new FakeHttpDispatcher(FakeExchange::for('/'), FakeExchange::for('/must-not-run'));
        $kernel = new TestKernel(static fn(): Response => new StreamedResponse(static function (): void {
            \ob_end_clean();
            \ob_end_clean();
        }));
        $level = \ob_get_level();

        \ob_start();
        try {
            $host = $this->serve($kernel, $dispatcher, result: 1);
        } finally {
            \ob_get_level() > $level and \ob_end_clean();
        }

        Assert::same(\ob_get_level(), $level);
        Assert::same($dispatcher->receives, 1);
        Assert::count($host->logs, 1);
        Assert::string($host->logs[0]['context']['exception']->getMessage())->contains('output buffer');
    }

    /**
     * @param FakeExchange $answer What $failing records the answer in.
     */
    private function assertAnsweredWith500AndTheNextServed(Exchange $failing, FakeExchange $answer, TestKernel $kernel): void
    {
        $next = FakeExchange::for('/next');

        $host = $this->serve($kernel, new FakeHttpDispatcher($failing, $next));

        Assert::same($answer->status, 500);
        Assert::true($answer->isFinalized());
        Assert::same($next->getBody(), '/next');
        Assert::count($host->logs, 1);
        Assert::same($host->logs[0]['level'], LogLevel::Error);
        Assert::instanceOf($host->logs[0]['context']['exception'], \Throwable::class);
    }

    /**
     * @param null|\Closure(\Throwable, Request): Response $failurePage
     */
    private function serve(
        HttpKernelInterface $kernel,
        FakeHttpDispatcher $dispatcher,
        int $result = 0,
        ?\Closure $failurePage = null,
    ): FakeRuntime {
        $host = (new FakeRuntime(Mode::Dispatcher, $dispatcher))->install();

        Assert::same(self::runtime($failurePage)->getRunner($kernel)->run(), $result);

        return $host;
    }
}
