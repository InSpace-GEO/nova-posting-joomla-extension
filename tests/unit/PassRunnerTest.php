<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Tests;

use InSpace\Component\NovaPosting\Administrator\Core\Api\HttpResponse;
use InSpace\Component\NovaPosting\Administrator\Core\Api\PostingApi;
use InSpace\Component\NovaPosting\Administrator\Core\Api\TransportException;
use InSpace\Component\NovaPosting\Administrator\Core\Contract\SchemaValidator;
use InSpace\Component\NovaPosting\Administrator\Core\Delivery\SnapshotReader;
use InSpace\Component\NovaPosting\Administrator\Core\Event\EventBuilder;
use InSpace\Component\NovaPosting\Administrator\Core\Publish\WriterRegistry;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\PassRunner;
use InSpace\Component\NovaPosting\Administrator\Core\Runner\Settings;
use InSpace\Component\NovaPosting\Tests\Support\ArraySettings;
use InSpace\Component\NovaPosting\Tests\Support\FakeLock;
use InSpace\Component\NovaPosting\Tests\Support\FakePostingService;
use InSpace\Component\NovaPosting\Tests\Support\FakeWriter;
use InSpace\Component\NovaPosting\Tests\Support\FixedClock;
use InSpace\Component\NovaPosting\Tests\Support\InMemoryStore;
use PHPUnit\Framework\TestCase;

/**
 * Covers the integration acceptance checks of posting-service's Integration Guideline that a
 * connector can prove offline (docs/handbook/integration-guideline.md, "Integration acceptance checks").
 */
final class PassRunnerTest extends TestCase
{
    private const D1 = '34567890-3456-4456-8456-34567890abcd';
    private const D2 = '34567890-3456-4456-8456-34567890abce';
    private const A1 = 'a0000000-0000-4000-8000-000000000001';
    private const A2 = 'a0000000-0000-4000-8000-000000000002';

    private FakePostingService $service;
    private InMemoryStore $store;
    private ArraySettings $settings;
    private FakeLock $lock;
    private FixedClock $clock;
    private FakeWriter $writer;
    private SchemaValidator $validator;

    protected function setUp(): void
    {
        $this->service = new FakePostingService();
        $this->store = new InMemoryStore();
        $this->settings = new ArraySettings([Settings::ENABLED => '1', Settings::SITE_ID => FakePostingService::SITE]);
        $this->lock = new FakeLock();
        $this->clock = new FixedClock();
        $this->writer = new FakeWriter();
        $this->validator = SchemaValidator::fromFile(__DIR__ . '/../../src/com_novaposting/administrator/contract.json');
    }

    private function runner(string $token = 'nova_pk_test'): PassRunner
    {
        $api = new PostingApi($this->service, FakePostingService::BASE, FakePostingService::SITE, $token, '0.1.0');

        return new PassRunner(
            $this->settings, $this->store, $this->lock, $this->clock, $api,
            new SnapshotReader($this->validator), $this->validator, new EventBuilder($this->validator),
            new WriterRegistry(['*' => $this->writer]),
        );
    }

    /** A content.ready wake followed by a pass, as the webhook controller does. */
    private function wakeAndRun(): \InSpace\Component\NovaPosting\Administrator\Core\Runner\PassResult
    {
        PassRunner::signalWake($this->settings);

        return $this->runner()->run('test');
    }

    /** @return list<string> */
    private function kinds(): array
    {
        return array_map(static fn (array $e): string => $e['kind'], $this->service->acceptedEvents());
    }

    public function testDisabledModuleMakesNoRequest(): void
    {
        $this->settings->set(Settings::ENABLED, '0');
        $this->service->addDelivery(self::D1, '10042');

        self::assertSame('disabled', $this->wakeAndRun()->status);
        self::assertSame([], $this->service->requests);
    }

    public function testHappyPathReceiptThenWriteThenPublication(): void
    {
        $this->service->addDelivery(self::D1, '10042');

        $result = $this->wakeAndRun();

        self::assertSame('completed', $result->status);
        self::assertSame(['received_complete', 'publication_succeeded'], $this->kinds());
        self::assertSame(1, $this->writer->applies);
        self::assertSame('done', $this->store->delivery(self::D1)['state']);
        self::assertSame('101', $this->settings->get(Settings::CURSOR));
        [$receipt, $publication] = $this->service->acceptedEvents();
        self::assertNotSame($receipt['event_id'], $publication['event_id']);
        self::assertSame(self::A1, $publication['attempt_id']);
        self::assertSame('"' . hash('sha256', $this->service->deliveries[self::D1]['body']) . '"', $publication['delivery_etag']);
        self::assertSame('10042', $publication['content_item_version_id']);
        self::assertSame('2026-12-03T12:00:05.000Z', $publication['published_at']);
        self::assertSame('fake_post:1', $publication['publication_ref']);
        self::assertSame('provisional', $publication['publication']['url_status']);
        self::assertArrayNotHasKey('reason', $publication);
    }

    public function testNoWriteBeforeReceiptIsAccepted(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->fail('/events', FakePostingService::json(503, ['error' => ['code' => 'unavailable']]));

        $this->wakeAndRun();

        self::assertSame(0, $this->writer->applies);
        self::assertSame([], $this->kinds());
        self::assertNotNull($this->store->delivery(self::D1)['next_try_at']);
    }

    public function testWorkIsStoredBeforeTheCheckpointAndSurvivesAFailedFetch(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->fail('GET /v1/sites/' . FakePostingService::SITE . '/deliveries/' . self::D1, new TransportException('reset'));

        $this->wakeAndRun();
        self::assertSame('101', $this->settings->get(Settings::CURSOR));
        self::assertSame('active', $this->store->delivery(self::D1)['state']);
        self::assertSame(0, $this->writer->applies);

        $this->clock->advance(120);
        $this->wakeAndRun();
        self::assertSame(['received_complete', 'publication_succeeded'], $this->kinds());
    }

    public function testEmptyPageKeepsTheCheckpointAndPagesAreFollowed(): void
    {
        for ($i = 0; $i < PassRunner::PAGE_LIMIT + 3; ++$i) {
            $this->service->addDelivery(sprintf('34567890-3456-4456-8456-%012d', $i), (string) (20000 + $i));
        }

        $this->wakeAndRun();
        self::assertCount(PassRunner::PAGE_LIMIT + 3, $this->store->deliveries);
        self::assertSame('153', $this->settings->get(Settings::CURSOR));

        $this->wakeAndRun();
        self::assertSame('153', $this->settings->get(Settings::CURSOR));
    }

    public function testEtagMismatchHoldsWithoutAnyEvent(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->fail('/deliveries/' . self::D1, new HttpResponse(200, ['etag' => '"' . str_repeat('0', 64) . '"', 'x-nova-attempt-id' => self::A1], $this->service->deliveries[self::D1]['body']));

        $this->wakeAndRun();

        self::assertSame('held', $this->store->delivery(self::D1)['state']);
        self::assertSame('etag_mismatch', $this->store->delivery(self::D1)['reason']);
        self::assertSame([], $this->kinds());
        self::assertSame(0, $this->writer->applies);
    }

    public function testMissingAttemptHeaderStopsUntilAnAttemptIsIssued(): void
    {
        $this->service->addDelivery(self::D1, '10042', [], null);

        $this->wakeAndRun();
        self::assertSame([], $this->kinds());
        self::assertSame('waiting_for_attempt', $this->store->delivery(self::D1)['reason']);

        $this->service->deliveries[self::D1]['attempt'] = self::A1;
        $this->clock->advance(901);
        $this->wakeAndRun();
        self::assertSame(['received_complete', 'publication_succeeded'], $this->kinds());
    }

    public function testLostAcceptanceIsReplayedWithTheSameBytesAndNoSecondWrite(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->wakeAndRun();
        // Reset to just after the write: forget the publication acceptance locally and remotely.
        $published = $this->store->event(self::D1, self::A1, 'publication_succeeded');
        $sentBody = $published['body'];
        $this->store->updateEvent($published['event_id'], ['accepted' => 0]);
        $this->store->updateDelivery(self::D1, ['state' => 'active', 'needs_fetch' => 0]);
        $this->service->fail('/events', new TransportException('response lost'));

        $this->wakeAndRun();
        self::assertSame(0, $this->store->event(self::D1, self::A1, 'publication_succeeded')['accepted']);

        $this->clock->advance(3600);
        $this->wakeAndRun();
        $last = array_values(array_filter($this->service->requests, static fn (array $r): bool => $r['method'] === 'POST'));
        self::assertSame($sentBody, end($last)['body']);
        self::assertSame(1, $this->writer->applies);
        self::assertSame('done', $this->store->delivery(self::D1)['state']);
    }

    public function testRepeatedDiscoveryOfTheSameAttemptDoesNotWriteAgain(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->wakeAndRun();
        $this->service->announce(self::D1);

        $this->wakeAndRun();

        self::assertSame(1, $this->writer->applies);
        self::assertCount(2, $this->service->acceptedEvents());
        self::assertSame('done', $this->store->delivery(self::D1)['state']);
    }

    public function testNewAttemptAdoptsAnEarlierCommittedWriteInsteadOfWritingTwice(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->writer->crashAfterWrite = new \RuntimeException('timeout after commit');
        $this->wakeAndRun();
        self::assertSame('started', $this->store->attempt(self::D1, self::A1)['op_state']);

        $this->service->announce(self::D1, self::A2);
        $this->clock->advance(3600);
        $this->wakeAndRun();

        self::assertSame(1, $this->writer->applies);
        $kinds = array_map(static fn (array $e): string => $e['kind'] . ':' . $e['attempt_id'], $this->service->acceptedEvents());
        self::assertSame(['received_complete:' . self::A1, 'received_complete:' . self::A2, 'publication_succeeded:' . self::A2], $kinds);
    }

    public function testUncertainWriteThatDidNotLandIsWrittenAgainAfterReconcile(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->writer->crashBeforeWrite = new \RuntimeException('connection lost');
        $this->wakeAndRun();
        self::assertSame('started', $this->store->attempt(self::D1, self::A1)['op_state']);

        $this->clock->advance(3600);
        $this->wakeAndRun();

        self::assertSame(1, $this->writer->applies);
        self::assertSame(['received_complete', 'publication_succeeded'], $this->kinds());
    }

    public function testUnresolvableWriteIsHeldForAPerson(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->writer->crashAfterWrite = new \RuntimeException('timeout');
        $this->wakeAndRun();
        $this->writer->reconcileUnknown = true;

        $this->clock->advance(3600);
        $this->wakeAndRun();

        self::assertSame('held', $this->store->delivery(self::D1)['state']);
        self::assertSame('uncertain_write', $this->store->delivery(self::D1)['reason']);
        self::assertSame(['received_complete'], $this->kinds());
    }

    public function testConflictOnAnEventHoldsInsteadOfMintingANewEventId(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->fail('/events', FakePostingService::json(409, ['error' => ['code' => 'conflict']]));

        $this->wakeAndRun();
        $eventId = $this->store->event(self::D1, self::A1, 'received_complete')['event_id'];
        self::assertSame('held', $this->store->delivery(self::D1)['state']);

        $this->service->announce(self::D1);
        $this->wakeAndRun();
        self::assertSame($eventId, $this->service->acceptedEvents()[0]['event_id']);
    }

    public function testSupersededAndMissingDeliveriesEndWithoutEvents(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->addDelivery(self::D2, '10043');
        $this->service->deliveries[self::D1]['status'] = 410;
        $this->service->deliveries[self::D1]['error'] = 'superseded';
        $this->service->deliveries[self::D2]['status'] = 404;
        $this->service->deliveries[self::D2]['error'] = 'not_found';

        $this->wakeAndRun();

        self::assertSame('superseded', $this->store->delivery(self::D1)['reason']);
        self::assertSame('not_found', $this->store->delivery(self::D2)['reason']);
        self::assertSame([], $this->kinds());
    }

    public function testPurgedPayloadIsHeld(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->deliveries[self::D1]['status'] = 410;
        $this->service->deliveries[self::D1]['error'] = 'payload_purged';

        $this->wakeAndRun();

        self::assertSame('payload_purged', $this->store->delivery(self::D1)['reason']);
    }

    public function testRefusedCredentialStopsThePass(): void
    {
        $this->service->addDelivery(self::D1, '10042');

        PassRunner::signalWake($this->settings);
        $result = $this->runner('nova_pk_wrong')->run('test');

        self::assertSame('stopped', $result->status);
        self::assertNotNull($this->settings->get(Settings::AUTH_FAILED_AT));
        self::assertCount(1, $this->service->requests);
    }

    public function testRateLimitPausesTheSite(): void
    {
        $this->service->fail('/deliveries?', FakePostingService::json(429, ['error' => ['code' => 'rate_limited']], ['retry-after' => '120']));

        self::assertSame('stopped', $this->wakeAndRun()->status);
        self::assertSame('2026-12-03 12:02:00', $this->settings->get(Settings::PAUSED_UNTIL));
        self::assertSame('paused', $this->wakeAndRun()->status);

        $this->clock->advance(121);
        self::assertSame('completed', $this->wakeAndRun()->status);
    }

    public function testInvalidSnapshotWithTrustedIdentityIsReportedAsPullFailed(): void
    {
        $this->service->addDelivery(self::D1, '10042', ['unexpected_field' => 'x']);

        $this->wakeAndRun();

        self::assertSame(['pull_failed'], $this->kinds());
        self::assertStringStartsWith('invalid_delivery: $: unexpected property unexpected_field', $this->service->acceptedEvents()[0]['reason']);
        self::assertSame(0, $this->writer->applies);
        self::assertSame('done', $this->store->delivery(self::D1)['state']);
    }

    public function testSnapshotIdentityThatDisagreesWithDiscoveryIsHeldUnreported(): void
    {
        $this->service->addDelivery(self::D1, '10042', ['content_item_version_id' => '99999']);
        $this->service->deliveries[self::D1]['cvid'] = '10042';

        $this->wakeAndRun();

        self::assertSame('identity_mismatch', $this->store->delivery(self::D1)['reason']);
        self::assertSame([], $this->kinds());
    }

    public function testConfirmedNativeFailureIsReportedAfterTheReceipt(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->writer->planFailure = 'category_not_found: yoga-bolsters';

        $this->wakeAndRun();

        self::assertSame(['received_complete', 'publication_failed'], $this->kinds());
        self::assertSame('category_not_found: yoga-bolsters', $this->service->acceptedEvents()[1]['reason']);
        self::assertSame(0, $this->writer->applies);
    }

    public function testBusyLockSkipsThePass(): void
    {
        $this->lock->heldElsewhere = true;
        $this->service->addDelivery(self::D1, '10042');

        self::assertSame('busy', $this->wakeAndRun()->status);
        self::assertSame([], $this->service->requests);
    }

    public function testADayOfFailuresHoldsTheDelivery(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        for ($i = 0; $i < 100; ++$i) {
            $this->service->fail('/deliveries/' . self::D1, FakePostingService::json(503, ['error' => ['code' => 'unavailable']]));
        }

        $this->wakeAndRun();
        for ($i = 0; $i < 100 && $this->store->delivery(self::D1)['state'] === 'active'; ++$i) {
            $this->clock->advance(1900);
            $this->wakeAndRun();
        }

        self::assertSame('held', $this->store->delivery(self::D1)['state']);
        self::assertStringStartsWith('retry_budget_exhausted', $this->store->delivery(self::D1)['reason']);
    }

    public function testWithoutAWakeThePassOnlyResumesDueWorkAndNeverListsTheFeed(): void
    {
        $this->service->addDelivery(self::D1, '10042');

        $this->runner()->run('backstop');

        self::assertSame([], $this->service->requests);
        self::assertSame([], $this->store->deliveries);
    }

    public function testAWakeIsConsumedOnlyWhenDiscoveryReachedTheEndOfTheFeed(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $this->service->fail('/deliveries?', FakePostingService::json(503, ['error' => ['code' => 'unavailable']]));

        $this->wakeAndRun();
        self::assertTrue(PassRunner::wakePending($this->settings));

        $this->runner()->run('backstop');
        self::assertFalse(PassRunner::wakePending($this->settings));
        self::assertSame(['received_complete', 'publication_succeeded'], $this->kinds());
    }

    public function testAWakeDuringAPassStaysPending(): void
    {
        $this->service->addDelivery(self::D1, '10042');
        $settings = $this->settings;
        $runner = new PassRunner(
            $this->settings, $this->store, $this->lock, $this->clock,
            new PostingApi(new class ($this->service, $settings) implements \InSpace\Component\NovaPosting\Administrator\Core\Api\HttpTransport {
                public function __construct(private FakePostingService $inner, private ArraySettings $settings)
                {
                }

                public function send(string $method, string $url, array $headers, ?string $body, int $timeoutSeconds): HttpResponse
                {
                    if (str_contains($url, '/deliveries?')) {
                        PassRunner::signalWake($this->settings);   // a webhook lands mid-discovery
                    }

                    return $this->inner->send($method, $url, $headers, $body, $timeoutSeconds);
                }
            }, FakePostingService::BASE, FakePostingService::SITE, 'nova_pk_test', '0.1.0'),
            new SnapshotReader($this->validator), $this->validator, new EventBuilder($this->validator),
            new WriterRegistry(['*' => $this->writer]),
        );
        PassRunner::signalWake($this->settings);

        $runner->run('test');

        self::assertTrue(PassRunner::wakePending($this->settings));
    }
}
