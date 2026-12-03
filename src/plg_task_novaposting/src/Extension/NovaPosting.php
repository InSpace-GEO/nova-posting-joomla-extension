<?php

namespace InSpace\Plugin\Task\NovaPosting\Extension;

\defined('_JEXEC') or die;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Event\SubscriberInterface;

/**
 * Scheduled Tasks routine that will pull approved deliveries from NOVA.
 * In this version the routine only logs, to prove the plugin is installed,
 * enabled and runnable after install and update.
 */
final class NovaPosting extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'novaposting.pull' => [
            'langConstPrefix' => 'PLG_TASK_NOVAPOSTING_PULL',
            'method'          => 'pull',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    private function pull(ExecuteTaskEvent $event): int
    {
        $this->logTask('NOVA Posting pull: nothing to do in this build.');

        return Status::OK;
    }
}
