<?php

declare(strict_types=1);

namespace Martive\EInvoiceBundle;

use Martive\EInvoice\Reader\InvoiceReader;
use Martive\EInvoice\Xml\SafeXml;
use Martive\EInvoiceBundle\Command\InspectCommand;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Registers the e-invoice reader as an autowirable service, plus the
 * einvoice:inspect console command.
 *
 *     martive_einvoice:
 *         max_bytes: 20971520   # largest document the reader accepts
 */
final class MartiveEInvoiceBundle extends AbstractBundle
{
    protected string $extensionAlias = 'martive_einvoice';

    public function configure(DefinitionConfigurator $definition): void
    {
        self::arrayNode($definition->rootNode())->children()
            ->integerNode('max_bytes')
                ->info('Largest document, in bytes, the reader accepts. Larger input is refused before parsing.')
                ->min(1)
                ->defaultValue(SafeXml::DEFAULT_MAX_BYTES);
    }

    /** @param array<array-key, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $services = $container->services();

        // Private, with the class name as id: that id is what autowiring
        // resolves an InvoiceReader type hint to.
        $services->set(InvoiceReader::class)
            ->args([$config['max_bytes']]);

        $services->set(InspectCommand::class)
            ->args([new Reference(InvoiceReader::class)])
            ->tag('console.command');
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
