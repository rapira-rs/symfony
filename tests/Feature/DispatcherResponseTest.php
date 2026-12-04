<?php

declare(strict_types=1);

namespace Rapira\Symfony\Tests\Feature;

use Rapira\Exception\WorkDiscardedException;
use Rapira\Http\Exchange;
use Rapira\Mode;
use Rapira\Sdk\Testing\Double\FakeRuntime;
use Rapira\Sdk\Testing\Double\Http\FakeExchange;
use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
use Rapira\Symfony\Tests\Support\FakeRuntimeLifecycle;
use Rapira\Symfony\Tests\Support\PhpProcess;
use Rapira\Symfony\Tests\Support\ReadCountingStream;
use Rapira\Symfony\Tests\Support\ScriptedExchange;
use Rapira\Symfony\Tests\Support\TestKernel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Testo\Assert;
use Testo\Core\Exception\SkipTest;
use Testo\Lifecycle\AfterTest;
use Testo\Test;

/**
 * How a Symfony response reaches the exchange in {@see Mode::Dispatcher}.
 */
#[Test]
final class DispatcherResponseTest
{
    use FakeRuntimeLifecycle;
    use PhpProcess;

    #[AfterTest]
    public function unregisterStreamWrapper(): void
    {
        ReadCountingStream::unregister();
    }

    public function ordinaryResponseIsWrittenWithRepeatedHeadersAndCookies(): void
    {
        $exchange = FakeExchange::for('/');
        $response = new Response('body', 201, ['X-Repeat' => ['one', 'two']]);
        $response->headers->setCookie(new Cookie('a', 'one'));
        $response->headers->setCookie(new Cookie('b', 'two'));

        $this->serve(static fn(): Response => $response, $exchange);

        Assert::same($exchange->status, 201);
        Assert::same($exchange->headers['X-Repeat'], ['one', 'two']);
        Assert::count($exchange->headers['Set-Cookie'], 2);
        Assert::same($exchange->chunks, ['body']);
        Assert::true($exchange->isFinalized());
    }

    public function temporaryFileResponseIsStreamedInsteadOfHandedToTheHost(): void
    {
        if (!\property_exists(BinaryFileResponse::class, 'tempFileObject')) {
            throw new SkipTest('SplTempFileObject responses require Symfony 7.1 or newer.');
        }

        $file = new \SplTempFileObject();
        $file->fwrite('temporary body');
        $exchange = FakeExchange::for('/temporary-file');

        $this->serve(static fn(): Response => new BinaryFileResponse($file), $exchange);

        Assert::same($exchange->status, 200);
        Assert::same($exchange->getBody(), 'temporary body');
        Assert::same($exchange->sentFiles, []);
        Assert::true($exchange->isFinalized());
    }

    public function bodyLongerThanOneWriteIsSplitUnderItsLength(): void
    {
        $exchange = FakeExchange::for('/');
        $body = \str_repeat('x', 8_388_608) . 'tail';

        $this->serve(static fn(): Response => new Response($body), $exchange);

        Assert::same($exchange->headers['Content-Length'], [(string) \strlen($body)]);
        Assert::same(\array_map(\strlen(...), $exchange->chunks), [8_388_608, 4]);
        Assert::true($exchange->getBody() === $body);
        Assert::true($exchange->isFinalized());
    }

    public function outputPrintedWhileHandlingLeadsTheBodyAndDropsAStaleLength(): void
    {
        $buffered = FakeExchange::for('/buffered');
        $streamed = FakeExchange::for('/streamed');
        $kernel = new TestKernel(static function (Request $request): Response {
            echo 'pre-';

            return $request->getPathInfo() === '/buffered'
                ? new Response('body', headers: ['Content-Length' => '4'])
                : new StreamedResponse(static function (): void {
                    echo 'body';
                }, headers: ['Content-Length' => '4']);
        });
        $level = \ob_get_level();

        Assert::same($this->serveWith($kernel, $buffered, $streamed), 0);

        Assert::same(\ob_get_level(), $level);
        Assert::same($buffered->getBody(), 'pre-body');
        Assert::null($buffered->header('content-length'));
        Assert::same($streamed->getBody(), 'pre-body');
        Assert::null($streamed->header('content-length'));
    }

    public function outputPrintedWhileHandlingNeverLeadsAFile(): void
    {
        $path = self::file('0123456789');
        $exchange = FakeExchange::for('/file');
        $kernel = new TestKernel(static function () use ($path): Response {
            echo 'stray';

            return new BinaryFileResponse($path, headers: ['Content-Type' => 'text/plain']);
        });

        try {
            Assert::same($this->serveWith($kernel, $exchange), 0);
        } finally {
            @\unlink($path);
        }

        Assert::same($exchange->headers['Content-Length'], ['10']);
        Assert::same($exchange->chunks, []);
        Assert::count($exchange->sentFiles, 1);
    }

    public function outputOfAFailedHandleIsDroppedAndTheBufferRestored(): void
    {
        $kernel = new TestKernel(static function (): never {
            echo 'partial';
            \ob_start();
            echo 'nested';

            throw new \RuntimeException('kernel failed');
        });
        $level = \ob_get_level();

        \ob_start();
        try {
            $result = $this->serveWith($kernel, FakeExchange::for('/'));
        } finally {
            $leaked = \ob_get_clean();
            Assert::same(\ob_get_level(), $level);
            Assert::same($leaked, '');
        }
        Assert::same($result, 1);
    }

    public function headRequestKeepsThePreparedContentLengthAndSendsNoBody(): void
    {
        $exchange = FakeExchange::for('/', 'HEAD');

        $this->serve(static fn(): Response => new Response('must-not-send', headers: ['Content-Length' => '13']), $exchange);

        Assert::same($exchange->headers['Content-Length'], ['13']);
        Assert::same($exchange->getBody(), '');
        Assert::true($exchange->isFinalized());
    }

    public function lowercaseHeadIsNotTreatedAsHead(): void
    {
        $exchange = FakeExchange::for('/', 'head');

        $this->serve(static fn(): Response => new Response('body'), $exchange);

        Assert::same($exchange->getBody(), 'body');
        Assert::true($exchange->isFinalized());
    }

    public function emptyStatusesSendNoBody(): void
    {
        foreach ([204, 304] as $status) {
            $exchange = FakeExchange::for('/');

            $this->serve(static fn(): Response => new Response('must-not-send', $status), $exchange);

            Assert::same($exchange->status, $status);
            Assert::same($exchange->getBody(), '');
            Assert::null($exchange->header('content-length'));
            Assert::true($exchange->isFinalized());
        }
    }

    public function streamedResponseIsForwardedAsItIsFlushedAndLeavesTheOuterBufferAlone(): void
    {
        $exchange = FakeExchange::for('/');
        $response = new StreamedResponse(static function (): void {
            echo 'one';
            \ob_flush();
            echo 'two';
        });
        $level = \ob_get_level();

        \ob_start();
        try {
            $this->serve(static fn(): Response => $response, $exchange);
            Assert::same(\ob_get_level(), $level + 1);
            Assert::same(\ob_get_contents(), '');
        } finally {
            \ob_end_clean();
        }

        Assert::same(\array_values(\array_filter($exchange->chunks, static fn(string $chunk): bool => $chunk !== '')), ['one', 'two']);
        Assert::true($exchange->isFinalized());
    }

    public function streamClosedByTheHostLeaksNothingAndTheLoopGoesOn(): void
    {
        $gone = new ScriptedExchange(FakeExchange::for('/gone'));
        $gone->bodyFailure = new WorkDiscardedException('gone');
        $next = FakeExchange::for('/next');
        $kernel = new TestKernel(static fn(): Response => new StreamedResponse(static function (): void {
            echo 'must-not-leak';
            \ob_flush();
            echo 'also-hidden';
        }));

        \ob_start();
        try {
            Assert::same($this->serveWith($kernel, $gone, $next), 0);
            Assert::same(\ob_get_contents(), '');
        } finally {
            \ob_end_clean();
        }

        Assert::same($kernel->events, ['handle:/gone', 'terminate:/gone', 'handle:/next', 'terminate:/next']);
        Assert::true($next->isFinalized());
    }

    public function outputBufferTheResponseCannotRemoveFailsWithoutHanging(): void
    {
        $script = \tempnam(\sys_get_temp_dir(), 'rapira-buffer-test-');
        \file_put_contents($script, <<<'PHP'
            <?php
            require getcwd() . '/vendor/autoload.php';

            use Rapira\Mode;
            use Rapira\Sdk\Testing\Double\FakeRuntime;
            use Rapira\Sdk\Testing\Double\Http\FakeExchange;
            use Rapira\Sdk\Testing\Double\Http\FakeHttpDispatcher;
            use Rapira\Symfony\Runtime;
            use Rapira\Symfony\Tests\Support\TestKernel;
            use Symfony\Component\HttpFoundation\StreamedResponse;

            $host = (new FakeRuntime(Mode::Dispatcher, new FakeHttpDispatcher(FakeExchange::for('/'))))->install();
            $kernel = new TestKernel(static fn() => new StreamedResponse(static function (): void {
                ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
                echo 'trapped';
            }));
            $result = (new Runtime(['debug' => false, 'error_handler' => false, 'env' => 'test']))->getRunner($kernel)->run();
            fwrite(STDERR, $result . ': ' . $host->logs[0]['context']['exception']->getMessage());
            PHP);

        try {
            [$status, $output] = self::runPhpScript($script);
        } finally {
            @\unlink($script);
        }

        Assert::same($status, 0);
        Assert::string($output)->contains('1: A nested output buffer cannot be removed safely.');
    }

    public function headRequestForAFileSendsItsLengthAndStillDeletesIt(): void
    {
        $path = self::file('0123456789');
        $exchange = FakeExchange::for('/file', 'HEAD');

        $this->serve(static fn(): Response => (new BinaryFileResponse(
            $path,
            headers: ['Content-Type' => 'application/octet-stream'],
        ))->deleteFileAfterSend(), $exchange);

        Assert::same($exchange->status, 200);
        Assert::same($exchange->headers['Content-Length'], ['10']);
        Assert::same(self::deliveredBody($exchange), '');
        Assert::true($exchange->isFinalized());
        Assert::false(\is_file($path));
    }

    public function headRequestForAFileDoesNotReadIt(): void
    {
        $path = self::file('0123456789');
        ReadCountingStream::register();
        $exchange = FakeExchange::for('/file', 'HEAD');

        $this->serve(static fn(): Response => (new BinaryFileResponse(
            ReadCountingStream::path($path),
            headers: ['Content-Type' => 'application/octet-stream'],
        ))->deleteFileAfterSend(), $exchange);

        Assert::same(ReadCountingStream::$bytesRead, 0);
        Assert::same($exchange->status, 200);
        Assert::same($exchange->headers['Content-Length'], ['10']);
        Assert::same(self::deliveredBody($exchange), '');
        Assert::true($exchange->isFinalized());
        Assert::false(\is_file($path));
    }

    public function emptyFileResponseStillDeletesTheFile(): void
    {
        foreach ([204, 304] as $status) {
            $path = self::file('cleanup');
            $exchange = FakeExchange::for('/file');

            $this->serve(static fn(): Response => (new BinaryFileResponse(
                $path,
                $status,
                ['Content-Type' => 'application/octet-stream'],
            ))->deleteFileAfterSend(), $exchange);

            Assert::same($exchange->status, $status);
            Assert::same(self::deliveredBody($exchange), '');
            Assert::true($exchange->isFinalized());
            Assert::false(\is_file($path));
        }
    }

    public function fileRangesAreServed(): void
    {
        $path = self::file('0123456789');
        $respond = static fn(): Response => (new BinaryFileResponse(
            $path,
            headers: ['Content-Type' => 'application/octet-stream'],
        ))->setChunkSize(2);
        $range = FakeExchange::for('/file', headers: ['range' => ['bytes=2-5']]);
        $unsatisfiable = FakeExchange::for('/file', headers: ['range' => ['bytes=999-1000']]);

        // A file handed to the host is read after the response is emitted, so it has to outlive the checks.
        try {
            $this->serve($respond, $range, $unsatisfiable);

            Assert::same($range->status, 206);
            Assert::same($range->headers['Content-Range'], ['bytes 2-5/10']);
            Assert::same(self::deliveredBody($range), '2345');
            Assert::true($range->isFinalized());
            Assert::same($unsatisfiable->status, 416);
            Assert::null($unsatisfiable->header('content-length'));
            Assert::same(self::deliveredBody($unsatisfiable), '');
            Assert::true($unsatisfiable->isFinalized());
        } finally {
            @\unlink($path);
        }
    }

    public function fileAndFileRangeAreHandedToTheHost(): void
    {
        $path = self::file('0123456789');
        $respond = static fn(): Response => new BinaryFileResponse($path, headers: ['Content-Type' => 'text/plain']);
        $whole = FakeExchange::for('/file');
        $range = FakeExchange::for('/file', headers: ['range' => ['bytes=2-5']]);

        try {
            $this->serve($respond, $whole, $range);
        } finally {
            @\unlink($path);
        }

        $realPath = (string) \realpath(\dirname($path)) . \DIRECTORY_SEPARATOR . \basename($path);
        Assert::same($whole->status, 200);
        Assert::same($whole->headers['Content-Length'], ['10']);
        Assert::same($whole->sentFiles, [['path' => $realPath, 'offset' => 0, 'length' => null]]);
        Assert::same($whole->chunks, []);
        Assert::true($whole->isFinalized());
        Assert::same($range->status, 206);
        Assert::same($range->sentFiles, [['path' => $realPath, 'offset' => 2, 'length' => 4]]);
        Assert::true($range->isFinalized());
    }

    public function fileTheHostRefusesIsStreamedUnderTheSameHead(): void
    {
        $path = self::file('0123456789');
        $exchange = FakeExchange::for('/file', headers: ['range' => ['bytes=2-5']]);
        $exchange->refuseFiles = true;

        try {
            $this->serve(static fn(): Response => new BinaryFileResponse($path, headers: ['Content-Type' => 'text/plain']), $exchange);
        } finally {
            @\unlink($path);
        }

        Assert::same($exchange->status, 206);
        Assert::same($exchange->headers['Content-Length'], ['4']);
        Assert::same($exchange->sentFiles, []);
        Assert::same($exchange->getBody(), '2345');
        Assert::true($exchange->isFinalized());
    }

    public function fileClosedByTheHostWhileHandedOverStillTerminatesAndTheLoopGoesOn(): void
    {
        $path = self::file('0123456789');
        $gone = new ScriptedExchange(FakeExchange::for('/gone'));
        $gone->fileFailure = new WorkDiscardedException('Client left.');
        $next = FakeExchange::for('/next');
        $kernel = new TestKernel(static fn(Request $request): Response => $request->getPathInfo() === '/gone'
            ? new BinaryFileResponse($path, headers: ['Content-Type' => 'text/plain'])
            : new Response('healthy'));

        try {
            Assert::same($this->serveWith($kernel, $gone, $next), 0);
        } finally {
            @\unlink($path);
        }

        Assert::same($gone->heads, [200]);
        Assert::same($gone->exchange->getBody(), '');
        Assert::same($kernel->events, ['handle:/gone', 'terminate:/gone', 'handle:/next', 'terminate:/next']);
        Assert::same($next->getBody(), 'healthy');
    }

    public function preparedSendfileResponsesUseRapiraOrPhpWithoutChangingTheRequest(): void
    {
        $path = self::file('0123456789');
        $trust = new \ReflectionProperty(BinaryFileResponse::class, 'trustXSendfileTypeHeader');
        $previous = $trust->getValue();
        BinaryFileResponse::trustXSendfileTypeHeader();

        try {
            foreach ([false, true] as $refuseFiles) {
                $exchange = FakeExchange::for('/file', headers: [
                    'x-sendfile-type' => ['X-Sendfile'],
                    'range' => ['bytes=2-5'],
                ]);
                $exchange->refuseFiles = $refuseFiles;
                $kernel = new TestKernel(static fn(Request $request): Response => (new BinaryFileResponse(
                    $path,
                    headers: ['Content-Type' => 'text/plain', 'X-Application' => 'kept'],
                ))->prepare($request));

                Assert::same($this->serveWith($kernel, $exchange), 0);

                Assert::same($exchange->status, 206);
                Assert::same(self::deliveredBody($exchange), '2345');
                Assert::null($exchange->header('x-sendfile'));
                Assert::same($exchange->header('x-application'), 'kept');
                Assert::count($exchange->sentFiles, $refuseFiles ? 0 : 1);
                Assert::true($exchange->isFinalized());
                Assert::same($kernel->requests[0]->headers->get('X-Sendfile-Type'), 'X-Sendfile');
            }
        } finally {
            $trust->setValue(null, $previous);
            @\unlink($path);
        }
    }

    public function fileDeletedAfterSendIsStreamedAndThenDeleted(): void
    {
        $path = self::file('0123456789');
        $exchange = FakeExchange::for('/file');

        $this->serve(static fn(): Response => (new BinaryFileResponse(
            $path,
            headers: ['Content-Type' => 'text/plain'],
        ))->deleteFileAfterSend(), $exchange);

        Assert::same($exchange->sentFiles, []);
        Assert::same($exchange->getBody(), '0123456789');
        Assert::true($exchange->isFinalized());
        Assert::false(\is_file($path));
    }

    public function streamedOutputIsForwardedInChunksAndOnEveryObFlush(): void
    {
        $exchange = FakeExchange::for('/');

        $this->serve(static fn(): Response => new StreamedResponse(static function (): void {
            for ($i = 0; $i < 100; ++$i) {
                echo 'a';
            }
            \ob_flush();
            echo \str_repeat('b', 10_000);
            echo 'c';
        }), $exchange);

        $chunks = \array_values(\array_filter($exchange->chunks, static fn(string $chunk): bool => $chunk !== ''));
        Assert::same($chunks[0], \str_repeat('a', 100));
        Assert::same(\implode('', \array_slice($chunks, 1)), \str_repeat('b', 10_000) . 'c');
        Assert::true(\count($chunks) > 2);
        Assert::true($exchange->isFinalized());
    }

    public function cleanedOutputIsNotForwarded(): void
    {
        $exchange = FakeExchange::for('/');

        $this->serve(static fn(): Response => new StreamedResponse(static function (): void {
            echo 'discarded';
            \ob_clean();
            echo 'kept';
        }), $exchange);

        Assert::same($exchange->getBody(), 'kept');
    }

    public function headerWithoutAValueIsSentEmpty(): void
    {
        $exchange = FakeExchange::for('/');
        $response = new Response('body');
        $response->headers->set('X-Empty', null);

        $this->serve(static fn(): Response => $response, $exchange);

        Assert::same($exchange->headers['X-Empty'], ['']);
    }

    /**
     * The body as the client receives it, whether written or handed to the host as a file.
     */
    private static function deliveredBody(FakeExchange $exchange): string
    {
        $body = $exchange->getBody();
        foreach ($exchange->sentFiles as $file) {
            $body .= (string) \file_get_contents($file['path'], offset: $file['offset'], length: $file['length']);
        }

        return $body;
    }

    private static function file(string $content): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'rapira-binary-');
        \file_put_contents($path, $content);

        return $path;
    }

    /**
     * @param \Closure(): Response $respond
     */
    private function serve(\Closure $respond, FakeExchange ...$exchanges): void
    {
        Assert::same($this->serveWith(new TestKernel($respond), ...$exchanges), 0);
    }

    private function serveWith(TestKernel $kernel, Exchange ...$exchanges): int
    {
        (new FakeRuntime(Mode::Dispatcher, new FakeHttpDispatcher(...$exchanges)))->install();

        return self::runtime()->getRunner($kernel)->run();
    }
}
