<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Integration;

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Resources\AssignmentResource;
use Assinafy\SDK\Resources\DocumentResource;
use Assinafy\SDK\Resources\OAuthResource;
use Assinafy\SDK\Resources\UserResource;
use Assinafy\SDK\Resources\WebhookResource;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end integration tests against the Assinafy sandbox API.
 *
 * Enabled when ASSINAFY_INTEGRATION=1 in the environment. Requires:
 *   ASSINAFY_API_KEY    – API key for the target environment
 *   ASSINAFY_ACCOUNT_ID – workspace account id
 *   ASSINAFY_BASE_URL   – optional, defaults to Configuration::SANDBOX_BASE_URL
 *   ASSINAFY_AUTH_MODE  – api_key (default) or oauth for document-flow tests
 *   ASSINAFY_OAUTH_ACCESS_TOKEN – consented OAuth Bearer token when AUTH_MODE=oauth
 *   ASSINAFY_NOTIFICATION_TESTS – set to 1 to enable notification flows
 *   ASSINAFY_TEST_EMAIL / ASSINAFY_TEST_EMAIL_ALT – controlled notification recipients
 *   ASSINAFY_STATEFUL_TESTS – set to 1 to modify and restore shared account settings
 *   ASSINAFY_REQUIRE_PLAN_FEATURES – set to 1 to reject feature-gate 403 responses
 *
 * The OAuth tests need no registered application: they read public discovery documents
 * and assert that an unknown client is refused. OAuth is deployed to production and
 * sandbox (issuer https://auth-sandbox.assinafy.com.br), so they run in both.
 *
 * These tests perform real network calls and may incur sandbox credit costs. They
 * refuse to target production unless ASSINAFY_ALLOW_PRODUCTION=1 is also set.
 */
final class LiveApiTest extends TestCase
{
    private AssinafyClient $client;
    /** Issuer of the configured environment's authorization server */
    private string $oauthIssuer;
    /** @var array<int, string> document ids we created and need to clean up */
    private array $createdDocuments = [];
    /** @var list<string> envelope IDs created by this test */
    private array $createdEnvelopes = [];
    /** @var array<int, string> signer ids we created and need to clean up */
    private array $createdSigners = [];
    /** @var array<int, string> template ids we created and need to clean up */
    private array $createdTemplates = [];
    /** @var array<int, string> temporary fixture paths we created */
    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        if (getenv('ASSINAFY_INTEGRATION') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_INTEGRATION=1 to run live API tests');
        }

        $apiKey = (string) getenv('ASSINAFY_API_KEY');
        $accountId = (string) getenv('ASSINAFY_ACCOUNT_ID');

        $baseUrl = (string) getenv('ASSINAFY_BASE_URL');
        if ($baseUrl === '') {
            $baseUrl = Configuration::SANDBOX_BASE_URL;
        }

        $host = parse_url($baseUrl, PHP_URL_HOST);
        $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));
        if ($scheme !== 'https') {
            self::fail('Refusing live API tests over anything except HTTPS.');
        }
        if ($host !== 'sandbox.assinafy.com.br' && getenv('ASSINAFY_ALLOW_PRODUCTION') !== '1') {
            self::fail(
                'Refusing to run mutating integration tests outside sandbox.assinafy.com.br. '
                . 'Set ASSINAFY_ALLOW_PRODUCTION=1 only for an intentional production run.'
            );
        }

        if (str_starts_with($this->name(), 'testOAuth')) {
            $this->client = AssinafyClient::forAuth($baseUrl);
        } else {
            $authMode = (string) (getenv('ASSINAFY_AUTH_MODE') ?: 'api_key');
            if ($authMode === 'oauth') {
                $accessToken = (string) getenv('ASSINAFY_OAUTH_ACCESS_TOKEN');
                if ($accessToken === '' || $accountId === '') {
                    $this->markTestSkipped('Set ASSINAFY_OAUTH_ACCESS_TOKEN and its authorized ASSINAFY_ACCOUNT_ID');
                }
                $this->client = AssinafyClient::forBearer($accessToken, $accountId, $baseUrl);
            } elseif ($authMode === 'api_key') {
                if ($apiKey === '' || $accountId === '') {
                    $this->markTestSkipped('Set ASSINAFY_API_KEY and ASSINAFY_ACCOUNT_ID to run live API tests');
                }
                $this->client = AssinafyClient::create($apiKey, $accountId, $baseUrl);
            } else {
                self::fail('ASSINAFY_AUTH_MODE must be api_key or oauth');
            }
        }
        $this->oauthIssuer = $host === 'sandbox.assinafy.com.br'
            ? 'https://auth-sandbox.assinafy.com.br'
            : OAuthResource::DEFAULT_ISSUER;

        // The shared sandbox enforces a short rolling request limit. Pacing tests
        // avoids turning a correct endpoint assertion into a rate-limit failure.
        sleep(1);
    }

    protected function tearDown(): void
    {
        $cleanupErrors = [];

        foreach ($this->createdEnvelopes as $id) {
            try {
                $this->retryRateLimited(fn () => $this->client->envelopes()->cancel($id));
                $this->retryRateLimited(fn () => $this->client->envelopes()->delete($id));
            } catch (ApiException $e) {
                if ($e->getStatusCode() !== 404) {
                    $cleanupErrors[] = 'envelope cleanup HTTP ' . $e->getStatusCode();
                }
            } catch (\Throwable) {
                $cleanupErrors[] = 'envelope cleanup failed';
            }
        }
        foreach ($this->createdDocuments as $id) {
            try {
                $this->deleteDocumentForCleanup($id);
            } catch (\Throwable $e) {
                $cleanupErrors[] = "document {$id}: {$e->getMessage()}";
            }
        }
        foreach ($this->createdSigners as $id) {
            try {
                $this->retryRateLimited(fn () => $this->client->signers()->delete($id));
            } catch (\Throwable $e) {
                $cleanupErrors[] = "signer {$id}: {$e->getMessage()}";
            }
        }
        foreach ($this->createdTemplates as $id) {
            try {
                $this->retryRateLimited(fn () => $this->client->templates()->delete($id));
            } catch (\Throwable $e) {
                $cleanupErrors[] = "template {$id}: {$e->getMessage()}";
            }
        }
        foreach ($this->temporaryFiles as $path) {
            if (is_file($path) && !unlink($path)) {
                $cleanupErrors[] = "temporary file {$path}";
            }
        }

        $this->createdEnvelopes = [];
        $this->createdDocuments = [];
        $this->createdSigners = [];
        $this->createdTemplates = [];
        $this->temporaryFiles = [];

        if ($cleanupErrors !== []) {
            self::fail('Sandbox cleanup failed: ' . implode('; ', $cleanupErrors));
        }
    }

    private function deleteDocumentForCleanup(string $documentId): void
    {
        $deadline = time() + 45;
        do {
            try {
                $this->client->documents()->delete($documentId);
                return;
            } catch (ApiException $e) {
                if ($e->getStatusCode() === 404) {
                    return;
                }
                if ($e->getStatusCode() === 429) {
                    $this->waitForRateLimit($e);
                    continue;
                }
                if ($e->getStatusCode() === 400 && time() < $deadline) {
                    sleep(2);
                    continue;
                }

                throw $e;
            }
        } while (time() < $deadline);

        throw new \RuntimeException('Document did not become deletable before cleanup timeout');
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function retryRateLimited(callable $operation): mixed
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return $operation();
            } catch (ApiException $e) {
                if ($e->getStatusCode() !== 429 || $attempt === 2) {
                    throw $e;
                }
                $this->waitForRateLimit($e);
            }
        }

        throw new \LogicException('Unreachable rate-limit retry state');
    }

    private function waitForRateLimit(ApiException $exception): void
    {
        $retryAfter = $exception->getRetryAfter() ?? 0;
        if ($retryAfter <= 0 && preg_match('/(?:retry|wait).*?(\d+)\s*seconds?/i', $exception->getMessage(), $match)) {
            $retryAfter = (int) $match[1];
        }

        // The sandbox currently omits Retry-After on some 429 responses while
        // enforcing a roughly ten-second rolling window.
        sleep(max(1, min(15, $retryAfter > 0 ? $retryAfter : 10)));
    }

    /**
     * A unique address in the RFC 2606 reserved `example.com` domain.
     *
     * The API accepts these for signer creation, assignment, and send-token, and no mail
     * is ever delivered, so flows that only assert on the API response need no opt-in and
     * no real inbox. Use {@see self::notificationEmails()} instead only when the test must
     * read the message that was sent.
     */
    private function reservedEmail(string $prefix): string
    {
        return $prefix . '-' . uniqid() . '@example.com';
    }

    /**
     * Real, deliverable addresses for the few flows that must produce a readable message.
     *
     * Opt-in because these send actual mail. Anything that only asserts on the API
     * response should use {@see self::reservedEmail()} and run unconditionally.
     *
     * @return array{0: string, 1: string}
     */
    private function notificationEmails(): array
    {
        if (getenv('ASSINAFY_NOTIFICATION_TESTS') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_NOTIFICATION_TESTS=1 to send sandbox test emails');
        }

        $email = (string) getenv('ASSINAFY_TEST_EMAIL');
        $alternateEmail = (string) getenv('ASSINAFY_TEST_EMAIL_ALT');
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            self::fail('ASSINAFY_TEST_EMAIL must be a valid email address');
        }
        if ($alternateEmail === '') {
            $alternateEmail = $email;
        }
        if (filter_var($alternateEmail, FILTER_VALIDATE_EMAIL) === false) {
            self::fail('ASSINAFY_TEST_EMAIL_ALT must be a valid email address when set');
        }

        return [$email, $alternateEmail];
    }

    /**
     * @return array<string, mixed>
     */
    private function controlledSigner(string $email, string $label): array
    {
        $signer = $this->client->signers()->findByEmail($email);
        if ($signer === null) {
            $signer = $this->client->signers()->create($label . ' ' . uniqid(), $email);
            $signerId = $signer['id'] ?? null;
            if (!is_string($signerId) || trim($signerId) === '') {
                self::fail('Controlled signer creation returned no id');
            }
            $this->createdSigners[] = $signerId;
        }

        $signerId = $signer['id'] ?? null;
        if (!is_string($signerId) || trim($signerId) === '') {
            self::fail('Controlled signer lookup returned no id');
        }

        return $signer;
    }

    public function testStatusesEndpointReturnsKnownCodes(): void
    {
        $statuses = $this->client->documents()->statuses();
        $codes = array_column($statuses, 'code');

        $this->assertContains('uploaded', $codes);
        $this->assertContains('metadata_ready', $codes);
        $this->assertContains('certificated', $codes);
    }

    public function testSignerLifecycle(): void
    {
        $signers = $this->client->signers();

        $created = $signers->create(
            'SDK Test ' . uniqid(),
            'sdk-test+' . uniqid() . '@example.com',
            null,
            '52998224725'
        );

        $this->assertNotEmpty($created['id']);
        $this->createdSigners[] = (string) $created['id'];

        $fetched = $signers->get($created['id']);
        $this->assertSame($created['id'], $fetched['id']);
        $this->assertSame('52998224725', $fetched['government_id'] ?? null);

        $updated = $signers->update($created['id'], [
            'full_name' => 'SDK Updated',
            // The sandbox accepts punctuation and stores CPF/CNPJ digits only.
            'government_id' => '390.533.447-05',
        ]);
        $this->assertSame('SDK Updated', $updated['full_name']);

        $found = $signers->findByEmail((string) $created['email']);
        $this->assertNotNull($found);
        $this->assertSame($created['id'], $found['id']);

        $signers->delete($created['id']);
        $this->createdSigners = array_values(array_filter(
            $this->createdSigners,
            static fn (string $id): bool => $id !== $created['id']
        ));
    }

    public function testDocumentUploadGetActivitiesAndDelete(): void
    {
        $pdf = $this->makePdfFixture();

        $doc = $this->client->documents()->upload($pdf);
        $this->createdDocuments[] = $doc['id'];

        $this->assertNotEmpty($doc['id']);
        $this->assertContains($doc['status'], ['uploaded', 'uploading', 'metadata_processing', 'metadata_ready']);

        $ready = $this->client->documents()->waitUntilReady($doc['id'], 60, 2);
        $this->assertContains($ready['status'], DocumentResource::READY_STATUSES);

        $activities = $this->client->documents()->activities($doc['id']);
        $this->assertIsArray($activities);
        $activityPage = $this->client->documents()->activitiesPage($doc['id'], 1, 1, 'id');
        $this->assertSame(1, $activityPage['pagination']['per_page']);
        $this->assertCount(1, $activityPage['data']);
        $this->assertSame($activityPage['data'], $this->client->documents()->activities($doc['id'], 1, 1, 'id'));
        $this->assertSame([], $this->client->documents()->activitiesPage($doc['id'], 9999)['data']);

        $publicInfo = $this->client->documents()->publicInfo($doc['id']);
        $this->assertSame($doc['id'], $publicInfo['id']);

        $original = $this->client->documents()->download($doc['id'], DocumentResource::ARTIFACT_ORIGINAL);
        $this->assertNotEmpty($original);
        $this->assertStringStartsWith('%PDF', $original);

        $this->client->documents()->delete($doc['id']);
        $this->createdDocuments = array_values(array_filter($this->createdDocuments, fn ($id) => $id !== $doc['id']));
    }

    public function testListDocumentsUsesHyphenPerPage(): void
    {
        $page = $this->client->documents()->list(1, 1);
        $this->assertArrayHasKey('data', $page);
        $this->assertLessThanOrEqual(1, count($page['data']));
        if (isset($page['pagination'])) {
            $this->assertSame(1, $page['pagination']['per_page']);
        }
    }

    public function testContractListWhenDeployedToSandbox(): void
    {
        try {
            $page = $this->client->contracts()->list(1, 1, [
                'sort' => '-updated_at',
                'expand' => 'document',
            ]);
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404) {
                $this->markTestSkipped('Documented contract routes are not deployed to sandbox');
            }
            throw $e;
        }

        $this->assertIsArray($page['data'] ?? null);
        if (isset($page['pagination'])) {
            $this->assertSame(1, $page['pagination']['per_page']);
        }
    }

    public function testContractLifecycleWhenAvailable(): void
    {
        $document = $this->retryRateLimited(
            fn () => $this->client->documents()->upload($this->makePdfFixture())
        );
        $documentId = (string) $document['id'];
        $this->createdDocuments[] = $documentId;
        $this->client->documents()->waitUntilReady($documentId, 60, 2);

        $today = new \DateTimeImmutable('today');
        $externalId = 'sdk-' . bin2hex(random_bytes(6));
        try {
            $contract = $this->retryRateLimited(fn () => $this->client->contracts()->update(
                $documentId,
                [
                    'status' => 'active',
                    'counterparty_name' => 'Example Company',
                    'start_date' => $today->format('Y-m-d'),
                    'end_date' => $today->modify('+1 year')->format('Y-m-d'),
                    'renewal_term_months' => 12,
                    'external_references' => [['system' => 'sdk', 'id' => $externalId]],
                ]
            ));
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404) {
                $this->markTestSkipped('Documented contract routes are not deployed to this environment');
            }
            if (
                $e->getStatusCode() === 403
                && getenv('ASSINAFY_REQUIRE_PLAN_FEATURES') !== '1'
            ) {
                $this->markTestSkipped('The workspace plan does not include contract tracking');
            }
            throw $e;
        }

        $this->assertSame($documentId, $contract['document_id'] ?? null);
        $this->assertSame('active', $contract['status'] ?? null);

        $fetched = $this->retryRateLimited(fn () => $this->client->contracts()->get($documentId));
        $this->assertSame($externalId, $fetched['external_references'][0]['id'] ?? null);

        $listed = $this->retryRateLimited(fn () => $this->client->contracts()->list(1, 10, [
            'external_system' => 'sdk',
            'external_id' => $externalId,
        ]));
        $this->assertContains($documentId, array_column($listed['data'] ?? [], 'document_id'));

        $related = $this->retryRateLimited(fn () => $this->client->contracts()->related($documentId));
        $this->assertSame($documentId, $related['document_id'] ?? null);
        $this->assertSame([], $related['amendments'] ?? null);

        $renewed = $this->retryRateLimited(fn () => $this->client->contracts()->renew($documentId, [
            'term' => $contract['term'],
            'updated_at' => $contract['updated_at'],
        ]));
        $this->assertSame(((int) $contract['term']) + 1, $renewed['term'] ?? null);

        $terminated = $this->retryRateLimited(fn () => $this->client->contracts()->terminate(
            $documentId,
            [
                'reason' => 'SDK integration cleanup',
                'updated_at' => $renewed['updated_at'],
            ]
        ));
        $this->assertSame('terminated', $terminated['status'] ?? null);
    }

    public function testTemplatesList(): void
    {
        $page = $this->client->templates()->list(1, 5);
        $this->assertArrayHasKey('data', $page);
        $this->assertLessThanOrEqual(5, count($page['data']));
        if (isset($page['pagination'])) {
            $this->assertSame(5, $page['pagination']['per_page']);
        }
    }

    /** Full template management lifecycle: create → get → update → page download → delete. */
    public function testTemplateManagementLifecycle(): void
    {
        $templates = $this->client->templates();
        $pdf = $this->makePdfFixture();

        $created = $templates->create($pdf);
        $templateId = (string) ($created['id'] ?? '');
        $this->assertNotSame('', $templateId, 'template create must return an id');

        try {
            $this->assertSame('template', $created['resource'] ?? null);

            // The page render is asynchronous — poll get() until the template is Ready.
            $template = $created;
            for ($i = 0; $i < 30; $i++) {
                $template = $templates->get($templateId);
                if (strtolower((string) ($template['status'] ?? '')) === 'ready') {
                    break;
                }
                sleep(2);
            }
            $this->assertSame(
                'ready',
                strtolower((string) ($template['status'] ?? '')),
                'template never reached Ready'
            );
            $this->assertSame($templateId, $template['id'] ?? null);

            // update editable metadata
            $newName = 'SDK Renamed ' . uniqid();
            $updated = $templates->update($templateId, [
                'document_name' => $newName,
                'message' => 'SDK integration message',
            ]);
            $this->assertSame($newName, $updated['document_name'] ?? null);
            $this->assertSame('SDK integration message', $updated['message'] ?? null);

            // download the first rendered page
            $pages = $template['pages'] ?? [];
            $this->assertNotEmpty($pages, 'Ready template should expose at least one page');
            $pageImage = $templates->downloadPage($templateId, (string) $pages[0]['id']);
            $this->assertNotEmpty($pageImage, 'template page download returned empty body');
        } finally {
            $templates->delete($templateId);
        }

        $this->expectException(ApiException::class);
        $templates->get($templateId);
    }

    public function testWebhookSubscriptionRoundTrip(): void
    {
        $webhooks = $this->client->webhooks();
        $sub = $webhooks->get();

        // A never-configured workspace may still answer with an inactive, empty-URL
        // subscription rather than null, so pin the shape of whatever comes back.
        if ($sub !== null) {
            $this->assertArrayHasKey('url', $sub);
            $this->assertArrayHasKey('events', $sub);
            $this->assertArrayHasKey('is_active', $sub);
        }
    }

    /** Read-only artifact downloads after metadata_ready. */
    public function testDocumentThumbnailAndPageDownload(): void
    {
        $pdf = $this->makePdfFixture();
        $doc = $this->client->documents()->upload($pdf);
        $this->createdDocuments[] = $doc['id'];
        $ready = $this->client->documents()->waitUntilReady($doc['id'], 60, 2);

        $thumb = $this->client->documents()->downloadThumbnail($doc['id']);
        $this->assertNotEmpty($thumb, 'Thumbnail download returned empty body');

        $pages = $ready['pages'] ?? [];
        $this->assertNotEmpty($pages, 'metadata_ready document should expose at least one page');
        $pageId = $pages[0]['id'] ?? null;
        $this->assertIsString($pageId, 'page entry should carry an id');

        $pageImage = $this->client->documents()->downloadPage($doc['id'], $pageId);
        $this->assertNotEmpty($pageImage, 'Page download returned empty body');
    }

    /** verify() on a bogus hash should be reachable and refused with a 4xx. */
    public function testVerifyEndpointRejectsBogusHash(): void
    {
        $bogusHash = str_repeat('0', 40);

        try {
            $result = $this->client->documents()->verify($bogusHash);
            // Some implementations return a payload with is_valid=false instead of an error.
            $this->assertIsArray($result);
            $this->assertArrayHasKey('is_valid', $result);
            $this->assertFalse($result['is_valid']);
        } catch (ApiException $e) {
            $this->assertGreaterThanOrEqual(400, $e->getStatusCode());
            $this->assertLessThan(500, $e->getStatusCode());
        }
    }

    /**
     * `templates()->get` must expose `roles`, which the README's template flow relies on.
     *
     * Creates its own template rather than depending on one already existing in the
     * account, so the assertion runs on every CI execution.
     */
    public function testTemplatesGetExposesRoles(): void
    {
        $templateId = $this->makeReadyTemplate();

        $template = $this->client->templates()->get($templateId);
        $this->assertSame($templateId, $template['id'] ?? null);
        $this->assertArrayHasKey(
            'roles',
            $template,
            'Template detail response must expose `roles` — the SDK readme relies on it'
        );
        $this->assertNotEmpty(
            $template['roles'],
            'A template created through the API is given a default role'
        );
    }

    /** estimateCostFromTemplate is read-only; it needs a ready template and a role mapping. */
    public function testEstimateCostFromTemplate(): void
    {
        $templateId = $this->makeReadyTemplate();
        $template = $this->client->templates()->get($templateId);

        $roleIds = array_column($template['roles'] ?? [], 'id');
        $this->assertNotEmpty($roleIds, 'template must carry at least one role');

        $signerEntries = [];
        foreach ($roleIds as $roleId) {
            $signer = $this->client->signers()->create(
                'SDK estimateCost ' . uniqid(),
                $this->reservedEmail('sdk-estimate')
            );
            $this->createdSigners[] = $signer['id'];
            $signerEntries[] = ['role_id' => $roleId, 'id' => $signer['id']];
        }

        $estimate = $this->client->documents()->estimateCostFromTemplate($templateId, $signerEntries);
        $this->assertIsArray($estimate);
        $this->assertArrayHasKey('total_credits', $estimate);
    }

    /**
     * Envelope lifecycle with reserved recipients, virtual/collect documents, idempotency and cleanup.
     * PlanRestricted 403s skip unless ASSINAFY_REQUIRE_PLAN_FEATURES=1.
     */
    public function testEnvelopeLifecycle(): void
    {
        $name = 'SDK envelope ' . bin2hex(random_bytes(6));
        $readyDocuments = [];
        $signer = $this->controlledSigner($this->reservedEmail('sdk-envelope'), 'SDK envelope');
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            $document = $this->client->documents()->upload($this->makePdfFixture());
            $id = (string) $document['id'];
            $this->createdDocuments[] = $id;
            $ids[] = $id;
            $readyDocuments[] = $this->client->documents()->waitUntilReady($id, 60, 2);
        }
        $fields = array_values(array_filter(
            $this->client->fields()->list(false, true),
            static fn (array $field): bool => $field['type'] === 'signature'
        ));
        $this->assertNotEmpty($fields);
        $placements = [[
            'page_id' => $readyDocuments[1]['pages'][0]['id'],
            'fields' => [[
                'signer_id' => $signer['id'], 'field_id' => $fields[0]['id'],
                'display_settings' => ['left' => 10, 'top' => 10, 'width' => 240, 'height' => 60],
            ]],
        ]];
        $resource = $this->client->envelopes();
        $body = [
            'name' => $name, 'message' => 'Disposable SDK envelope', 'max_total_credits' => 0,
            'signers' => [['id' => $signer['id'], 'verification_method' => 'Email',
                'notification_methods' => ['Email']]],
            'documents' => [
                ['id' => $ids[0], 'signer_ids' => [$signer['id']]],
                ['id' => $ids[1], 'signer_ids' => [$signer['id']], 'method' => 'collect', 'entries' => $placements],
            ],
        ];
        $estimate = $this->withPlanFeature(fn () => $resource->estimateCost($body));
        $this->assertSame(1, $estimate['documents']);
        $this->assertEquals(0, $estimate['total_credits']);
        $this->assertTrue($estimate['has_sufficient_resources']);
        $this->assertSame([], $resource->list(filters: ['search' => $name])['data']);

        $this->assertEnvelopeRefusal(fn () => $this->withPlanFeature(fn () => $resource->create(
            array_replace($body, ['documents' => [$body['documents'][0], $body['documents'][0]]])
        )), 400);
        $this->assertEnvelopeRefusal(fn () => $this->withPlanFeature(fn () => $resource->create(
            array_replace($body, ['max_total_credits' => -1])
        )), 400);
        $this->assertSame([], $resource->list(filters: ['search' => $name])['data']);
        foreach (array_slice($ids, 0, 2) as $id) {
            $this->assertSame('metadata_ready', $this->client->documents()->get($id)['status']);
        }

        $key = 'sdk-envelope-' . bin2hex(random_bytes(16));
        $envelope = $this->withPlanFeature(fn () => $resource->create($body, $key));
        $envelopeId = (string) $envelope['id'];
        $this->createdEnvelopes[] = $envelopeId;
        $this->assertSame('envelope', $envelope['resource']);
        $this->assertSame($ids[0], $envelope['documents'][0]['id']);
        $this->assertSame($ids[1], $envelope['documents'][1]['id']);
        $this->assertCount(1, $envelope['signing_urls']);
        $this->assertSame(2, array_sum($envelope['counts']));
        $this->assertSame($envelopeId, $resource->get($envelopeId)['id']);
        $this->assertSame('virtual', $this->client->documents()->get($ids[0])['assignment']['method']);
        $this->assertSame('collect', $this->client->documents()->get($ids[1])['assignment']['method']);
        $this->assertSame($envelopeId, $resource->create(array_replace($body, ['name' => 'Ignored replay']), $key)['id']);
        $this->assertSame($name, $resource->get($envelopeId)['name']);
        $listed = $resource->list(filters: ['search' => $name, 'status' => 'open']);
        $this->assertSame([$envelopeId], array_column($listed['data'], 'id'));
        $this->assertSame(1, $listed['pagination']['total_count']);
        $matches = $this->client->signerDocuments()->searchAsWorkspace($signer['id'], '', $envelopeId);
        $this->assertEqualsCanonicalizing(array_slice($ids, 0, 2), array_column($matches, 'id'));
        $this->assertSame($envelopeId, $this->client->documents()->get($ids[0], 'envelope_id')['envelope_id']);
        $this->assertSame(2, $this->client->documents()->list(filters: ['envelope_id' => $envelopeId])['pagination']['total_count']);

        $this->assertEnvelopeRefusal(fn () => $resource->delete($envelopeId), 409, 'EnvelopeOpen');
        $this->assertEnvelopeRefusal(fn () => $this->client->documents()->delete($ids[0]), 409, 'EnvelopeOpen');
        $this->assertEnvelopeRefusal(fn () => $resource->download($envelopeId, 'certificated'), 404);
        $this->assertEnvelopeRefusal(fn () => $resource->update($envelopeId, ['document_ids' => [$ids[0]]]), 400);
        $updated = $resource->update($envelopeId, [
            'name' => $name . ' updated', 'message' => null, 'document_ids' => [$ids[1], $ids[0]],
        ]);
        $this->assertSame([$ids[1], $ids[0]], array_column($updated['documents'], 'id'));
        $this->assertNull($updated['message']);
        $this->assertSame($name . ' updated', $updated['name']);
        $zip = $resource->download($envelopeId, 'original');
        $this->assertStringStartsWith('PK', $zip);
        $archiveBase = tempnam(sys_get_temp_dir(), 'asn-envelope-');
        $this->assertIsString($archiveBase);
        $archivePath = $archiveBase . '.zip';
        $this->temporaryFiles[] = $archiveBase;
        $this->temporaryFiles[] = $archivePath;
        $this->assertNotFalse(file_put_contents($archivePath, $zip));
        $archive = new \PharData($archivePath);
        $this->assertCount(2, $archive);
        $position = 1;
        foreach ($archive as $entry) {
            $this->assertStringStartsWith($position . ' - ', $entry->getFilename());
            $this->assertStringStartsWith('%PDF-', $entry->getContent());
            $position++;
        }
        unset($archive);
        $activities = $resource->activities($envelopeId, 1, 2, 'id');
        $this->assertNotEmpty($activities['data']);
        $this->assertGreaterThan(0, $activities['pagination']['total_count']);
        $this->assertTrue(isset($activities['data'][0]['document_id']));
        $this->assertSame([], $resource->activities($envelopeId, 9999)['data']);
        $reminder = $resource->resend($envelopeId, $signer['id']);
        $this->assertSame($envelopeId, $reminder['envelope_id']);
        $this->assertSame($signer['id'], $reminder['signer_id']);
        $this->assertIsBool($reminder['is_sent']);

        $added = $resource->addDocument($envelopeId, [
            'id' => $ids[2], 'signer_ids' => [$signer['id']], 'max_total_credits' => 0,
        ]);
        $this->assertSame([$ids[1], $ids[0], $ids[2]], array_column($added['documents'], 'id'));
        $removed = $resource->removeDocument($envelopeId, $ids[2]);
        $this->assertCount(2, $removed['documents']);
        $this->assertNull($this->client->documents()->get($ids[2], 'envelope_id')['envelope_id']);
        $this->assertEnvelopeRefusal(fn () => $resource->removeDocument($envelopeId, $ids[2]), 404);
        $cancelled = $resource->cancel($envelopeId);
        $this->assertCount(2, $cancelled);
        $this->assertSame([true, true], array_column($cancelled, 'cancelled'));
        $this->assertSame([false, false], array_column($resource->cancel($envelopeId), 'cancelled'));
        $this->assertEnvelopeRefusal(fn () => $resource->resend($envelopeId, $signer['id']), 409, 'EnvelopeClosed');
        $this->assertSame([$envelopeId], array_column(
            $resource->list(filters: ['search' => $name, 'status' => 'closed'])['data'],
            'id'
        ));
        $this->assertSame([], $resource->delete($envelopeId));
        $this->createdEnvelopes = [];
        $this->assertEnvelopeRefusal(fn () => $resource->get($envelopeId), 404);
        $this->assertNull($this->client->documents()->get($ids[0], 'envelope_id')['envelope_id']);
        $this->assertSame([], $resource->list(filters: ['search' => $name])['data']);
        foreach ($ids as $id) {
            $this->deleteDocumentForCleanup($id);
            $this->assertEnvelopeRefusal(fn () => $this->client->documents()->get($id), 404);
        }
        $this->createdDocuments = [];
        $this->client->signers()->delete($signer['id']);
        $this->assertEnvelopeRefusal(fn () => $this->client->signers()->get($signer['id']), 404);
        $this->createdSigners = [];
    }

    public function testEnvelopeVerificationEstimates(): void
    {
        $signer = $this->client->signers()->create(
            'SDK envelope estimate',
            $this->reservedEmail('sdk-envelope-estimate'),
            '+5511999999999',
            '52998224725'
        );
        $this->createdSigners[] = $signer['id'];
        $documents = [];
        for ($i = 0; $i < 2; $i++) {
            $document = $this->client->documents()->upload($this->makePdfFixture());
            $this->createdDocuments[] = $document['id'];
            $this->client->documents()->waitUntilReady($document['id'], 60, 2);
            $documents[] = ['id' => $document['id'], 'signer_ids' => [$signer['id']]];
        }
        $cases = [
            ['Email', 'Email'], ['Whatsapp', 'Whatsapp'],
            ['DigitalCertificate', 'Email'], ['DigitalCertificate', 'Whatsapp'],
            ['IdDocumentFaceMatchBasic', 'Email'], ['IdDocumentFaceMatchBasic', 'Whatsapp'],
        ];
        $unavailable = [];
        foreach ($cases as [$verification, $notification]) {
            $previous = null;
            foreach ([1, 2] as $documentCount) {
                try {
                    $estimate = $this->client->envelopes()->estimateCost([
                        'name' => 'SDK estimate only',
                        'signers' => [['id' => $signer['id'], 'verification_method' => $verification,
                            'notification_methods' => [$notification]]],
                        'documents' => array_slice($documents, 0, $documentCount),
                        'max_total_credits' => 0,
                    ]);
                } catch (ApiException $e) {
                    if (!$this->isOptionalPlanRestriction($e)) {
                        throw $e;
                    }
                    $unavailable[] = $verification . '/' . $notification;
                    break;
                }
                $this->assertSame(1, $estimate['documents']);
                $this->assertEqualsWithDelta(
                    array_sum(array_column($estimate['breakdown'], 'cost')),
                    $estimate['credits'],
                    0.000001
                );
                $this->assertEqualsWithDelta(
                    $estimate['credits'] + ($estimate['needs_extra_document'] ? $estimate['extra_document_cost'] : 0),
                    $estimate['total_credits'],
                    0.000001
                );
                $breakdown = array_column($estimate['breakdown'], null, 'code');
                if ($notification === 'Whatsapp') {
                    $this->assertEqualsWithDelta(
                        $breakdown['NotificationWhatsapp']['unit_cost'] * $breakdown['NotificationWhatsapp']['quantity'],
                        $breakdown['NotificationWhatsapp']['cost'],
                        0.000001
                    );
                    $this->assertSame(1, $breakdown['NotificationWhatsapp']['quantity']);
                }
                if ($verification === 'DigitalCertificate') {
                    $this->assertEquals(
                        $breakdown['SignatureDigitalCertificate']['unit_cost'] * $documentCount,
                        $breakdown['SignatureDigitalCertificate']['cost']
                    );
                    $this->assertSame($documentCount, $breakdown['SignatureDigitalCertificate']['quantity']);
                }
                if ($verification === 'IdDocumentFaceMatchBasic') {
                    $this->assertGreaterThan(0, $breakdown['VerificationIdDocumentFaceMatchBasic']['cost']);
                    $this->assertSame(1, $breakdown['VerificationIdDocumentFaceMatchBasic']['quantity']);
                }
                if ($previous !== null) {
                    $this->assertEqualsWithDelta(
                        $previous + ($verification === 'DigitalCertificate'
                            ? $breakdown['SignatureDigitalCertificate']['unit_cost'] : 0),
                        $estimate['credits'],
                        0.000001
                    );
                }
                $previous = $estimate['credits'];
            }
        }
        foreach ($documents as $document) {
            $this->assertSame('metadata_ready', $this->client->documents()->get($document['id'])['status']);
        }
        if ($unavailable !== []) {
            $this->markTestSkipped('Envelope estimates plan-restricted: ' . implode(', ', $unavailable));
        }
    }

    public function testCompletedEnvelopeArtifacts(): void
    {
        $envelopeId = (string) getenv('ASSINAFY_TEST_COMPLETED_ENVELOPE_ID');
        if ($envelopeId === '') {
            $this->markTestSkipped('Set ASSINAFY_TEST_COMPLETED_ENVELOPE_ID to a fully certified test envelope');
        }
        $envelope = $this->client->envelopes()->get($envelopeId);
        $this->assertNotEmpty($envelope['documents']);
        $expectedHashes = [];
        foreach ($envelope['documents'] as $document) {
            $id = $document['id'];
            $full = $this->client->documents()->get($id);
            $this->assertSame('certificated', $full['status']);
            $this->assertTrue($this->client->documents()->isFullySigned($id));
            $this->assertSame(100.0, $this->client->documents()->getSigningProgress($id)['percentage']);
            $this->assertNotEmpty($full['verification_code'], 'Completed-envelope fixtures need public verification codes');
            $verification = $this->client->documents()->verify($full['verification_code']);
            $this->assertTrue($verification['is_valid']);
            $thumbnail = $this->client->documents()->downloadThumbnail($id, 'certificated');
            $pageImage = $this->client->documents()->downloadPage($id, $full['pages'][0]['id'], 'certificated');
            $this->assertNotFalse(getimagesizefromstring($thumbnail));
            $this->assertNotFalse(getimagesizefromstring($pageImage));
            $artifacts = ['original', 'certificated', 'certificate-page'];
            if (!empty($full['artifacts']['pades'])) {
                $artifacts[] = 'pades';
            }
            foreach ($artifacts as $artifact) {
                $bytes = $this->client->documents()->download($id, $artifact);
                $this->assertStringStartsWith('%PDF-', $bytes);
                $hash = hash('sha256', $bytes);
                $expectedHashes[$artifact][$document['position']] = [$hash];
                $expectedHashes['bundle'][$document['position']][] = $hash;
            }
        }
        foreach ($expectedHashes as $artifact => $hashes) {
            $this->assertEnvelopeArchive(
                $this->client->envelopes()->download($envelopeId, $artifact),
                $hashes,
                $artifact === 'bundle'
            );
        }
    }

    /** @param array<int, list<string>> $expectedHashes hashes per document position */
    private function assertEnvelopeArchive(string $bytes, array $expectedHashes, bool $bundle): void
    {
        $this->assertStringStartsWith('PK', $bytes);
        $base = tempnam(sys_get_temp_dir(), 'asn-envelope-artifact-');
        $this->assertIsString($base);
        $path = $base . '.zip';
        $this->temporaryFiles[] = $base;
        $this->temporaryFiles[] = $path;
        $this->assertNotFalse(file_put_contents($path, $bytes));
        $archive = new \PharData($path);
        $prefix = 'phar://' . $archive->getPath() . '/';
        $actual = [];
        $folders = [];
        foreach (new \RecursiveIteratorIterator($archive) as $entry) {
            if ($entry->isDir()) {
                continue;
            }
            $relative = substr($entry->getPathname(), strlen($prefix));
            $parts = explode('/', $relative);
            $this->assertCount($bundle ? 2 : 1, $parts, 'Unexpected artifact directory layout');
            $this->assertSame(1, preg_match('/^([1-9][0-9]*) - .+$/', $parts[0], $match));
            $position = (int) $match[1];
            $this->assertArrayHasKey($position, $expectedHashes, 'Unexpected document position');
            $this->assertStringEndsWith('.pdf', strtolower($relative));
            $content = $entry->getContent();
            $this->assertStringStartsWith('%PDF-', $content);
            if ($bundle) {
                $this->assertSame($folders[$position] ?? $parts[0], $parts[0], 'Duplicate document folder');
                $folders[$position] = $parts[0];
            } else {
                $this->assertArrayNotHasKey($position, $actual, 'Duplicate document position');
            }
            $actual[$position][] = hash('sha256', $content);
        }
        foreach ($actual as &$hashes) {
            sort($hashes);
        }
        unset($hashes);
        foreach ($expectedHashes as &$hashes) {
            sort($hashes);
        }
        unset($hashes);
        ksort($actual);
        ksort($expectedHashes);
        $this->assertSame($expectedHashes, $actual, 'Every expected document artifact must appear exactly once');
    }

    private function isOptionalPlanRestriction(ApiException $error): bool
    {
        return $error->getStatusCode() === 403
            && $error->getErrorCode() === 'PlanRestricted'
            && getenv('ASSINAFY_REQUIRE_PLAN_FEATURES') !== '1';
    }

    /**
     * @param callable(): array<string, mixed> $operation
     * @return array<string, mixed>
     */
    private function withPlanFeature(callable $operation): array
    {
        try {
            return $operation();
        } catch (ApiException $error) {
            if ($this->isOptionalPlanRestriction($error)) {
                $this->markTestSkipped('The workspace plan does not include the requested feature');
            }
            throw $error;
        }
    }

    private function assertEnvelopeRefusal(callable $operation, int $status, ?string $code = null): void
    {
        try {
            $operation();
            self::fail('Expected envelope request refusal');
        } catch (ApiException $exception) {
            if ($exception->getStatusCode() === 403) {
                throw $exception;
            }
            $this->assertSame($status, $exception->getStatusCode());
            if ($code !== null) {
                $this->assertSame($code, $exception->getErrorCode());
            }
        }
    }

    public function testAssignmentFullLifecycle(): void
    {
        $email = $this->reservedEmail('sdk-assignment');
        $pdf = $this->makePdfFixture();
        $doc = $this->client->documents()->upload($pdf);
        $this->createdDocuments[] = $doc['id'];
        $this->client->documents()->waitUntilReady($doc['id'], 60, 2);

        $signer = $this->controlledSigner($email, 'SDK assignment');

        $signerEntries = [[
            'id' => $signer['id'],
            'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
        ]];

        // 1. Estimate cost without changing remote state.
        $estimate = $this->client->assignments()->estimateCost(
            $doc['id'],
            $signerEntries,
            AssignmentResource::METHOD_VIRTUAL
        );
        $this->assertIsArray($estimate);

        // 2. Create the assignment and notify the controlled recipient.
        $assignment = $this->client->assignments()->create(
            $doc['id'],
            $signerEntries,
            AssignmentResource::METHOD_VIRTUAL,
            [
                'message' => 'SDK integration test — no action required',
                'expires_at' => '2099-12-31T23:59:00Z',
            ]
        );
        $this->assertArrayHasKey('id', $assignment);
        $assignmentId = (string) $assignment['id'];

        // 3. Estimate the resend cost for the existing assignment.
        $resendEstimate = $this->client->assignments()->estimateResendCost(
            $doc['id'],
            $assignmentId,
            $signer['id']
        );
        $this->assertArrayHasKey('total', $resendEstimate);
        $this->assertIsArray($resendEstimate['breakdown']);
        $this->assertArrayHasKey('credit_balance', $resendEstimate);
        $this->assertTrue($resendEstimate['has_sufficient_credits']);

        // 4. Resend to the controlled recipient.
        $resend = $this->client->assignments()->resend($doc['id'], $assignmentId, $signer['id']);
        $this->assertIsArray($resend);

        // 5. Extend the assignment deadline, then remove it entirely.
        $reset = $this->client->assignments()->resetExpiration(
            $doc['id'],
            $assignmentId,
            '2100-01-31T23:59:00Z'
        );
        $this->assertSame('2100-01-31T23:59:00Z', $reset['expires_at'] ?? null);

        $cleared = $this->client->assignments()->resetExpiration($doc['id'], $assignmentId, null);
        $this->assertArrayHasKey('expires_at', $cleared);
        $this->assertNull($cleared['expires_at']);

        // 6. The WhatsApp notification log — empty for an email-notified signer, but the
        //    endpoint must answer rather than 404.
        $this->assertIsArray(
            $this->client->assignments()->whatsappNotifications($doc['id'], $assignmentId)
        );

        // 7. Progress reporting reflects the pending signature. `percentage` is a float,
        //    as the @return contract on getSigningProgress declares.
        $this->assertSame(
            ['signed' => 0, 'total' => 1, 'pending' => 1, 'percentage' => 0.0],
            $this->client->documents()->getSigningProgress($doc['id'])
        );
        $this->assertFalse($this->client->documents()->isFullySigned($doc['id']));
    }

    public function testCollectAssignmentWithSignaturePlacement(): void
    {
        $document = $this->client->documents()->upload($this->makePdfFixture());
        $this->createdDocuments[] = $document['id'];
        $document = $this->client->documents()->waitUntilReady($document['id']);
        $signer = $this->controlledSigner($this->reservedEmail('sdk-collect'), 'SDK collect');
        $signatureFields = array_values(array_filter(
            $this->client->fields()->list(false, true),
            static fn (array $field): bool => $field['type'] === 'signature'
        ));
        $this->assertNotEmpty($signatureFields);
        $entries = [[
            'page_id' => $document['pages'][0]['id'],
            'fields' => [[
                'signer_id' => $signer['id'],
                'field_id' => $signatureFields[0]['id'],
                'display_settings' => ['left' => 10, 'top' => 10, 'width' => 240, 'height' => 60, 'fontSize' => 18],
            ]],
        ]];
        $estimate = $this->client->assignments()->estimateCost(
            $document['id'],
            [$signer['id']],
            AssignmentResource::METHOD_COLLECT,
            ['entries' => $entries]
        );
        $this->assertTrue($estimate['has_sufficient_resources']);
        $assignment = $this->client->assignments()->create(
            $document['id'],
            [$signer['id']],
            AssignmentResource::METHOD_COLLECT,
            ['entries' => $entries]
        );
        $this->assertSame('collect', $assignment['method']);
        $this->assertSame($signer['id'], $assignment['items'][0]['signer']['id']);
        $this->assertSame($signatureFields[0]['id'], $assignment['items'][0]['field']['id']);
        $this->assertFalse($assignment['items'][0]['completed']);
    }

    /** Exercises the high-level workflow and sends assignment/access-token emails. */
    public function testNotificationFlowForAssignedSigners(): void
    {
        [$email, $alternateEmail] = getenv('ASSINAFY_NOTIFICATION_TESTS') === '1'
            ? $this->notificationEmails()
            : [$this->reservedEmail('sdk-workflow'), $this->reservedEmail('sdk-workflow-alt')];
        $emails = [$email];
        if (strcasecmp($alternateEmail, $email) !== 0) {
            $emails[] = $alternateEmail;
        }

        $assignmentSigners = [];
        foreach ($emails as $recipient) {
            $signer = $this->controlledSigner($recipient, 'SDK notification test');
            $assignmentSigners[] = [
                'id' => (string) $signer['id'],
                'sign_as' => 'Witness',
                'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
                'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
            ];
        }

        $pdf = $this->makePdfFixture();
        try {
            $result = $this->client->uploadAndRequestSignatures(
                $pdf,
                $assignmentSigners,
                'Assinafy PHP SDK integration test'
            );
        } catch (\Throwable $e) {
            try {
                $this->trackDocumentByNameForCleanup(basename($pdf));
            } catch (\Throwable $cleanupError) {
                throw new \RuntimeException(
                    'Workflow failed and its document could not be located for cleanup: '
                    . $cleanupError->getMessage(),
                    0,
                    $e
                );
            }
            if (
                $e instanceof ApiException
                && $e->getStatusCode() === 429
                && $e->getErrorCode() === 'FreePlanEmailLimit'
            ) {
                $this->markTestSkipped('Daily signer-email headroom is required for the notification flow');
            }
            throw $e;
        }
        $documentId = (string) $result['document']['id'];
        $this->createdDocuments[] = $documentId;
        $this->assertSame(array_column($assignmentSigners, 'id'), $result['signer_ids']);
        $this->assertNotEmpty($result['assignment']['signing_urls'] ?? []);

        $capacities = $this->client->assignments()->signerCapacities($documentId);
        $this->assertEqualsCanonicalizing(array_column($assignmentSigners, 'id'), array_column($capacities, 'signer_id'));
        $this->assertSame(array_fill(0, count($capacities), 'Witness'), array_column($capacities, 'sign_as'));

        try {
            $watchers = $this->client->documents()->setWatchers($documentId, array_column($assignmentSigners, 'id'));
            $this->assertEqualsCanonicalizing(array_column($assignmentSigners, 'id'), array_column($watchers, 'id'));
            $this->assertSame($watchers, $this->client->documents()->watchers($documentId));
        } finally {
            $this->client->documents()->setWatchers($documentId, []);
        }

        $deadline = time() + 30;
        do {
            $history = $this->client->assignments()->notificationHistory($documentId);
            if ($history !== []) {
                break;
            }
            sleep(2);
        } while (time() < $deadline);
        $this->assertEqualsCanonicalizing(array_column($assignmentSigners, 'id'), array_column($history, 'signer_id'));

        $publicClient = AssinafyClient::forAuth($this->client->getConfig()->getBaseUrl());
        $tokenResult = $publicClient->documents()->sendToken($documentId, $alternateEmail);
        $this->assertIsArray($tokenResult);
    }

    public function testScheduledAssignmentCanBeListedAndCancelled(): void
    {
        [$email] = $this->notificationEmails();
        $signer = $this->controlledSigner($email, 'SDK scheduled assignment');
        $document = $this->client->documents()->upload($this->makePdfFixture());
        $documentId = (string) $document['id'];
        $this->createdDocuments[] = $documentId;
        $this->client->documents()->waitUntilReady($documentId, 60, 2);

        $scheduled = $this->withPlanFeature(fn () => $this->client->assignments()->schedule($documentId, [[
            'id' => (string) $signer['id'],
            'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
            'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
        ]], time() + 7200));
        $scheduledId = (string) ($scheduled['id'] ?? '');
        $this->assertNotSame('', $scheduledId);

        $cancelled = false;
        try {
            $listed = $this->client->scheduledSends()->list(1, 20, $documentId);
            $this->assertContains($scheduledId, array_column($listed['data'] ?? [], 'id'));
            $result = $this->client->scheduledSends()->cancel($scheduledId);
            $cancelled = true;
            $this->assertSame('cancelled', $result['status'] ?? null);
        } finally {
            if (!$cancelled) {
                $this->client->scheduledSends()->cancel($scheduledId);
            }
        }
    }

    public function testScheduledAssignmentCanBeSentOrRemainPendingAfterAPlanLimit(): void
    {
        [$email] = $this->notificationEmails();
        $signer = $this->controlledSigner($email, 'SDK scheduled send');
        $document = $this->client->documents()->upload($this->makePdfFixture());
        $documentId = (string) $document['id'];
        $this->createdDocuments[] = $documentId;
        $this->client->documents()->waitUntilReady($documentId, 60, 2);

        $scheduled = $this->withPlanFeature(fn () => $this->client->assignments()->schedule($documentId, [[
            'id' => (string) $signer['id'],
            'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
            'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
        ]], time() + 7200));
        $scheduledId = (string) ($scheduled['id'] ?? '');
        $this->assertNotSame('', $scheduledId);
        $terminal = false;

        try {
            try {
                $sent = $this->client->scheduledSends()->sendNow($scheduledId);
                $terminal = true;
                $this->assertSame('sent', $sent['status'] ?? null);
                $this->assertNotSame('', $sent['assignment_id'] ?? '');
            } catch (ApiException $e) {
                if ($e->getStatusCode() !== 429 || $e->getErrorCode() !== 'FreePlanEmailLimit') {
                    throw $e;
                }
                $listed = $this->client->scheduledSends()->list(1, 20, $documentId);
                $matching = array_values(array_filter(
                    $listed['data'] ?? [],
                    static fn (array $item): bool => ($item['id'] ?? null) === $scheduledId
                ));
                $this->assertSame('pending', $matching[0]['status'] ?? null);
                $cancelled = $this->client->scheduledSends()->cancel($scheduledId);
                $terminal = true;
                $this->assertSame('cancelled', $cancelled['status'] ?? null);
            }
        } finally {
            if (!$terminal) {
                $this->client->scheduledSends()->cancel($scheduledId);
            }
        }
    }

    public function testScheduledEnvelopeCanBeListedAndCancelled(): void
    {
        [$email] = $this->notificationEmails();
        $signer = $this->controlledSigner($email, 'SDK scheduled envelope');
        $document = $this->client->documents()->upload($this->makePdfFixture());
        $documentId = (string) $document['id'];
        $this->createdDocuments[] = $documentId;
        $this->client->documents()->waitUntilReady($documentId, 60, 2);

        try {
            $scheduled = $this->client->envelopes()->schedule([
                'name' => 'SDK scheduled envelope ' . uniqid(),
                'signers' => [[
                    'id' => (string) $signer['id'],
                    'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
                    'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
                ]],
                'documents' => [[
                    'id' => $documentId,
                    'signer_ids' => [(string) $signer['id']],
                ]],
            ], time() + 7200);
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 403 && getenv('ASSINAFY_REQUIRE_PLAN_FEATURES') !== '1') {
                $this->markTestSkipped('The configured plan does not include scheduled envelopes');
            }
            throw $e;
        }
        $scheduledId = (string) ($scheduled['id'] ?? '');
        $this->assertNotSame('', $scheduledId);

        $cancelled = false;
        try {
            $listed = $this->client->scheduledSends()->list(1, 20, $documentId);
            $this->assertContains($scheduledId, array_column($listed['data'] ?? [], 'id'));
            $result = $this->client->scheduledSends()->cancel($scheduledId);
            $cancelled = true;
            $this->assertSame('cancelled', $result['status'] ?? null);
        } finally {
            if (!$cancelled) {
                $this->client->scheduledSends()->cancel($scheduledId);
            }
        }
    }

    public function testEmbeddedSessionIsSingleUse(): void
    {
        if ($this->client->getConfig()->getAccessToken() !== null) {
            $this->markTestSkipped('Marketplace OAuth cannot administer embedded signing');
        }
        [$email] = $this->notificationEmails();
        $originId = null;
        $origin = 'https://embed-' . bin2hex(random_bytes(6)) . '.example.com';

        try {
            $origins = $this->client->accounts()->embedOrigins();
            if (count($origins) >= 10) {
                $this->markTestSkipped('All embed-origin slots are occupied');
            }
            $createdOrigin = $this->client->accounts()->addEmbedOrigin($origin);
            $originId = (string) $createdOrigin['id'];

            $updatedOrigin = 'https://embed-updated-' . bin2hex(random_bytes(6)) . '.example.com';
            $updated = $this->client->accounts()->updateEmbedOrigin($originId, $updatedOrigin);
            $this->assertSame($updatedOrigin, $updated['origin'] ?? null);

            $signer = $this->controlledSigner($email, 'SDK embedded signer');
            $document = $this->client->documents()->upload($this->makePdfFixture());
            $documentId = (string) $document['id'];
            $this->createdDocuments[] = $documentId;
            $this->client->documents()->waitUntilReady($documentId, 60, 2);
            $assignment = $this->client->assignments()->create($documentId, [[
                'id' => (string) $signer['id'],
                'embedded' => true,
                'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
                'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
            ]]);

            $session = $this->client->embeddedSigning()->createSession(
                $documentId,
                (string) $assignment['id'],
                (string) $signer['id']
            );
            $path = (string) parse_url((string) $session['url'], PHP_URL_PATH);
            $token = rawurldecode(basename($path));
            $this->assertNotSame('', $token);

            $public = AssinafyClient::forAuth($this->client->getConfig()->getBaseUrl());
            $exchange = $public->embeddedSigning()->exchangeSession($token, $updatedOrigin);
            $this->assertSame($documentId, $exchange['document_id'] ?? null);
            $this->assertSame($signer['id'], $exchange['signer_id'] ?? null);
            $accessCode = (string) ($exchange['signer_access_code'] ?? '');
            $this->assertNotSame('', $accessCode);
            $this->assertSame([], $public->signerSession()->stopReminders($accessCode));

            $signerDocument = $public->signerDocuments()->get($documentId, $accessCode);
            $this->assertSame($documentId, $signerDocument['id'] ?? null);
            $this->assertStringStartsWith(
                '%PDF',
                $public->signerDocuments()->downloadOriginal($documentId, $accessCode)
            );
            $this->assertNotSame('', $public->signerDocuments()->downloadThumbnail($documentId, $accessCode));
            $pageId = $signerDocument['pages'][0]['id'] ?? null;
            $this->assertIsString($pageId);
            $this->assertNotSame('', $public->signerDocuments()->downloadPage($documentId, $pageId, $accessCode));

            try {
                $public->embeddedSigning()->exchangeSession($token, $updatedOrigin);
                $this->fail('A used embed session token must not be accepted twice');
            } catch (ApiException $e) {
                $this->assertSame(410, $e->getStatusCode());
            }
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 403 && getenv('ASSINAFY_REQUIRE_PLAN_FEATURES') !== '1') {
                $this->markTestSkipped('The configured plan does not include embedded signing');
            }
            throw $e;
        } finally {
            if ($originId !== null) {
                $this->client->accounts()->deleteEmbedOrigin($originId);
            }
        }
    }

    /**
     * Exercises signer-authenticated reads with a one-time code retrieved from the
     * notification inbox. Assignment signing URLs do not expose this credential.
     */
    public function testSignerFacingReadFlowWithProvidedAccessCode(): void
    {
        $signerId = (string) getenv('ASSINAFY_SIGNER_ID');
        $accessCode = (string) getenv('ASSINAFY_SIGNER_ACCESS_CODE');
        if ($signerId === '' || $accessCode === '') {
            $this->markTestSkipped(
                'Set ASSINAFY_SIGNER_ID and ASSINAFY_SIGNER_ACCESS_CODE from a current sandbox email'
            );
        }

        $publicClient = AssinafyClient::forAuth($this->client->getConfig()->getBaseUrl());

        $current = $publicClient->signerDocuments()->current($signerId, $accessCode);
        $documentId = $current['id'] ?? null;
        $this->assertIsString($documentId);
        $this->assertNotSame('', $documentId);

        $documents = $publicClient->signerDocuments()->list($signerId, $accessCode, [
            'page' => 1,
            'per-page' => 10,
        ]);
        $this->assertArrayHasKey('data', $documents);

        $matches = $publicClient->signerDocuments()->search($signerId, $accessCode, 'SDK');
        $this->assertIsArray($matches);

        $profile = $publicClient->signerSession()->self($accessCode);
        $this->assertSame($signerId, $profile['id'] ?? null);

        $sessionDocument = $publicClient->signerSession()->currentDocument($accessCode);
        $this->assertSame($documentId, $sessionDocument['id'] ?? null);

        $signerDocument = $publicClient->signerDocuments()->get($documentId, $accessCode);
        $this->assertSame($documentId, $signerDocument['id'] ?? null);
        $this->assertStringStartsWith(
            '%PDF',
            $publicClient->signerDocuments()->downloadOriginal($documentId, $accessCode)
        );
        $this->assertNotSame(
            '',
            $publicClient->signerDocuments()->downloadThumbnail($documentId, $accessCode)
        );
        $pageId = $signerDocument['pages'][0]['id'] ?? null;
        $this->assertIsString($pageId);
        $this->assertNotSame('', $publicClient->signerDocuments()->downloadPage($documentId, $pageId, $accessCode));

        $download = $publicClient->signerDocuments()->download(
            $signerId,
            $documentId,
            $accessCode,
            DocumentResource::ARTIFACT_ORIGINAL
        );
        $this->assertStringStartsWith('%PDF', $download);
    }

    /**
     * createFromTemplate against a template whose roles can actually sign.
     *
     * A template created through the API is given exactly one role, and that role's
     * `assignment_type` is `Editor`, not a signing type. Binding a signer to it makes the
     * API reject the call with `400 "Pelo menos um signatário deve ter uma função de
     * assinatura."` — signing roles can only be configured in the web app today. So this
     * test uses a pre-existing template that has a signing role, and skips when the
     * account has none. Verified live; do not "fix" it by creating a template here.
     */
    public function testCreateFromTemplateWhenSigningRoleExists(): void
    {
        $signingTemplate = $this->findTemplateWithSigningRole();
        if ($signingTemplate === null) {
            $this->markTestSkipped(
                'No template with a signing role in this account. API-created templates only '
                . 'receive an Editor role; configure a signing role in the web app to cover this.'
            );
        }

        [$template, $roleIds] = $signingTemplate;

        $signerEntries = [];
        foreach ($roleIds as $roleId) {
            $signer = $this->client->signers()->create(
                'SDK createFromTemplate ' . uniqid(),
                $this->reservedEmail('sdk-from-template')
            );
            $this->createdSigners[] = $signer['id'];
            $signerEntries[] = [
                'role_id' => $roleId,
                'id' => $signer['id'],
                'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
                'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
            ];
        }

        $editorRoleIds = [];
        foreach ($template['roles'] ?? [] as $role) {
            if (strcasecmp((string) ($role['assignment_type'] ?? ''), 'Editor') === 0) {
                $editorRoleIds[(string) $role['id']] = true;
            }
        }
        $editorFields = [];
        foreach ($template['pages'] ?? [] as $page) {
            foreach ($page['fields'] ?? [] as $field) {
                $fieldId = $field['field_id'] ?? null;
                if (
                    isset($editorRoleIds[(string) ($field['role_id'] ?? '')])
                    && is_string($fieldId)
                    && $fieldId !== ''
                ) {
                    $editorFields[$fieldId] = [
                        'field_id' => $fieldId,
                        'value' => 'SDK integration',
                    ];
                }
            }
        }

        $options = [
            'name' => 'SDK integration ' . uniqid(),
            'expires_at' => '2099-12-31T23:59:00Z',
        ];
        if ($editorFields !== []) {
            $options['editor_fields'] = array_values($editorFields);
        }

        $newDoc = $this->client->documents()->createFromTemplate(
            $template['id'],
            $signerEntries,
            $options
        );
        $this->assertArrayHasKey('id', $newDoc);
        $this->createdDocuments[] = $newDoc['id'];
        $ready = $this->client->documents()->waitUntilReady((string) $newDoc['id'], 60, 2);
        $this->assertContains($ready['status'] ?? null, DocumentResource::READY_STATUSES);
    }

    public function testTemplateDigitalCertificateEligibilityReachesTheApi(): void
    {
        $signingTemplate = $this->findTemplateWithSigningRole();
        if ($signingTemplate === null) {
            $this->markTestSkipped('No template with a signing role in this account');
        }

        [$template, $roleIds] = $signingTemplate;
        $signers = array_map(
            static fn (string $roleId): array => [
                'role_id' => $roleId,
                'verification_method' => AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE,
                'notification_methods' => [AssignmentResource::NOTIFICATION_EMAIL],
            ],
            $roleIds
        );

        try {
            $estimate = $this->client->documents()->estimateCostFromTemplate(
                (string) $template['id'],
                $signers
            );
            $this->assertArrayHasKey('has_sufficient_resources', $estimate);
        } catch (ApiException $e) {
            if (
                $e->getStatusCode() === 403
                && getenv('ASSINAFY_REQUIRE_PLAN_FEATURES') === '1'
            ) {
                throw $e;
            }
            $this->assertContains($e->getStatusCode(), [400, 403], $e->getMessage());
        }
    }

    /** Webhook register / get / deactivate / activate round-trip. */
    public function testWebhookFullRoundTrip(): void
    {
        if (getenv('ASSINAFY_STATEFUL_TESTS') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_STATEFUL_TESTS=1 to modify shared webhook settings');
        }

        $webhooks = $this->client->webhooks();
        $existing = $webhooks->get();
        if (
            !is_array($existing)
            || !is_string($existing['url'] ?? null)
            || filter_var($existing['url'], FILTER_VALIDATE_URL) === false
            || filter_var($existing['email'] ?? null, FILTER_VALIDATE_EMAIL) === false
            || !is_array($existing['events'] ?? null)
            || $existing['events'] === []
            || !array_key_exists('is_active', $existing)
        ) {
            $this->markTestSkipped('No complete webhook configuration is available for exact restoration');
        }

        $existingUrl = $existing['url'];
        $existingEmail = (string) $existing['email'];
        $existingEvents = $existing['events'];
        $existingActive = (bool) $existing['is_active'];

        $testUrl = 'https://sdk-integration.invalid/webhooks/' . uniqid();

        try {
            // 1. register a new subscription
            $registered = $webhooks->register(
                $testUrl,
                $existingEmail,
                WebhookResource::DEFAULT_EVENTS
            );
            $this->assertSame($testUrl, $registered['url'] ?? null);
            $this->assertTrue($registered['is_active'] ?? null);

            $fetched = $webhooks->get();
            $this->assertNotNull($fetched);
            $this->assertSame($testUrl, $fetched['url'] ?? null);

            // 2. deactivate (the API has no DELETE — this is the unsubscribe path)
            $deactivated = $webhooks->deactivate();
            $this->assertFalse($deactivated['is_active'] ?? null);

            $afterDeactivate = $webhooks->get();
            $this->assertNotNull($afterDeactivate);
            $this->assertFalse($afterDeactivate['is_active'] ?? null);
            $this->assertSame(
                $testUrl,
                $afterDeactivate['url'] ?? null,
                'deactivate must preserve URL (it is a soft toggle, not a destroy)'
            );

            // 3. activate again
            $reactivated = $webhooks->activate();
            $this->assertTrue($reactivated['is_active'] ?? null);
        } finally {
            // Restoration is part of the test contract. Let a failure fail the test so
            // a shared sandbox is never silently left on the test endpoint.
            $restored = $webhooks->register(
                $existingUrl,
                $existingEmail,
                $existingEvents,
                $existingActive
            );
            $this->assertSame($existingUrl, $restored['url'] ?? null);
            $this->assertSame($existingEmail, $restored['email'] ?? null);
            $this->assertSame($existingEvents, $restored['events'] ?? null);
            $this->assertSame($existingActive, $restored['is_active'] ?? null);
        }
    }

    /** Workspace tag CRUD with no credit cost. */
    public function testTagLifecycle(): void
    {
        $tags = $this->client->tags();
        $name = 'SDK Tag ' . uniqid();
        $tagId = null;
        $deleted = false;

        try {
            $created = $tags->create($name, 'ff8800');
            $this->assertNotEmpty($created['id']);
            $tagId = (string) $created['id'];
            $this->assertSame($name, $created['name']);

            $listed = $tags->list($name);
            $this->assertContains($created['id'], array_column($listed, 'id'));

            $renamed = $tags->update($created['id'], ['name' => $name . ' renamed']);
            $this->assertSame($name . ' renamed', $renamed['name']);

            $result = $tags->delete($created['id']);
            $this->assertTrue($result['deleted'] ?? false);
            $deleted = true;
        } finally {
            if ($tagId !== null && !$deleted) {
                $tags->delete($tagId, true);
            }
        }
    }

    /** Field-definition CRUD plus the global type catalog, with no credit cost. */
    public function testFieldLifecycleAndTypes(): void
    {
        $fields = $this->client->fields();
        $fieldId = null;
        $deleted = false;

        $types = $fields->types();
        $this->assertNotEmpty($types);
        $this->assertContains('text', array_column($types, 'type'));

        try {
            $created = $fields->create('text', 'SDK Field ' . uniqid());
            $this->assertNotEmpty($created['id']);
            $fieldId = (string) $created['id'];

            $fetched = $fields->get($created['id']);
            $this->assertSame($created['id'], $fetched['id']);

            $updated = $fields->update($created['id'], ['name' => 'SDK Field renamed']);
            $this->assertSame('SDK Field renamed', $updated['name']);

            $this->assertContains($created['id'], array_column($fields->list(), 'id'));

            $singleValidation = $fields->validate($created['id'], 'a valid text value');
            $this->assertIsArray($singleValidation);

            $multipleValidation = $fields->validateMultiple([[
                'field_id' => $created['id'],
                'value' => 'another valid text value',
            ]]);
            $this->assertCount(1, $multipleValidation);

            $fields->delete($created['id']);
            $deleted = true;
        } finally {
            if ($fieldId !== null && !$deleted) {
                $fields->delete($fieldId);
            }
        }
    }

    /**
     * Every event the API advertises must have an `EVENT_*` constant.
     *
     * Asserted as a subset, not equality, and deliberately so: the SDK tracks the documented
     * catalogue, which is a superset of what any one environment serves. The sandbox omits the
     * three `template_*` events, so requiring equality would fail on an SDK that is correct.
     * This direction is the one that matters — it fails when the API gains an event the SDK
     * does not know about.
     */
    public function testWebhookEventTypesAreAllKnownToTheSdk(): void
    {
        $eventTypes = $this->client->webhooks()->eventTypes();
        $liveIds = array_column($eventTypes, 'id');
        $this->assertContains('document_ready', $liveIds);

        $known = [];
        foreach ((new \ReflectionClass(WebhookResource::class))->getConstants() as $name => $value) {
            if (str_starts_with($name, 'EVENT_')) {
                $known[] = $value;
            }
        }

        $this->assertSame(
            [],
            array_values(array_diff($liveIds, $known)),
            'The API advertises an event with no EVENT_* constant — add it to WebhookResource'
        );

        $dispatches = $this->client->webhooks()->dispatches(['per-page' => 1]);
        $this->assertArrayHasKey('data', $dispatches);
    }

    /** Document tag attach/list/replace/detach round-trip, with no credit cost. */
    public function testDocumentTagRoundTrip(): void
    {
        $pdf = $this->makePdfFixture();
        $doc = $this->client->documents()->upload($pdf);
        $this->createdDocuments[] = $doc['id'];
        $this->client->documents()->waitUntilReady($doc['id'], 60, 2);

        $documents = $this->client->documents();
        $tagName = 'SDK DocTag ' . uniqid();
        $replaceName = 'SDK DocTag2 ' . uniqid();

        try {
            $afterAppend = $documents->appendTags($doc['id'], [$tagName]);
            $this->assertContains($tagName, array_column($afterAppend, 'name'));

            $listed = $documents->listTags($doc['id']);
            $this->assertContains($tagName, array_column($listed, 'name'));

            $documents->replaceTags($doc['id'], [$replaceName]);
            $afterReplace = $documents->listTags($doc['id']);
            $this->assertSame([$replaceName], array_column($afterReplace, 'name'));

            $tagId = $afterReplace[0]['id'];
            $detached = $documents->detachTag($doc['id'], $tagId);
            $this->assertTrue($detached['detached'] ?? false);
        } finally {
            // Cleanup is mandatory: document tag operations auto-create workspace tags.
            foreach ([$tagName, $replaceName] as $name) {
                foreach ($this->client->tags()->list($name) as $tag) {
                    if (($tag['name'] ?? null) === $name) {
                        $this->client->tags()->delete((string) $tag['id'], true);
                    }
                }
            }
        }
    }

    // ---------------------------------------------------------------------------------
    // Accounts — workspace profile, branding, statistics and lifecycle.
    // ---------------------------------------------------------------------------------

    public function testAccountsListReturnsTheConfiguredAccount(): void
    {
        $result = $this->client->accounts()->list();

        $this->assertArrayHasKey('data', $result);
        $this->assertNotEmpty($result['data']);

        $ids = array_column($result['data'], 'id');
        $this->assertContains(
            $this->client->getConfig()->getAccountId(),
            $ids,
            'The configured account should appear in accounts()->list()'
        );
    }

    public function testAccountsGetReturnsTheWorkspaceProfile(): void
    {
        $account = $this->client->accounts()->get();

        $this->assertSame($this->client->getConfig()->getAccountId(), $account['id']);
        $this->assertArrayHasKey('name', $account);
    }

    public function testAccountsThemeReturnsBranding(): void
    {
        $theme = $this->client->accounts()->theme();

        $this->assertArrayHasKey('account_name', $theme);
        $this->assertArrayHasKey('primary_color', $theme);
    }

    public function testWorkspaceUsageNotificationPolicyAndPushPreferences(): void
    {
        if ($this->client->getConfig()->getAccessToken() !== null) {
            $this->markTestSkipped('These workspace-administration reads are unavailable to marketplace OAuth');
        }

        $usage = $this->client->accounts()->usage();
        $this->assertArrayHasKey('balances', $usage);

        $policy = $this->client->accounts()->notificationPolicy();
        $this->assertArrayHasKey('events', $policy);
        $this->assertArrayHasKey('owners_receive_all', $policy);

        $push = $this->client->users()->pushPreferences();
        $this->assertSame([], array_values(array_diff(UserResource::PUSH_PREFERENCE_CODES, array_keys($push))));
        foreach ($push as $enabled) {
            $this->assertIsBool($enabled);
        }
    }

    public function testWorkspacePolicyAndPushPreferenceRoundTrip(): void
    {
        if (getenv('ASSINAFY_STATEFUL_TESTS') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_STATEFUL_TESTS=1 to modify and restore shared settings');
        }
        if ($this->client->getConfig()->getAccessToken() !== null) {
            $this->markTestSkipped('These workspace-administration writes are unavailable to marketplace OAuth');
        }

        $policy = $this->client->accounts()->notificationPolicy();
        if (($policy['editable'] ?? false) !== true) {
            $this->markTestSkipped('The authenticated member cannot edit the notification policy');
        }
        $policyValue = (bool) ($policy['events']['SignerViewed'] ?? false);
        try {
            $updated = $this->client->accounts()->updateNotificationPolicy([
                'events' => ['SignerViewed' => !$policyValue],
            ]);
            $this->assertSame(!$policyValue, $updated['events']['SignerViewed']);
        } finally {
            $restored = $this->client->accounts()->updateNotificationPolicy([
                'events' => ['SignerViewed' => $policyValue],
            ]);
            $this->assertSame($policyValue, $restored['events']['SignerViewed']);
        }

        $push = $this->client->users()->pushPreferences();
        $pushValue = $push['SignerViewed'];
        try {
            $updated = $this->client->users()->updatePushPreferences(['SignerViewed' => !$pushValue]);
            $this->assertSame(!$pushValue, $updated['SignerViewed']);
        } finally {
            $restored = $this->client->users()->updatePushPreferences(['SignerViewed' => $pushValue]);
            $this->assertSame($pushValue, $restored['SignerViewed']);
        }
    }

    public function testAccountStatisticsWhenDeployedToSandbox(): void
    {
        try {
            $accountMonthly = $this->client->accounts()->stats();
            $this->assertIsArray($accountMonthly);

            $accountDaily = $this->client->accounts()->stats('daily', gmdate('Y-m'));
            $this->assertIsArray($accountDaily);
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404) {
                $this->markTestSkipped('Documented account stats route is not deployed to sandbox');
            }
            throw $e;
        }
    }

    public function testWebhookEndpointsAndSigningSecret(): void
    {
        $webhooks = $this->client->webhooks();
        try {
            $endpoints = $webhooks->listEndpoints();
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404) {
                $this->markTestSkipped('Documented webhook endpoint routes are not deployed to this environment');
            }
            throw $e;
        }
        $this->assertIsList($endpoints);
        foreach ($endpoints as $endpoint) {
            // The list payload is a compact subset of the single-endpoint payload
            // (e.g. getEndpoint() additionally returns the resource key).
            $fetched = $webhooks->getEndpoint((string) $endpoint['id']);
            foreach ($endpoint as $key => $value) {
                $this->assertSame($value, $fetched[$key] ?? null, "Endpoint field {$key} differs between list and get");
            }
        }

        if (getenv('ASSINAFY_DESTRUCTIVE_TESTS') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_DESTRUCTIVE_TESTS=1 for disposable webhook endpoint tests');
        }

        try {
            $account = $this->client->accounts()->create('SDK webhook endpoints ' . uniqid());
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 403 && $e->getErrorCode() === 'FreeWorkspaceLimit') {
                $this->markTestSkipped('A disposable workspace slot is required for webhook mutation tests');
            }
            throw $e;
        }
        $disposable = AssinafyClient::create(
            (string) getenv('ASSINAFY_API_KEY'),
            (string) $account['id'],
            $this->client->getConfig()->getBaseUrl()
        );
        $webhooks = $disposable->webhooks();
        try {
            $this->assertSame([], $webhooks->listEndpoints());
            $created = $webhooks->createEndpoint(
                'https://example.com/assinafy-sdk-live/' . bin2hex(random_bytes(8)),
                'webhooks@example.com',
                [WebhookResource::EVENT_DOCUMENT_READY],
                'SDK live test',
                false,
                true
            );
            $endpointId = (string) $created['id'];
            $this->assertSame($endpointId, $webhooks->listEndpoints()[0]['id']);
            $this->assertSame($endpointId, $webhooks->getEndpoint($endpointId)['id']);
            $this->assertTrue($created['signing_enabled']);
            $secret = $webhooks->endpointSecret($endpointId);
            $this->assertStringStartsWith('whsec_', $secret);
            $overlap = $webhooks->rotateEndpointSecretWithMetadata($endpointId, true);
            $this->assertNotSame($secret, $overlap['secret']);
            $this->assertArrayHasKey('previous_secret_expires_at', $overlap);
            $rotated = $webhooks->rotateEndpointSecret($endpointId);
            $this->assertNotSame($overlap['secret'], $rotated);
            $this->assertNotSame($secret, $rotated);

            $body = '{"event":"document_ready","object":{"id":"document-id"}}';
            $id = 'msg_' . bin2hex(random_bytes(8));
            $timestamp = (string) time();
            $key = base64_decode(substr($rotated, strlen('whsec_')), true);
            $this->assertIsString($key);
            $headers = [
                'webhook-id' => $id,
                'webhook-timestamp' => $timestamp,
                'webhook-signature' => 'v1,' . base64_encode(
                    hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true)
                ),
            ];
            $this->assertTrue($disposable->webhookEvents()->verifySignature($body, $headers, $rotated));
            $this->assertFalse($disposable->webhookEvents()->verifySignature($body, $headers, $secret));
            $updated = $webhooks->updateEndpoint($endpointId, [
                'events' => [7 => WebhookResource::EVENT_SIGNER_SIGNED],
                'signing_enabled' => false,
            ]);
            $this->assertSame([WebhookResource::EVENT_SIGNER_SIGNED], $updated['events']);
            $this->assertFalse($updated['signing_enabled']);
            $testDispatch = $webhooks->testEndpoint($endpointId);
            $this->assertSame('webhook_test', $testDispatch['event'] ?? null);
            $this->assertSame($endpointId, $testDispatch['endpoint_id'] ?? null);
            $webhooks->deleteEndpoint($endpointId);
            $this->assertSame([], $webhooks->listEndpoints());
        } finally {
            $disposable->accounts()->delete(true);
        }
    }

    public function testUserProfile(): void
    {
        $user = $this->client->users()->get();
        $this->assertArrayHasKey('id', $user);
        $this->assertArrayHasKey('email', $user);
    }

    public function testUserNotificationPreferencesRoundTrip(): void
    {
        if (getenv('ASSINAFY_STATEFUL_TESTS') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_STATEFUL_TESTS=1 to modify shared user preferences');
        }

        $users = $this->client->users();
        try {
            $preferences = $users->notificationPreferences();
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404) {
                $this->markTestSkipped(
                    'Documented notification-preferences route is not deployed to sandbox'
                );
            }
            throw $e;
        }

        $this->assertCount(count(UserResource::NOTIFICATION_PREFERENCE_CODES), $preferences);
        $this->assertSame(
            [],
            array_values(array_diff(UserResource::NOTIFICATION_PREFERENCE_CODES, array_keys($preferences)))
        );
        foreach ($preferences as $enabled) {
            $this->assertIsBool($enabled);
        }

        $code = 'SignerWhatsappFailed';
        $original = $preferences[$code];

        try {
            $updated = $users->updateNotificationPreferences([$code => !$original]);
            $this->assertSame(!$original, $updated[$code]);
        } finally {
            $restored = $users->updateNotificationPreferences([$code => $original]);
            $this->assertSame($original, $restored[$code]);
        }
    }

    public function testUserStatisticsWhenDeployedToSandbox(): void
    {
        try {
            $userMonthly = $this->client->users()->stats();
            $this->assertIsArray($userMonthly);

            $userDaily = $this->client->users()->stats('daily', gmdate('Y-m'));
            $this->assertIsArray($userDaily);
        } catch (ApiException $e) {
            if ($e->getStatusCode() === 404) {
                $this->markTestSkipped('Documented user stats route is not deployed to sandbox');
            }
            throw $e;
        }
    }

    /**
     * The route exists even with no logo uploaded — it answers with an app-level 404
     * ("Arquivo de armazenamento não encontrado"), not a routing miss.
     */
    public function testAccountsDownloadLogoEitherReturnsBytesOr404s(): void
    {
        try {
            $bytes = $this->client->accounts()->downloadLogo();
            $this->assertNotSame('', $bytes);
        } catch (ApiException $e) {
            $this->assertSame(404, $e->getCode());
        }
    }

    /**
     * Proves create/update/logo/delete on a disposable sandbox workspace. It never
     * deletes the configured workspace and requires an explicit destructive opt-in.
     */
    public function testDisposableAccountLifecycle(): void
    {
        if (getenv('ASSINAFY_DESTRUCTIVE_TESTS') !== '1') {
            $this->markTestSkipped('Set ASSINAFY_DESTRUCTIVE_TESTS=1 for disposable account deletion');
        }

        $created = $this->client->accounts()->create('SDK disposable ' . uniqid());
        $accountId = (string) ($created['id'] ?? '');
        $this->assertNotSame('', $accountId, 'Account creation must return an ID');

        $apiKey = (string) getenv('ASSINAFY_API_KEY');
        $baseUrl = (string) getenv('ASSINAFY_BASE_URL');
        if ($baseUrl === '') {
            $baseUrl = Configuration::SANDBOX_BASE_URL;
        }
        $disposable = null;
        $deleted = false;

        try {
            $disposable = AssinafyClient::create($apiKey, $accountId, $baseUrl);
            $fetched = $disposable->accounts()->get();
            $this->assertSame($accountId, $fetched['id'] ?? null);

            $newName = 'SDK disposable updated ' . uniqid();
            $updated = $disposable->accounts()->update($newName);
            $this->assertSame($newName, $updated['name'] ?? null);

            $theme = $disposable->accounts()->theme();
            $this->assertSame($newName, $theme['account_name'] ?? null);

            $logo = $disposable->accounts()->uploadLogo($this->makePngFixture());
            $this->assertIsArray($logo);

            $downloadedLogo = $disposable->accounts()->downloadLogo();
            $this->assertNotSame('', $downloadedLogo);

            $logoDeletion = $disposable->accounts()->deleteLogo();
            $this->assertIsArray($logoDeletion);

            $webhooks = $disposable->webhooks();
            $initialSubscription = $webhooks->get();
            $this->assertEmpty($initialSubscription['url'] ?? null);
            $target = 'https://sdk-integration.invalid/webhooks/' . uniqid();
            $subscription = $webhooks->register(
                $target,
                $this->reservedEmail('sdk-webhooks'),
                [WebhookResource::EVENT_SIGNER_CREATED]
            );
            $this->assertSame($target, $subscription['url']);
            $this->assertTrue($webhooks->get()['is_active']);
            $this->assertFalse($webhooks->deactivate()['is_active']);
            $this->assertTrue($webhooks->activate()['is_active']);

            $signer = $disposable->signers()->create('SDK webhook signer', $this->reservedEmail('sdk-webhook'));
            try {
                $deadline = time() + 30;
                do {
                    $dispatches = $webhooks->dispatches(['event' => WebhookResource::EVENT_SIGNER_CREATED]);
                    if (($dispatches['data'] ?? []) !== []) {
                        break;
                    }
                    sleep(2);
                } while (time() < $deadline);
                $this->assertNotEmpty($dispatches['data']);
                $dispatch = $dispatches['data'][0];
                $retry = $webhooks->retryDispatch((string) $dispatch['id']);
                $this->assertNotEmpty($retry);
            } finally {
                $webhooks->deactivate();
                $disposable->signers()->delete($signer['id']);
            }

            $deletion = $disposable->accounts()->delete();
            $this->assertIsArray($deletion);
            $deleted = true;
        } finally {
            if (!$deleted) {
                $disposable ??= AssinafyClient::create($apiKey, $accountId, $baseUrl);
                $disposable->accounts()->delete(true);
            }
        }
    }

    // ---------------------------------------------------------------------------------
    // Pagination — the API reports it only in X-Pagination-* headers, never in the body.
    // ---------------------------------------------------------------------------------

    public function testDocumentListSurfacesPaginationFromResponseHeaders(): void
    {
        $result = $this->client->documents()->list(1, 2);

        $this->assertArrayNotHasKey('meta', $result, 'The API has never sent a `meta` key');
        $this->assertArrayHasKey('pagination', $result, 'Pagination must be lifted from the headers');

        $pagination = $result['pagination'];
        $this->assertSame(1, $pagination['current_page']);
        $this->assertSame(2, $pagination['per_page']);
        $this->assertGreaterThanOrEqual(0, $pagination['total_count']);
        $this->assertLessThanOrEqual(2, count($result['data']));
    }

    public function testDocumentSearchReturnsMatches(): void
    {
        $result = $this->client->documents()->search('', 1, 2);

        $this->assertArrayHasKey('data', $result);
        $this->assertLessThanOrEqual(2, count($result['data']));
    }

    // ---------------------------------------------------------------------------------
    // Rename (PATCH) — only legal before the signature process starts.
    // ---------------------------------------------------------------------------------

    public function testRenameWorksWhileTheDocumentIsStillEditable(): void
    {
        $doc = $this->retryRateLimited(
            fn () => $this->client->documents()->upload($this->makePdfFixture())
        );
        $this->createdDocuments[] = $doc['id'];

        $ready = $this->client->documents()->waitUntilReady($doc['id']);
        $this->assertContains($ready['status'], DocumentResource::READY_STATUSES);

        $renamed = $this->client->documents()->rename($doc['id'], 'renamed-by-test.pdf');

        $this->assertSame('renamed-by-test.pdf', $renamed['name']);
    }

    /**
     * The API normalises names server-side: diacritics are stripped. Asserting this keeps
     * us honest about the fact that the stored name is not the name we sent.
     */
    public function testRenameNormalisesDiacritics(): void
    {
        $doc = $this->retryRateLimited(
            fn () => $this->client->documents()->upload($this->makePdfFixture())
        );
        $this->createdDocuments[] = $doc['id'];
        $this->client->documents()->waitUntilReady($doc['id']);

        $renamed = $this->client->documents()->rename($doc['id'], 'acentuação áç.pdf');

        $this->assertStringNotContainsString('ç', $renamed['name']);
        $this->assertStringNotContainsString('á', $renamed['name']);
    }

    // ---------------------------------------------------------------------------------
    // Assignments
    // ---------------------------------------------------------------------------------

    /**
     * `GET /assignments` needs an `accountId` query param that the OpenAPI spec does not
     * document. Without it the API answers 400 "Um contexto de conta é necessário".
     */
    public function testAssignmentListSendsTheUndocumentedAccountIdParam(): void
    {
        $result = $this->client->assignments()->list(1, 2);

        $this->assertArrayHasKey('data', $result);
        $this->assertLessThanOrEqual(2, count($result['data']));
    }

    /**
     * Cost is priced off the verification/notification methods alone, so signer IDs are not
     * required and the estimate request must reach the API without them.
     */
    public function testEstimateCostAcceptsSignersWithoutIds(): void
    {
        $doc = $this->client->documents()->upload($this->makePdfFixture());
        $this->createdDocuments[] = $doc['id'];
        $this->client->documents()->waitUntilReady($doc['id']);

        $estimate = $this->client->assignments()->estimateCost($doc['id'], [
            ['verification_method' => 'Email', 'notification_methods' => ['Email']],
        ]);

        $this->assertArrayHasKey('documents', $estimate);
        $this->assertArrayHasKey('has_sufficient_resources', $estimate);
    }

    /**
     * WhatsApp, digital-certificate, and identity-document assignments use the same
     * request shape as Email.
     * Plans without those features answer 403 on both the estimate and the creation; a
     * plan that has them accepts the request. Either answer proves the shape was accepted
     * up to the plan check.
     */
    public function testPlanGatedVerificationMethodsReachTheApi(): void
    {
        $suffix = uniqid();
        $whatsapp = $this->client->signers()->create(
            'SDK WhatsApp ' . $suffix,
            $this->reservedEmail('sdk-whatsapp'),
            '+5511999999999'
        );
        $this->createdSigners[] = (string) $whatsapp['id'];
        $certificate = $this->client->signers()->create(
            'SDK Certificate ' . $suffix,
            $this->reservedEmail('sdk-certificate'),
            null,
            '52998224725'
        );
        $this->createdSigners[] = (string) $certificate['id'];

        $cases = [
            [['id' => $whatsapp['id'], 'verification_method' => AssignmentResource::VERIFICATION_WHATSAPP]],
            [[
                'id' => $certificate['id'],
                'verification_method' => AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE,
            ]],
            [[
                'id' => $certificate['id'],
                'verification_method' => AssignmentResource::VERIFICATION_ID_DOCUMENT_FACE_MATCH_BASIC,
            ]],
        ];
        foreach ($cases as $signers) {
            $document = $this->client->documents()->upload($this->makePdfFixture());
            $this->createdDocuments[] = (string) $document['id'];
            $this->client->documents()->waitUntilReady((string) $document['id'], 60, 2);

            foreach (['estimateCost', 'create'] as $operation) {
                try {
                    $result = $this->retryRateLimited(
                        fn () => $this->client->assignments()->{$operation}((string) $document['id'], $signers)
                    );
                    $this->assertIsArray($result);
                } catch (ApiException $e) {
                    if (getenv('ASSINAFY_REQUIRE_PLAN_FEATURES') === '1') {
                        throw $e;
                    }
                    $this->assertSame(403, $e->getStatusCode(), $e->getMessage());
                }
            }
        }
    }

    /**
     * Email assignment followed by the public send-token request, the signer document
     * list/search with workspace credentials, the original artifact and rate-limit headers.
     */
    public function testSendTokenAndSignerDocumentsWithWorkspaceCredentials(): void
    {
        $email = $this->reservedEmail('sdk-send-token');
        $signer = $this->controlledSigner($email, 'SDK send-token');
        $document = $this->client->documents()->upload($this->makePdfFixture());
        $documentId = (string) $document['id'];
        $this->createdDocuments[] = $documentId;
        $this->client->documents()->waitUntilReady($documentId, 60, 2);
        $this->client->assignments()->create($documentId, [[
            'id' => $signer['id'],
            'verification_method' => AssignmentResource::VERIFICATION_EMAIL,
        ]]);

        $public = AssinafyClient::forAuth($this->client->getConfig()->getBaseUrl());
        $sent = $public->documents()->sendToken($documentId, $email);
        $this->assertSame('email', $sent['channel'] ?? null);
        $this->assertSame($email, $sent['recipient'] ?? null);
        $this->assertSame($documentId, $sent['document']['id'] ?? null);

        $listed = $this->client->signerDocuments()->listAsWorkspace((string) $signer['id']);
        $this->assertContains($documentId, array_column($listed['data'] ?? [], 'id'));
        $found = $this->client->signerDocuments()->searchAsWorkspace((string) $signer['id'], (string) $document['name']);
        $this->assertContains($documentId, array_column($found, 'id'));

        $this->assertStringStartsWith(
            '%PDF',
            $this->client->documents()->download($documentId, DocumentResource::ARTIFACT_ORIGINAL)
        );

        $headers = array_change_key_case($this->client->getHttpClient()->get('documents/statuses')->getHeaders());
        foreach (['x-rate-limit-limit', 'x-rate-limit-remaining', 'x-rate-limit-reset'] as $name) {
            $this->assertMatchesRegularExpression('/^\d+$/', (string) (((array) ($headers[$name] ?? ''))[0] ?? ''));
        }
    }

    /**
     * A bogus query code must produce 401 "invalid credentials" (the server found and
     * rejected it), rather than a route miss or missing-parameter response.
     */
    public function testSignerAccessCodeQueryParameterIsRecognized(): void
    {
        try {
            $this->client->signerSession()->self('BOGUS-ACCESS-CODE');
            $this->fail('A bogus access code should not authenticate');
        } catch (ApiException $e) {
            $this->assertSame(
                401,
                $e->getCode(),
                'Expected 401: signer-access-code was present but invalid.'
            );
        }
    }

    /**
     * Discovery documents are unauthenticated, read-only and live at each host's origin.
     *
     * The protected-resource document follows the configured environment and names its own
     * authorization server — `https://auth-sandbox.assinafy.com.br` on sandbox — whose
     * metadata is validated as well.
     */
    public function testOAuthDiscoveryWhenDeployed(): void
    {
        $oauth = $this->probeOAuthResource();

        $resource = $oauth->protectedResourceMetadata();
        $authorizationServer = $oauth->authorizationServerMetadata($this->oauthIssuer);
        $this->assertSame($this->oauthIssuer, $authorizationServer['issuer']);
        $this->assertSame(
            $this->oauthIssuer . '/oauth/authorize',
            $authorizationServer['authorization_endpoint']
        );
        $this->assertContains('S256', $authorizationServer['code_challenge_methods_supported']);
        $this->assertTrue($authorizationServer['authorization_response_iss_parameter_supported']);
        foreach (['authorization_code', 'refresh_token'] as $grantType) {
            $this->assertContains($grantType, $authorizationServer['grant_types_supported']);
        }
        foreach (OAuthResource::SCOPES as $scope) {
            $this->assertContains($scope, $authorizationServer['scopes_supported']);
        }
        $this->assertSame($this->client->getConfig()->getBaseUrl() . '/oauth/token', $authorizationServer['token_endpoint']);
        $this->assertSame($this->client->getConfig()->getBaseUrl() . '/oauth/revoke', $authorizationServer['revocation_endpoint']);
        $this->assertSame($this->client->getConfig()->getBaseUrl() . '/oauth/userinfo', $authorizationServer['userinfo_endpoint']);

        $this->assertSame([$this->oauthIssuer], $resource['authorization_servers']);
        $this->assertSame(['header'], $resource['bearer_methods_supported']);
    }

    /**
     * The authorization URL the SDK builds must point at the endpoint discovery names,
     * and carry the PKCE parameters the server requires.
     */
    public function testOAuthAuthorizationUrlMatchesTheDiscoveredEndpoint(): void
    {
        $oauth = $this->probeOAuthResource();
        $server = $oauth->authorizationServerMetadata($this->oauthIssuer);
        $endpoint = $server['authorization_endpoint'];

        $start = $oauth->startAuthorization('https://app.example.com/oauth/callback', [
            OAuthResource::SCOPE_DOCUMENTS_READ,
            OAuthResource::SCOPE_OPENID,
        ], ['issuer' => $server['issuer'], 'authorization_endpoint' => $endpoint]);

        $this->assertStringStartsWith($endpoint . '?', $start['authorization_url']);
        parse_str((string) parse_url($start['authorization_url'], PHP_URL_QUERY), $query);
        $this->assertSame('code', $query['response_type']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame($start['code_challenge'], $query['code_challenge']);
        $this->assertSame($start['state'], $query['state']);
        $this->assertSame($start['nonce'], $query['nonce']);
    }

    /**
     * Token and revocation failures are flat RFC 6749 objects, not the API envelope, so
     * `getMessage()` is the machine-readable error code applications branch on.
     *
     * A bogus client can never authenticate, which makes this safe to run anywhere: it
     * checks client refusal and error handling without needing a registered application.
     */
    public function testOAuthTokenAndRevocationReportFlatRfcErrors(): void
    {
        $oauth = $this->probeOAuthResource();

        foreach (
            [
                'refresh' => fn (): array => $oauth->refresh('sdk-live-probe-refresh-token'),
                'revoke' => fn (): array => $oauth->revoke(
                    'sdk-live-probe-token',
                    OAuthResource::TOKEN_TYPE_HINT_REFRESH
                ),
            ] as $label => $call
        ) {
            try {
                $call();
                $this->fail("An unknown OAuth client must not authenticate on {$label}");
            } catch (ApiException $e) {
                $this->assertSame(401, $e->getStatusCode(), $label);
                $this->assertSame('invalid_client', $e->getMessage(), $label);
                $this->assertArrayHasKey('error_description', (array) $e->getResponseData());
                $this->assertArrayNotHasKey('data', (array) $e->getResponseData(), $label);
            }
        }
    }

    /**
     * `grant_type` is read before client authentication, so an unsupported grant is the
     * one token-endpoint error that proves the request body itself was parsed.
     */
    public function testOAuthTokenEndpointParsesFormAndJsonBodies(): void
    {
        foreach (['application/x-www-form-urlencoded', 'application/json'] as $contentType) {
            $payload = ['grant_type' => 'bogus', 'client_id' => 'sdk-live-probe-client'];
            $body = $contentType === 'application/json'
                ? json_encode($payload, JSON_THROW_ON_ERROR)
                : http_build_query($payload, '', '&', PHP_QUERY_RFC3986);
            try {
                $this->client->getHttpClient()->postRaw('oauth/token', $body, $contentType);
                $this->fail('An unsupported grant must be rejected');
            } catch (ApiException $e) {
                $this->assertSame(400, $e->getStatusCode(), $contentType);
                $this->assertSame('unsupported_grant_type', $e->getMessage(), $contentType);
                $this->assertArrayNotHasKey('data', (array) $e->getResponseData());
            }
        }
    }

    /** Userinfo authenticates like any other API route, so its errors keep the envelope. */
    public function testOAuthUserinfoRejectsAnInvalidBearerToken(): void
    {
        try {
            $this->probeOAuthResource()->userinfo('sdk-live-probe-access-token');
            $this->fail('A bogus access token must not authenticate');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getStatusCode());
            $this->assertArrayHasKey('status', (array) $e->getResponseData());
        }
    }

    /**
     * An OAuth resource for an application that does not exist.
     *
     * Every call it makes either fails client authentication or reads a public document,
     * so no workspace, token or consent is touched.
     */
    private function probeOAuthResource(): OAuthResource
    {
        return $this->client->oauth('sdk-live-probe-client', 'sdk-live-probe-secret');
    }

    /**
     * Find an existing template whose roles can sign, rather than merely edit.
     *
     * @return array{0: array<string, mixed>, 1: array<int, string>}|null template and role ids
     */
    private function findTemplateWithSigningRole(): ?array
    {
        foreach ($this->client->templates()->list(1, 25)['data'] ?? [] as $summary) {
            $id = $summary['id'] ?? null;
            if (!is_string($id)) {
                continue;
            }

            $template = $this->client->templates()->get($id);
            $roleIds = [];
            foreach ($template['roles'] ?? [] as $role) {
                if (strcasecmp((string) ($role['assignment_type'] ?? ''), 'Signer') === 0) {
                    $roleIds[] = (string) $role['id'];
                }
            }

            if ($roleIds !== []) {
                return [$template, $roleIds];
            }
        }

        return null;
    }

    /**
     * Upload a template, wait for its pages to render, and register it for cleanup.
     *
     * @return string the ready template's id
     */
    private function makeReadyTemplate(): string
    {
        $created = $this->client->templates()->create($this->makePdfFixture());
        $templateId = (string) ($created['id'] ?? '');
        self::assertNotSame('', $templateId, 'template create must return an id');
        $this->createdTemplates[] = $templateId;

        $this->client->templates()->waitUntilReady($templateId, 90, 2);

        return $templateId;
    }

    private function makePdfFixture(): string
    {
        // Minimal valid 1-page PDF.
        $pdf = "%PDF-1.4\n"
            . "1 0 obj <</Type /Catalog /Pages 2 0 R>> endobj\n"
            . "2 0 obj <</Type /Pages /Kids [3 0 R] /Count 1>> endobj\n"
            . "3 0 obj <</Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources <<>>>> endobj\n"
            . "xref\n0 4\n0000000000 65535 f \n0000000010 00000 n \n0000000061 00000 n \n0000000111 00000 n \n"
            . "trailer <</Size 4 /Root 1 0 R>>\nstartxref\n190\n%%EOF\n";

        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn-sdk-');
        if ($temporaryPath === false) {
            self::fail('Could not create a temporary PDF fixture');
        }

        $path = $temporaryPath . '.pdf';
        if (!rename($temporaryPath, $path) || file_put_contents($path, $pdf) === false) {
            self::fail('Could not write a temporary PDF fixture');
        }
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function trackDocumentByNameForCleanup(string $name): void
    {
        $deadline = time() + 30;
        do {
            $matches = $this->retryRateLimited(
                fn () => $this->client->documents()->search($name, 1, 100)
            );
            foreach ($matches['data'] ?? [] as $document) {
                $id = $document['id'] ?? null;
                if (($document['name'] ?? null) === $name && is_string($id)) {
                    if (!in_array($id, $this->createdDocuments, true)) {
                        $this->createdDocuments[] = $id;
                    }
                    return;
                }
            }

            sleep(2);
        } while (time() < $deadline);

        throw new \RuntimeException('Uploaded document did not appear in sandbox search before cleanup timeout');
    }

    private function makePngFixture(): string
    {
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true
        );
        if ($bytes === false) {
            self::fail('Could not decode the PNG fixture');
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn-sdk-');
        if ($temporaryPath === false) {
            self::fail('Could not create a temporary PNG fixture');
        }

        $path = $temporaryPath . '.png';
        if (!rename($temporaryPath, $path) || file_put_contents($path, $bytes) === false) {
            self::fail('Could not write a temporary PNG fixture');
        }
        $this->temporaryFiles[] = $path;

        return $path;
    }
}
