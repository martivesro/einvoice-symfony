<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle;

use Martive\EInvoice\Country\CountryProfile;
use Martive\EInvoice\Country\CountryProfiles;
use Martive\EInvoice\Country\Sk\Sapi\ClientCredentials;
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;
use Martive\EInvoice\Country\Sk\Sapi\SapiOptions;
use Martive\EInvoice\Peppol\Lookup\Dns\DnsOverHttpsResolver;
use Martive\EInvoice\Peppol\Lookup\Dns\SystemDnsResolver;
use Martive\EInvoice\Peppol\Lookup\LookupOptions;
use Martive\EInvoice\Peppol\Lookup\ParticipantLookup;
use Martive\EInvoice\Peppol\Lookup\PeppolNetwork;
use Martive\EInvoice\Peppol\Lookup\Signature\TrustAnchors;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Reader\Pdf\EmbeddedXmlExtractor;
use Martive\EInvoice\Validation\Extra\SanityRules;
use Martive\EInvoice\Validation\Messages\MessageTranslator;
use Martive\EInvoice\Validation\RuleSet;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoice\Writer\InvoiceWriter;
use Martive\EInvoice\Writer\Pdf\FacturXWriter;
use Martive\EInvoice\Xml\SafeXml;
use Martive\EInvoiceBundle\Command\InspectCommand;
use Martive\EInvoiceBundle\DependencyInjection\PeppolLookupServicesPass;
use Martive\EInvoiceBundle\DependencyInjection\SapiHttpServicesPass;
use Martive\EInvoiceBundle\Locale\CurrentLocale;
use Martive\EInvoiceBundle\Messages\MessageTranslatorFactory;
use Martive\EInvoiceBundle\Render\HtmlRendererFactory;
use Martive\EInvoiceBundle\Sapi\SapiClientFactory;
use Martive\EInvoiceBundle\Twig\EInvoiceExtension;
use Martive\EInvoiceBundle\Validation\ValidatorFactory;
use Martive\EInvoiceBundle\Validator\Constraints\EInvoiceValidator;
use Psr\Clock\ClockInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Twig\Extension\AbstractExtension;

/**
 * Registers the library's services: InvoiceReader, Validator (with
 * CountryProfiles), InvoiceWriter, FacturXWriter, MessageTranslator,
 * ParticipantLookup, SapiClientFactory and, when configured, SAPI-SK
 * clients; the bundle's CurrentLocale and HtmlRendererFactory; the EInvoice
 * validation constraint when symfony/validator is installed; the Twig
 * functions when Twig is; and the einvoice:inspect console command.
 *
 * Run "bin/console config:dump-reference martive_einvoice" for every option.
 */
final class MartiveEInvoiceBundle extends AbstractBundle
{
    public const RULE_SET_TAG = 'martive_einvoice.rule_set';

    public const COUNTRY_PROFILE_TAG = 'martive_einvoice.country_profile';

    /** Settings of a client that name a service; the rest are SapiOptions. */
    private const SAPI_SERVICE_KEYS = ['http_client', 'request_factory', 'stream_factory', 'clock', 'token_store'];

    private const SAPI_CLIENT_KEYS = ['base_url', 'client_id', 'client_secret', 'participant_id'];

    private const DNS_NATIVE = 'native';

    private const DNS_DOH = 'doh';

    protected string $extensionAlias = 'martive_einvoice';

    public function build(ContainerBuilder $container): void
    {
        // After the other "before optimization" passes, so that every bundle
        // and the application have registered their HTTP services.
        $container->addCompilerPass(new SapiHttpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
        $container->addCompilerPass(new PeppolLookupServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $root = self::arrayNode($definition->rootNode());
        $children = $root->children();

        $children->integerNode('max_bytes')
            ->info('Largest XML document, in bytes, the reader accepts. Larger input is refused before parsing.')
            ->min(1)
            ->defaultValue(SafeXml::DEFAULT_MAX_BYTES);
        $children->integerNode('max_container_bytes')
            ->info('Largest PDF or ISDOCX file, in bytes, the reader accepts. The XML inside is held to max_bytes.')
            ->min(1)
            ->defaultValue(EmbeddedXmlExtractor::DEFAULT_MAX_PDF_BYTES);

        $writer = $children->arrayNode('writer')->addDefaultsIfNotSet()->children();
        $writer->booleanNode('pretty_print')
            ->info('Indent the XML the InvoiceWriter produces.')
            ->defaultFalse();
        $writer->scalarNode('cii_guideline_id')
            ->info('Specification identifier (BT-24) written into CII (Format::Cii) in place of the invoice\'s own, for a CIUS or profile. Null: the invoice\'s own, else EN 16931 (urn:cen.eu:en16931:2017). UBL is not affected.')
            ->cannotBeEmpty()
            ->defaultNull();

        $facturX = $children->arrayNode('facturx')
            ->info('The FacturXWriter (experimental in the library: its API may change in a minor release).')
            ->addDefaultsIfNotSet()
            ->children();
        $facturX->booleanNode('allow_non_pdf_a')
            ->info('Also turn a PDF that is not PDF/A into a hybrid. The result is not a conformant Factur-X file.')
            ->defaultFalse();

        $messages = $children->arrayNode('messages')->addDefaultsIfNotSet()->children();
        $messages->arrayNode('catalogue_dirs')
            ->info('Directories of your own message catalogues (one <locale>.php per locale, nothing but a plain array of key => template; other files are not read), added in order on top of the library\'s: a later one wins where two have a key. See the library\'s docs/messages.md.')
            ->scalarPrototype()->cannotBeEmpty()->end();

        $html = $children->arrayNode('html')->addDefaultsIfNotSet()->children();
        $html->scalarNode('labels_dir')
            ->info('A directory of label files of your own for the HTML view (<locale>.php, a plain array of labels, see the library\'s src/Render/translations/en.php), searched before the built-in ones.')
            ->cannotBeEmpty()
            ->defaultNull();

        $this->peppolLookupNodes($children);

        $validation = $children->arrayNode('validation')->addDefaultsIfNotSet()->children();
        $validation->enumNode('preset')
            ->info('"peppol": Validator::default() (EN 16931, Peppol BIS Billing 3.0 and the seller country\'s rules). "en16931": Validator::en16931() (EN 16931 only, no country rules).')
            ->values([ValidatorFactory::PRESET_PEPPOL, ValidatorFactory::PRESET_EN16931])
            ->defaultValue(ValidatorFactory::PRESET_PEPPOL);
        $validation->booleanNode('sanity_rules')
            ->info('Add the library\'s own plausibility checks (Extra\SanityRules, rule ids MRT-…, all warnings).')
            ->defaultFalse();
        $validation->integerNode('sanity_max_days_ahead')
            ->info('With sanity_rules: how many days in the future an issue date may lie before MRT-001 warns.')
            ->min(0)
            ->defaultValue(7);

        $sapi = $children->arrayNode('sapi')
            ->addDefaultsIfNotSet()
            ->info('SAPI-SK clients. The keys at this level define the default client (autowired as SapiClient); "clients" defines named ones. The service ids at this level also apply to SapiClientFactory and are inherited by named clients.');
        self::sapiClientNodes($sapi->children(), true);
        $sapi->validate()
            ->ifTrue(static fn(mixed $v): bool => \is_array($v) && !\in_array(self::givenClientKeys($v), [0, \count(self::SAPI_CLIENT_KEYS)], true))
            ->thenInvalid('The default SAPI client needs all of base_url, client_id, client_secret and participant_id, or none of them. %s');
        $clients = $sapi->children()->arrayNode('clients')
            ->info('Named clients, e.g. one per company. Autowire one with "SapiClient $<name>SapiClient".')
            ->useAttributeAsKey('name')
            ->arrayPrototype();
        self::sapiClientNodes($clients->children(), false);
        $clients->validate()
            ->ifTrue(static fn(mixed $v): bool => \is_array($v) && self::givenClientKeys($v) !== \count(self::SAPI_CLIENT_KEYS))
            ->thenInvalid('A named SAPI client needs all of base_url, client_id, client_secret and participant_id. %s');
    }

    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();
        $maxBytes = self::int($config, 'max_bytes');
        $maxContainerBytes = self::int($config, 'max_container_bytes');

        // Private, with the class name as id: that id is what autowiring
        // resolves a type hint to.
        $services->set(InvoiceReader::class)
            ->args([$maxBytes, $maxContainerBytes]);

        $writer = self::array($config, 'writer');
        $services->set(InvoiceWriter::class)
            ->args([self::bool($writer, 'pretty_print'), self::nullableString($writer, 'cii_guideline_id')]);

        $services->set(FacturXWriter::class)
            ->args([
                self::bool(self::array($config, 'facturx'), 'allow_non_pdf_a'),
                null,
                new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
                $maxContainerBytes,
            ]);

        $services->set(CurrentLocale::class)
            ->args([
                \interface_exists(LocaleAwareInterface::class)
                    ? new Reference('translator', ContainerInterface::NULL_ON_INVALID_REFERENCE)
                    : null,
                new Reference(RequestStack::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ]);

        $services->set(MessageTranslator::class)
            ->factory([MessageTranslatorFactory::class, 'create'])
            ->args([\array_values(self::array(self::array($config, 'messages'), 'catalogue_dirs'))]);

        $services->set(HtmlRendererFactory::class)
            ->args([
                new Reference(CurrentLocale::class),
                self::nullableString(self::array($config, 'html'), 'labels_dir'),
                new Reference(MessageTranslator::class),
            ]);

        if (\class_exists(AbstractExtension::class)) {
            $services->set(EInvoiceExtension::class)
                ->args([new Reference(HtmlRendererFactory::class)])
                ->tag('twig.extension');
        }

        $builder->registerForAutoconfiguration(RuleSet::class)->addTag(self::RULE_SET_TAG);
        $builder->registerForAutoconfiguration(CountryProfile::class)->addTag(self::COUNTRY_PROFILE_TAG);

        $services->set(CountryProfiles::class)
            ->factory([ValidatorFactory::class, 'countryProfiles'])
            ->args([new TaggedIteratorArgument(self::COUNTRY_PROFILE_TAG)]);

        $validation = self::array($config, 'validation');
        $services->set(Validator::class)
            ->factory([ValidatorFactory::class, 'validator'])
            ->args([
                self::string($validation, 'preset'),
                new Reference(CountryProfiles::class),
                self::bool($validation, 'sanity_rules')
                    ? new Definition(SanityRules::class, [self::int($validation, 'sanity_max_days_ahead')])
                    : null,
                new TaggedIteratorArgument(self::RULE_SET_TAG),
            ]);

        $services->set(InspectCommand::class)
            ->args([
                new Reference(InvoiceReader::class),
                new Reference(Validator::class),
                new Reference(MessageTranslator::class),
                new Reference(CurrentLocale::class),
            ])
            ->tag('console.command');

        if (\class_exists(ConstraintValidator::class)) {
            $services->set(EInvoiceValidator::class)
                ->args([
                    new Reference(InvoiceReader::class),
                    new Reference(Validator::class),
                    \max($maxBytes, $maxContainerBytes),
                    new Reference(MessageTranslator::class),
                    new Reference(CurrentLocale::class),
                ])
                ->tag('validator.constraint_validator');
        }

        $this->loadSapi(self::array($config, 'sapi'), $builder);
        $this->loadPeppolLookup(self::array($config, 'peppol_lookup'), $builder);
    }

    /**
     * Registers ParticipantLookup. Nothing is read or resolved here: the
     * trust anchor files are read, and DNS and the SMP are asked, only when
     * the service is used. PeppolLookupServicesPass adds the HTTP services
     * and the cache.
     *
     * @param array<array-key, mixed> $lookup
     */
    private function loadPeppolLookup(array $lookup, ContainerBuilder $builder): void
    {
        $http = [
            'http_client' => self::nullableString($lookup, 'http_client') ?? '',
            'request_factory' => self::nullableString($lookup, 'request_factory') ?? '',
        ];

        $dns = self::string($lookup, 'dns_resolver');
        if ($dns === self::DNS_NATIVE) {
            $dnsResolver = new Definition(SystemDnsResolver::class);
        } elseif ($dns === self::DNS_DOH) {
            $builder->register('martive_einvoice.peppol_lookup.dns_resolver', DnsOverHttpsResolver::class)
                ->setArguments([null, null, self::string($lookup, 'doh_endpoint'), self::bool($lookup, 'require_dnssec')])
                ->addTag(PeppolLookupServicesPass::TAG, $http);
            $dnsResolver = new Reference('martive_einvoice.peppol_lookup.dns_resolver');
        } else {
            $dnsResolver = new Reference($dns);
        }

        $paths = \array_values(self::array($lookup, 'trust_anchors'));
        $trustAnchors = $paths === [] ? null : (new Definition(TrustAnchors::class, $paths))->setFactory([TrustAnchors::class, 'fromFiles']);

        $clock = self::nullableString($lookup, 'clock');
        $builder->register(ParticipantLookup::class, ParticipantLookup::class)
            ->setArguments([
                null,
                null,
                PeppolNetwork::from(self::string($lookup, 'network')),
                $dnsResolver,
                new Definition(LookupOptions::class, [
                    $trustAnchors,
                    self::bool($lookup, 'require_trusted_signature'),
                    self::int($lookup, 'cache_ttl'),
                    self::int($lookup, 'max_response_bytes'),
                    false,
                    self::nullableString($lookup, 'sml_zone'),
                ]),
                null,
                $clock !== null ? new Reference($clock) : new Reference(ClockInterface::class, ContainerInterface::NULL_ON_INVALID_REFERENCE),
            ])
            ->addTag(PeppolLookupServicesPass::TAG, [...$http, 'cache' => self::nullableString($lookup, 'cache') ?? '']);
    }

    private function peppolLookupNodes(NodeBuilder $children): void
    {
        $lookup = $children->arrayNode('peppol_lookup')
            ->info('The ParticipantLookup service: can a participant receive a document type over Peppol, and through which access point (SML over DNS, then the SMP over HTTPS). Nothing is looked up until you call it.')
            ->addDefaultsIfNotSet();
        $lookup->validate()
            ->ifTrue(static fn(mixed $v): bool => \is_array($v) && ($v['require_trusted_signature'] ?? false) === true && ($v['trust_anchors'] ?? []) === [])
            ->thenInvalid('"require_trusted_signature" needs "trust_anchors": without them no signature can be trusted, and every lookup would fail. %s');
        $c = $lookup->children();
        $c->enumNode('network')
            ->info('"production" or "test": the Peppol network whose SML is asked.')
            ->values(\array_map(static fn(PeppolNetwork $n): string => $n->value, PeppolNetwork::cases()))
            ->defaultValue(PeppolNetwork::Production->value);
        $c->scalarNode('dns_resolver')
            ->info('"native": PHP\'s dns_get_record() and the system resolver. "doh": DNS over HTTPS (doh_endpoint) through the HTTP client below. Anything else: the id of a service implementing Martive\\EInvoice\\Peppol\\Lookup\\Dns\\DnsResolver.')
            ->cannotBeEmpty()
            ->defaultValue(self::DNS_NATIVE);
        $c->scalarNode('doh_endpoint')
            ->info(\sprintf('With dns_resolver "doh": the JSON DNS API, e.g. "%s" or "%s". The resolver learns which participants you look up.', DnsOverHttpsResolver::CLOUDFLARE, DnsOverHttpsResolver::GOOGLE))
            ->cannotBeEmpty()
            ->defaultValue(DnsOverHttpsResolver::CLOUDFLARE);
        $c->booleanNode('require_dnssec')
            ->info('With dns_resolver "doh": refuse answers the resolver did not validate with DNSSEC.')
            ->defaultFalse();
        $c->arrayNode('trust_anchors')
            ->info('PEM (or DER) files of the root CA and the SMP CA of the network, e.g. "%kernel.project_dir%/config/peppol/root-g3.pem". The library does not ship them; see its docs/peppol-lookup.md. Read when the service is first used.')
            ->scalarPrototype()->cannotBeEmpty()->end();
        $c->booleanNode('require_trusted_signature')
            ->info('Throw unless an SMP signature chains to trust_anchors, instead of reporting a weaker status. Recommended for code that acts on the endpoint.')
            ->defaultFalse();
        $c->scalarNode('cache')
            ->info('Service id of a cache for the answers: a PSR-6 pool (e.g. "cache.app", wrapped in Martive\\EInvoiceBundle\\Peppol\\CacheLookupCache) or a Martive\\EInvoice\\Peppol\\Lookup\\LookupCache. Null: no cache.')
            ->cannotBeEmpty()
            ->defaultNull();
        $c->integerNode('cache_ttl')
            ->info('Seconds an answer stays in the cache.')
            ->min(1)
            ->defaultValue(3600);
        $c->integerNode('max_response_bytes')
            ->info('Largest SMP answer read, in bytes.')
            ->min(1)
            ->defaultValue(5 * 1024 * 1024);
        $c->scalarNode('sml_zone')
            ->info('A DNS zone of your own instead of the network\'s SML zone (a private test SML).')
            ->cannotBeEmpty()
            ->defaultNull();
        $services = [
            'http_client' => 'a PSR-18 client. Default: Psr\\Http\\Client\\ClientInterface (symfony/http-client registers it). Use one that does not follow redirects (max_redirects: 0) and has a timeout',
            'request_factory' => 'a PSR-17 request factory. Default: Psr\\Http\\Message\\RequestFactoryInterface, else the PSR-18 client when it is one',
            'clock' => 'a PSR-20 clock, for the activation dates of endpoints. Default: Psr\\Clock\\ClockInterface, else the system clock',
        ];
        foreach ($services as $key => $what) {
            $c->scalarNode($key)
                ->info(\sprintf('Service id of %s.', $what))
                ->defaultNull();
        }
    }

    /** @param array<array-key, mixed> $sapi */
    private function loadSapi(array $sapi, ContainerBuilder $builder): void
    {
        $shared = self::serviceIds($sapi);

        // Each: service id, name, settings, the service ids it sets itself.
        $clients = [];
        if (self::nullableString($sapi, 'base_url') !== null) {
            $clients[] = ['martive_einvoice.sapi.default_client', 'default', $sapi, []];
        }
        foreach (self::array($sapi, 'clients') as $name => $client) {
            $client = \is_array($client) ? $client : [];
            $own = \array_filter(self::serviceIds($client), static fn(string $id): bool => $id !== '');
            $clients[] = ['martive_einvoice.sapi.client.' . $name, (string) $name, $client, $own];
        }

        // Clients that name no service of their own use the shared factory,
        // and so share its token store.
        $sharedUsers = [];
        foreach ($clients as [$id, $name, $client, $own]) {
            $factoryId = SapiClientFactory::class;
            if ($own === []) {
                $sharedUsers[] = $name;
            } else {
                $factoryId = 'martive_einvoice.sapi.client_factory.' . $name;
                $builder->register($factoryId, SapiClientFactory::class)
                    ->addTag(SapiHttpServicesPass::TAG, [...$shared, ...$own, 'clients' => $name]);
            }

            $builder->register($id, SapiClient::class)
                ->setFactory([new Reference($factoryId), 'create'])
                ->setArguments([
                    $client['base_url'] ?? null,
                    new Definition(ClientCredentials::class, [$client['client_id'] ?? null, $client['client_secret'] ?? null]),
                    $client['participant_id'] ?? null,
                    new Definition(SapiOptions::class, [
                        $client['token_endpoint'] ?? null,
                        $client['scope'] ?? null,
                        $client['extra_headers'] ?? null,
                        $client['token_refresh_margin_seconds'] ?? null,
                        $client['max_document_bytes'] ?? null,
                        $client['max_response_bytes'] ?? null,
                        $client['allow_insecure_http'] ?? null,
                    ]),
                ]);
            if ($id === 'martive_einvoice.sapi.default_client') {
                $builder->setAlias(SapiClient::class, $id);
            } else {
                $builder->registerAliasForArgument($id, SapiClient::class, $name . 'SapiClient');
            }
        }

        $builder->register(SapiClientFactory::class, SapiClientFactory::class)
            ->addTag(SapiHttpServicesPass::TAG, [...$shared, 'clients' => \implode(', ', $sharedUsers)]);
    }

    /**
     * @param array<array-key, mixed> $client
     *
     * @return array<string, string> every service key, unset ones as ""
     */
    private static function serviceIds(array $client): array
    {
        $ids = [];
        foreach (self::SAPI_SERVICE_KEYS as $key) {
            $ids[$key] = self::nullableString($client, $key) ?? '';
        }

        return $ids;
    }

    private static function sapiClientNodes(NodeBuilder $children, bool $default): void
    {
        $children->scalarNode('base_url')
            ->info('The provider\'s SAPI root including the "/sapi" prefix, e.g. "https://provider.example/sapi".')
            ->cannotBeEmpty()
            ->defaultNull();
        $children->scalarNode('client_id')
            ->info('OAuth client id issued by the provider. Use an env var, e.g. "%env(SAPI_CLIENT_ID)%".')
            ->cannotBeEmpty()
            ->defaultNull();
        $children->scalarNode('client_secret')
            ->info('OAuth client secret. Never write it here in plain text: use a Symfony secret or env var, e.g. "%env(SAPI_CLIENT_SECRET)%".')
            ->cannotBeEmpty()
            ->defaultNull();
        $children->scalarNode('participant_id')
            ->info('The company the client acts for: "0245:<DIČ>" or a bare 10-digit DIČ.')
            ->cannotBeEmpty()
            ->defaultNull();

        $services = [
            'http_client' => ['a PSR-18 client', 'Psr\\Http\\Client\\ClientInterface (symfony/http-client registers it)'],
            'request_factory' => ['a PSR-17 request factory', 'Psr\\Http\\Message\\RequestFactoryInterface, else the PSR-18 client when it is one (Symfony\'s Psr18Client is)'],
            'stream_factory' => ['a PSR-17 stream factory', 'Psr\\Http\\Message\\StreamFactoryInterface, else the PSR-18 client when it is one'],
            'clock' => ['a PSR-20 clock', 'Psr\\Clock\\ClockInterface (symfony/clock registers it), else the system clock'],
            'token_store' => ['a TokenStore, e.g. a Martive\\EInvoiceBundle\\Sapi\\CacheTokenStore', 'in memory, per process'],
        ];
        foreach ($services as $key => [$what, $fallback]) {
            $children->scalarNode($key)
                ->info(\sprintf('Service id of %s. Default: %s.', $what, $default ? $fallback : 'the same key of the "sapi" section'))
                ->defaultNull();
        }

        $children->scalarNode('token_endpoint')
            ->info('Token operation: a path below base_url, or an absolute https URL.')
            ->cannotBeEmpty()
            ->defaultValue(SapiOptions::DEFAULT_TOKEN_ENDPOINT);
        $children->scalarNode('scope')
            ->info('OAuth scope sent with the token request, e.g. "document:send document:receive". Omitted when null.')
            ->defaultNull();
        $children->arrayNode('extra_headers')
            ->info('Static headers a provider needs beyond the spec, such as a tenant header. Sent with every request.')
            ->normalizeKeys(false)
            ->useAttributeAsKey('name')
            ->scalarPrototype();
        $children->integerNode('token_refresh_margin_seconds')
            ->info('Refresh the access token this many seconds before it expires.')
            ->min(0)
            ->defaultValue(60);
        $children->integerNode('max_document_bytes')
            ->info('Largest received document payload accepted, in bytes.')
            ->min(1)
            ->defaultValue(SapiOptions::DEFAULT_MAX_DOCUMENT_BYTES);
        $children->integerNode('max_response_bytes')
            ->info('Largest response body read, in bytes.')
            ->min(1)
            ->defaultValue(SapiOptions::DEFAULT_MAX_RESPONSE_BYTES);
        $children->booleanNode('allow_insecure_http')
            ->info('Allow a plain http:// base URL. Only for a local mock server: credentials would travel unencrypted.')
            ->defaultFalse();
    }

    /** @param array<array-key, mixed> $client */
    private static function givenClientKeys(array $client): int
    {
        $given = 0;
        foreach (self::SAPI_CLIENT_KEYS as $key) {
            if (($client[$key] ?? null) !== null) {
                ++$given;
            }
        }

        return $given;
    }

    // The processed configuration arrives as array<mixed>; these read one
    // value with the type the tree guarantees, and fail loudly otherwise.

    /** @param array<array-key, mixed> $config */
    private static function int(array $config, string $key): int
    {
        $value = $config[$key] ?? null;

        return \is_int($value) ? $value : throw self::unexpected($key, 'an integer', $value);
    }

    /** @param array<array-key, mixed> $config */
    private static function bool(array $config, string $key): bool
    {
        $value = $config[$key] ?? null;

        return \is_bool($value) ? $value : throw self::unexpected($key, 'a boolean', $value);
    }

    /** @param array<array-key, mixed> $config */
    private static function string(array $config, string $key): string
    {
        $value = $config[$key] ?? null;

        return \is_string($value) ? $value : throw self::unexpected($key, 'a string', $value);
    }

    /** @param array<array-key, mixed> $config */
    private static function nullableString(array $config, string $key): ?string
    {
        $value = $config[$key] ?? null;

        return $value === null || \is_string($value) ? $value : throw self::unexpected($key, 'a string or null', $value);
    }

    /**
     * @param array<array-key, mixed> $config
     *
     * @return array<array-key, mixed>
     */
    private static function array(array $config, string $key): array
    {
        $value = $config[$key] ?? [];

        return \is_array($value) ? $value : throw self::unexpected($key, 'an array', $value);
    }

    private static function unexpected(string $key, string $expected, mixed $value): \LogicException
    {
        return new \LogicException(\sprintf('The processed option "%s" should be %s, got %s.', $key, $expected, \get_debug_type($value)));
    }

    /**
     * The root node of a bundle configuration is always an array node, but
     * Symfony 6.4 types rootNode() as the base NodeDefinition and 7.x narrows
     * it in a doc comment only. Narrowing it here keeps the code identical,
     * and statically checked, on every supported version.
     */
    private static function arrayNode(NodeDefinition $node): ArrayNodeDefinition
    {
        if (!$node instanceof ArrayNodeDefinition) {
            throw new \LogicException(\sprintf('Expected the configuration root to be an array node, got %s.', $node::class));
        }

        return $node;
    }
}
