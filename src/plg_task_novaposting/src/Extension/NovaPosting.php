<?php

namespace InSpace\Plugin\Task\NovaPosting\Extension;

\defined('_JEXEC') or die;

use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\SystemClock;
use InSpace\Component\NovaPosting\Administrator\Core\Trigger\WebhookVerifier;
use InSpace\Component\NovaPosting\Administrator\Joomla\RunnerFactory;
use Joomla\CMS\Application\CMSApplication;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\CMS\Workflow\Workflow;
use Joomla\Event\SubscriberInterface;

/**
 * Two entry points into the connector:
 *
 * - the Scheduled Tasks routine "NOVA Posting - deliveries", the backstop: it runs a pass only
 *   while work is pending (an unfinished wake or a due retry), so an idle site makes no request;
 * - posting-service's signed content.ready notification, received through com_ajax at
 *   index.php?option=com_ajax&group=task&plugin=novaposting&format=raw. A valid one records a
 *   durable wake, is answered 202 at once, and then runs a pass after the response is sent.
 */
final class NovaPosting extends CMSPlugin implements SubscriberInterface
{
    use TaskPluginTrait;

    private const MAX_WEBHOOK_BYTES = 65536;

    protected const TASKS_MAP = [
        'novaposting.pull' => [
            'langConstPrefix' => 'PLG_TASK_NOVAPOSTING_PULL',
            'method'          => 'backstop',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
            'onAjaxNovaposting'    => 'receiveWebhook',
        ];
    }

    private function backstop(ExecuteTaskEvent $event): int
    {
        if (!RunnerFactory::backstop()->isDue((new SystemClock())->now())) {
            return Status::OK;
        }

        if (!$this->getApplication() instanceof CMSApplication && self::workflowNeedsWebApplication()) {
            // Joomla 5's article model cannot save from the command line (its Workflow class only
            // accepts a web application; fixed in 6.0). Leave the work pending for a web-run pass.
            $this->logTask('NOVA Posting: not run from the command line on this Joomla version; run Scheduled Tasks through the lazy scheduler or web cron.', 'warning');

            return Status::OK;
        }

        $result = RunnerFactory::runPass('scheduler', 25);
        $this->logTask('NOVA Posting pass: ' . json_encode($result->toArray(), JSON_UNESCAPED_SLASHES));

        return Status::OK;
    }

    /** Joomla 5: Workflow::__construct() takes ?CMSApplication, which the console application is not. */
    private static function workflowNeedsWebApplication(): bool
    {
        $type = (new \ReflectionMethod(Workflow::class, '__construct'))->getParameters()[1]->getType();

        return $type instanceof \ReflectionNamedType && $type->getName() === CMSApplication::class;
    }

    public function receiveWebhook(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            $this->reply(405, '{"status":"method_not_allowed"}');
        }

        $settings = RunnerFactory::settings();

        if ($settings->get(Settings::ENABLED) !== '1') {
            $this->reply(503, '{"status":"disabled"}');
        }

        $body = (string) file_get_contents('php://input', false, null, 0, self::MAX_WEBHOOK_BYTES + 1);

        if (\strlen($body) > self::MAX_WEBHOOK_BYTES) {
            $this->reply(413, '{"status":"too_large"}');
        }

        $verifier = new WebhookVerifier((string) $settings->get(Settings::WEBHOOK_SECRET), (string) $settings->get(Settings::SITE_ID));
        $problem = $verifier->verify(
            $_SERVER['HTTP_X_NOVA_TIMESTAMP'] ?? null,
            $_SERVER['HTTP_X_NOVA_SIGNATURE'] ?? null,
            $body,
            (new SystemClock())->now()->getTimestamp()
        );

        if ($problem !== null) {
            RunnerFactory::log('webhook rejected ' . $problem, Log::WARNING);
            $this->reply(401, '{"status":"rejected"}');
        }

        // Only the durable wake is acknowledged; if the pass below is lost, the backstop resumes it.
        PassRunner::signalWake($settings);
        $this->acknowledgeAndDetach('{"accepted":true,"wake_accepted":true}');
        @set_time_limit(90);

        try {
            RunnerFactory::runPass('webhook', 40);
        } finally {
            exit;
        }
    }

    /** Sends the whole response and closes the connection, so the caller is not kept waiting for the pass. */
    private function acknowledgeAndDetach(string $json): void
    {
        ignore_user_abort(true);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code(202);
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        header('Connection: close');
        header('Content-Length: ' . \strlen($json));
        echo $json;
        flush();

        if (\function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    private function reply(int $status, string $json): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code($status);
        header('Content-Type: application/json');
        header('Cache-Control: private, no-store');
        echo $json;
        exit;
    }
}
