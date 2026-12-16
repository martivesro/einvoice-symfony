<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Sapi;

use Martive\EInvoice\Country\Sk\ParticipantId;
use Martive\EInvoice\Country\Sk\Sapi\ClientCredentials;
use Martive\EInvoice\Country\Sk\Sapi\Exception\InvalidArgumentException;
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;
use Martive\EInvoice\Country\Sk\Sapi\SapiClientFactory as CoreSapiClientFactory;
use Martive\EInvoice\Country\Sk\Sapi\SapiOptions;
use Martive\EInvoice\Country\Sk\Sapi\TokenStore;
use Psr\Clock\ClockInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds SAPI-SK clients at runtime, for applications that keep one set of
 * provider credentials per customer (in a database, a vault) instead of in
 * the configuration.
 *
 * The HTTP client, the PSR-17 factories, the clock and the token store come
 * from the container; the base URL, the credentials and the participant come
 * from the caller. Every client built by one factory shares its token store,
 * so a second client for the same provider account reuses the token.
 *
 * A container service around the core's SapiClientFactory, which does the
 * work.
 */
final readonly class SapiClientFactory
{
    private CoreSapiClientFactory $factory;

    public function __construct(
        ClientInterface $httpClient,
        RequestFactoryInterface $requestFactory,
        StreamFactoryInterface $streamFactory,
        ?ClockInterface $clock = null,
        ?TokenStore $tokenStore = null,
    ) {
        $this->factory = new CoreSapiClientFactory($httpClient, $requestFactory, $streamFactory, $clock, $tokenStore);
    }

    /**
     * @param string               $baseUrl     the provider's SAPI root including the "/sapi" prefix
     * @param ParticipantId|string $participant the company the client acts for: a ParticipantId,
     *                                          "0245:<DIČ>", "iso6523-actorid-upis::0245:<DIČ>" or a bare DIČ
     * @param SapiOptions|null     $options     provider differences; the SAPI-SK 1.0 defaults when null
     *
     * @throws InvalidArgumentException the participant is not a Slovak Peppol participant or DIČ,
     *                                  or the base URL is not usable
     */
    public function create(
        string $baseUrl,
        ClientCredentials $credentials,
        ParticipantId|string $participant,
        ?SapiOptions $options = null,
    ): SapiClient {
        return $this->factory->create($baseUrl, $credentials, $participant, $options);
    }

    /**
     * create() with the client id and secret as plain strings.
     *
     * @throws InvalidArgumentException as create(), or the id or secret is empty
     */
    public function createWithSecret(
        string $baseUrl,
        string $clientId,
        #[\SensitiveParameter]
        string $clientSecret,
        ParticipantId|string $participant,
        ?SapiOptions $options = null,
    ): SapiClient {
        return $this->factory->createWithSecret($baseUrl, $clientId, $clientSecret, $participant, $options);
    }

    /** The store every client of this factory shares. */
    public function tokenStore(): TokenStore
    {
        return $this->factory->tokenStore();
    }

    /**
     * Reads "0245:<DIČ>", the full "iso6523-actorid-upis::0245:<DIČ>" or a bare DIČ.
     *
     * @throws InvalidArgumentException
     */
    public static function participant(string $value): ParticipantId
    {
        return CoreSapiClientFactory::participant($value);
    }
}
