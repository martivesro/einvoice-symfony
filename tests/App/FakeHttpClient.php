<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Tests\App;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Answers from a queue and records every request, so tests can assert the exact traffic. */
final class FakeHttpClient implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var list<ResponseInterface|ClientExceptionInterface> */
    private array $queue = [];

    public function queue(ResponseInterface|ClientExceptionInterface ...$answers): self
    {
        foreach ($answers as $answer) {
            $this->queue[] = $answer;
        }

        return $this;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $answer = \array_shift($this->queue);
        if ($answer === null) {
            throw new \LogicException(\sprintf('Unexpected request %s %s.', $request->getMethod(), $request->getUri()));
        }
        if ($answer instanceof ClientExceptionInterface) {
            throw $answer;
        }

        return $answer;
    }

    public function request(int $index): RequestInterface
    {
        return $this->requests[$index] ?? throw new \OutOfBoundsException(\sprintf('No request #%d was sent.', $index));
    }

    public function requestCount(): int
    {
        return \count($this->requests);
    }

    public function pending(): int
    {
        return \count($this->queue);
    }
}
