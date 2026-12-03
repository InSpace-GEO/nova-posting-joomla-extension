<?php

\defined('_JEXEC') or die;

use InSpace\Plugin\Task\NovaPosting\Extension\NovaPosting;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $config = (array) PluginHelper::getPlugin('task', 'novaposting');

                // Joomla 5.0: the constructor requires the dispatcher first.
                // Joomla 5.4+ and 6: passing it is deprecated (removed in 7.0); config only.
                // Detect the signature instead of comparing version numbers.
                $first = (new \ReflectionMethod(CMSPlugin::class, '__construct'))->getParameters()[0]->getType();
                $plugin = $first instanceof \ReflectionNamedType && $first->getName() === DispatcherInterface::class
                    ? new NovaPosting($container->get(DispatcherInterface::class), $config)
                    : new NovaPosting($config);

                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
