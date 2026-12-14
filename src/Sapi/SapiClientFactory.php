<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle\Sapi;

use Martive\EInvoice\Country\Sk\ParticipantId;
use Martive\EInvoice\Country\Sk\Sapi\ClientCredentials;
use Martive\EInvoice\Country\Sk\Sapi\Exception\InvalidArgumentException;
use Martive\EInvoice\Country\Sk\Sapi\InMemoryTokenStore;
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;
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
 */
final readonly class SapiClientFactory
{
    private TokenStore $tokenStore;

    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        private ?ClockInterface $clock = null,
        ?TokenStore $tokenStore = null,
    ) {
        $this->tokenStore = $tokenStore ?? new InMemoryTokenStore();
    }

    /**
     * @param string                $baseUrl     the provider's SAPI root including the "/sapi" prefix
     * @param ParticipantId|string  $participant the company the client acts for: a ParticipantId,
     *                                           "0245:<DIČ>", "iso6523-actorid-upis::0245:<DIČ>" or a bare DIČ
     * @param SapiOptions|null      $options     provider differences; the SAPI-SK 1.0 defaults when null
     *
     * @throws InvalidArgumentException the participant is not a Slovak Peppol participant or DIČ
     */
    public function create(
        string $baseUrl,
        ClientCredentials $credentials,
        ParticipantId|string $participant,
        ?SapiOptions $options = null,
    ): SapiClient {
        return new SapiClient(
            $baseUrl,
            $credentials,
            $participant instanceof ParticipantId ? $participant : self::participant($participant),
            $this->httpClient,
            $this->requestFactory,
            $this->streamFactory,
            $options ?? new SapiOptions(),
            $this->tokenStore,
            $this->clock,
        );
    }

    /**
     * Reads "0245:<DIČ>", the full "iso6523-actorid-upis::0245:<DIČ>" or a bare DIČ.
     *
     * @throws InvalidArgumentException
     */
    public static function participant(string $value): ParticipantId
    {
        $participant = \str_contains($value, ':') ? ParticipantId::parse($value) : ParticipantId::fromDic($value);
        if ($participant === null) {
            throw new InvalidArgumentException(\sprintf(
                'The SAPI-SK participant "%s" is neither "0245:<DIČ>" nor a Slovak DIČ.',
                \substr($value, 0, 64),
            ));
        }

        return $participant;
    }
}
