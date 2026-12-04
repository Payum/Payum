<?php

declare(strict_types=1);

namespace Payum\Nano;

use Payum\Core\Exception\Http\HttpException;
use Payum\Core\Exception\LogicException;
use Payum\Core\Exception\RuntimeException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * Reads from a Nano node over its JSON RPC. It never signs or sends anything.
 */
final class NanoApi
{
    public function __construct(
        private readonly NanoConfig $config,
        private readonly ClientInterface $client,
        private readonly RequestFactoryInterface $requestFactory,
        private readonly StreamFactoryInterface $streamFactory,
    ) {
    }

    /**
     * The hash of a block sent to the merchant's account and not yet received, carrying at least $amountRaw,
     * or null when there is none.
     *
     * @throws ClientExceptionInterface
     */
    public function findReceivable(string $amountRaw): ?string
    {
        $response = $this->call([
            'action' => 'receivable',
            'account' => $this->config->account,
            'threshold' => $amountRaw,
            'count' => '100',
        ]);

        // A node answers an empty result with "" rather than {}.
        $blocks = $response['blocks'] ?? null;

        if (! is_array($blocks)) {
            return null;
        }

        foreach ($blocks as $hash => $amount) {
            if (is_string($amount) && NanoAmount::compare($amount, $amountRaw) >= 0) {
                return (string) $hash;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $payload
     * @return array<string, mixed>
     * @throws ClientExceptionInterface
     */
    private function call(array $payload): array
    {
        if (null === $this->config->rpcUrl) {
            throw new LogicException('The Nano gateway has no rpcUrl to ask.');
        }

        $request = $this->requestFactory
            ->createRequest('POST', $this->config->rpcUrl)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream(json_encode($payload, JSON_THROW_ON_ERROR)))
        ;

        $response = $this->client->sendRequest($request);

        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw HttpException::factory($request, $response);
        }

        $body = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($body)) {
            throw new RuntimeException('The Nano node answered with something other than a JSON object.');
        }

        if (isset($body['error'])) {
            throw new RuntimeException('The Nano node answered with an error: ' . (is_string($body['error']) ? $body['error'] : 'unknown'));
        }

        return $body;
    }
}
