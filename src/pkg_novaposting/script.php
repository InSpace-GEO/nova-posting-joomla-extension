<?php

/**
 * Package install script: refuses Joomla below 5.0 (the message is plain English
 * because the package language is not loaded yet at preflight) and enables the task
 * plugin on first install only (an update never changes an admin's choice).
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Application\AdministratorApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;

return new class () implements ServiceProviderInterface {
    public function register(Container $container)
    {
        $container->set(
            InstallerScriptInterface::class,
            new class ($container->get(AdministratorApplication::class)) implements InstallerScriptInterface {
                // Joomla 5.0 itself refuses to run below PHP 8.1.0, so this
                // also sets our PHP floor; no separate PHP check is needed.
                const MINIMUM_JOOMLA = '5.0.0';

                private $app;

                public function __construct(AdministratorApplication $app)
                {
                    $this->app = $app;
                }

                public function preflight(string $type, InstallerAdapter $adapter): bool
                {
                    if ($type === 'uninstall') {
                        return true;
                    }

                    if (version_compare(JVERSION, self::MINIMUM_JOOMLA, '<')) {
                        $this->app->enqueueMessage(
                            sprintf('NOVA Posting needs Joomla %s or newer. This site runs Joomla %s. Please upgrade Joomla first.', self::MINIMUM_JOOMLA, JVERSION),
                            'error'
                        );

                        return false;
                    }

                    return true;
                }

                public function install(InstallerAdapter $adapter): bool
                {
                    return true;
                }

                public function update(InstallerAdapter $adapter): bool
                {
                    return true;
                }

                public function uninstall(InstallerAdapter $adapter): bool
                {
                    return true;
                }

                public function postflight(string $type, InstallerAdapter $adapter): bool
                {
                    if ($type === 'uninstall') {
                        return true;
                    }

                    $this->ensureBackstopTask();

                    if ($type !== 'install' && $type !== 'discover_install') {
                        return true;
                    }

                    $db    = Factory::getContainer()->get(DatabaseInterface::class);
                    $query = $db->createQuery()
                        ->update($db->quoteName('#__extensions'))
                        ->set($db->quoteName('enabled') . ' = 1')
                        ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                        ->where($db->quoteName('folder') . ' = ' . $db->quote('task'))
                        ->where($db->quoteName('element') . ' = ' . $db->quote('novaposting'));
                    $db->setQuery($query)->execute();

                    return true;
                }

                /**
                 * The backstop needs a Scheduled Task; installing a task plugin does not create one.
                 * Created once, every minute. An existing task (even disabled) is the admin's choice
                 * and is left alone. A failure here never fails the installation: the status page
                 * warns when the task is missing.
                 */
                private function ensureBackstopTask()
                {
                    try {
                        $db    = Factory::getContainer()->get(DatabaseInterface::class);
                        $query = $db->createQuery()
                            ->select('COUNT(*)')
                            ->from($db->quoteName('#__scheduler_tasks'))
                            ->where($db->quoteName('type') . ' = ' . $db->quote('novaposting.pull'));

                        if ((int) $db->setQuery($query)->loadResult() > 0) {
                            return;
                        }

                        $model = $this->app->bootComponent('com_scheduler')->getMVCFactory()
                            ->createModel('Task', 'Administrator', array('ignore_request' => true));
                        $saved = $model->save(array(
                            'id'              => 0,
                            'title'           => 'NOVA Posting - deliveries',
                            'type'            => 'novaposting.pull',
                            'state'           => 1,
                            'execution_rules' => array('rule-type' => 'interval-minutes', 'interval-minutes' => '1', 'exec-day' => '1', 'exec-time' => '00:00'),
                            'params'          => array('individual_log' => false, 'log_file' => '', 'notifications' => array(
                                'success_mail' => '0', 'failure_mail' => '0', 'fatal_failure_mail' => '0', 'orphan_mail' => '0',
                            )),
                            'note'            => 'Resumes pending NOVA deliveries. Contacts NOVA only while work is pending.',
                        ));

                        if (!$saved) {
                            $this->app->enqueueMessage('NOVA Posting: create the Scheduled Task "NOVA Posting - deliveries" by hand (every minute).', 'warning');
                        }
                    } catch (\Throwable $e) {
                        $this->app->enqueueMessage('NOVA Posting: create the Scheduled Task "NOVA Posting - deliveries" by hand (every minute).', 'warning');
                    }
                }
            }
        );
    }
};
