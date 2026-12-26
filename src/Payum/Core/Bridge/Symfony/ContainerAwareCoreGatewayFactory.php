<?php

namespace Payum\Core\Bridge\Symfony;

use Payum\Core\Bridge\Spl\ArrayObject;
use Payum\Core\CoreGatewayFactory;
use Payum\Core\Registry\DynamicRegistry;
use Symfony\Component\DependencyInjection\ContainerInterface;
use function trigger_deprecation;

trigger_deprecation('payum/core', '2.0.0', 'The %s class is deprecated and will be removed in 3.0. Use Payum\Bundle\PayumBundle\ContainerAwareCoreGatewayFactory from payum/payum-bundle instead.', ContainerAwareCoreGatewayFactory::class);

/**
 * @deprecated since 2.0.0, will be removed in 3.0. Use Payum\Bundle\PayumBundle\ContainerAwareCoreGatewayFactory from payum/payum-bundle instead.
 */
class ContainerAwareCoreGatewayFactory extends CoreGatewayFactory
{
    protected ?ContainerInterface $container = null;

    public function setContainer(?ContainerInterface $container = null): void
    {
        $this->container = $container;
    }

    protected function buildClosures(ArrayObject $config): void
    {
        $storedOptions = $config[DynamicRegistry::STORED_OPTIONS] ?? [];

        foreach ($config as $name => $value) {
            if (! $value || ! is_string($value)) {
                continue;
            }

            if (in_array($name, $storedOptions, true)) {
                continue;
            }

            $match = [];
            if (preg_match('/^%(.*?)%$/', $value, $match)) {
                $config[$name] = $value = $this->container->getParameter($match[1]);
            }

            if ('@' === $value[0] && $this->container->has(substr($value, 1))) {
                $config[$name] = $value = $this->container->get(substr($value, 1));
            }
        }

        parent::buildClosures($config);
    }
}
