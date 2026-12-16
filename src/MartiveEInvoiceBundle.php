<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle;

use Martive\EInvoice\Country\CountryProfile;
use Martive\EInvoice\Country\CountryProfiles;
use Martive\EInvoice\Country\Sk\Sapi\ClientCredentials;
use Martive\EInvoice\Country\Sk\Sapi\SapiClient;
use Martive\EInvoice\Country\Sk\Sapi\SapiOptions;
use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Reader\Pdf\EmbeddedXmlExtractor;
use Martive\EInvoice\Validation\Extra\SanityRules;
use Martive\EInvoice\Validation\RuleSet;
use Martive\EInvoice\Validation\Validator;
use Martive\EInvoice\Writer\InvoiceWriter;
use Martive\EInvoice\Xml\SafeXml;
use Martive\EInvoiceBundle\Command\InspectCommand;
use Martive\EInvoiceBundle\DependencyInjection\SapiHttpServicesPass;
use Martive\EInvoiceBundle\Sapi\SapiClientFactory;
use Martive\EInvoiceBundle\Validation\ValidatorFactory;
use Martive\EInvoiceBundle\Validator\Constraints\EInvoiceValidator;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Registers the library's services: InvoiceReader, Validator (with
 * CountryProfiles), InvoiceWriter, SapiClientFactory and, when configured,
 * SAPI-SK clients; the EInvoice validation constraint when symfony/validator
 * is installed; and the einvoice:inspect console command.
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

    protected string $extensionAlias = 'martive_einvoice';

    public function build(ContainerBuilder $container): void
    {
        // After the other "before optimization" passes, so that every bundle
        // and the application have registered their HTTP services.
        $container->addCompilerPass(new SapiHttpServicesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, -10);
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

        $services->set(InvoiceWriter::class)
            ->args([self::bool(self::array($config, 'writer'), 'pretty_print')]);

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
            ->args([new Reference(InvoiceReader::class), new Reference(Validator::class)])
            ->tag('console.command');

        if (\class_exists(ConstraintValidator::class)) {
            $services->set(EInvoiceValidator::class)
                ->args([
                    new Reference(InvoiceReader::class),
                    new Reference(Validator::class),
                    \max($maxBytes, $maxContainerBytes),
                ])
                ->tag('validator.constraint_validator');
        }

        $this->loadSapi(self::array($config, 'sapi'), $builder);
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
