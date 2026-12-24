<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Http;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Exceptions\ApiException;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Http\GuzzleHttpClient;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Exception\ConnectException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;

final class GuzzleHttpClientTest extends TestCase
{
    /** @var array<int, array<string, mixed>> */
    private array $transactions = [];

    /**
     * Build a client whose Guzzle handler is a MockHandler, so requests are recorded
     * rather than sent. Possible because GuzzleHttpClient accepts an injected client.
     *
     * @param array<int, mixed> $responses
     */
    private function client(array $responses, ?AbstractLogger $logger = null): GuzzleHttpClient
    {
        $this->transactions = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->transactions));

        $guzzle = new Client([
            'base_uri' => 'https://api.example.com/v1/',
            'handler' => $stack,
        ]);

        return new GuzzleHttpClient(
            new Configuration('key', 'acc', 'https://api.example.com/v1'),
            $logger,
            $guzzle
        );
    }

    private function lastRequest(): RequestInterface
    {
        return $this->transactions[count($this->transactions) - 1]['request'];
    }

    public function testDefaultClientRequiresTls12OrNewer(): void
    {
        $client = (new \ReflectionProperty(GuzzleHttpClient::class, 'client'))
            ->getValue(new GuzzleHttpClient(new Configuration('key', 'acc')));

        $this->assertInstanceOf(Client::class, $client);
        $this->assertSame(STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT, $client->getConfig('crypto_method'));
        if (\GuzzleHttp\ClientInterface::MAJOR_VERSION < 8) {
            $this->assertSame(
                STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                $client->getConfig('stream_context')['ssl']['crypto_method'] ?? null
            );
        } else {
            $this->assertNull($client->getConfig('stream_context'));
        }
    }

    public function testDocumentOperationsHaveApiKeyAndOAuthBearerParity(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'document-parity-');
        $this->assertIsString($temporaryPath);
        $pdf = $temporaryPath . '.pdf';
        rename($temporaryPath, $pdf);
        file_put_contents($pdf, "%PDF-1.4\n%%EOF\n");
        $snapshots = [];

        try {
            foreach (['api_key', 'oauth'] as $mode) {
                $config = $mode === 'api_key'
                    ? new Configuration('workspace-key', 'acc', 'https://api.example.com/v1')
                    : Configuration::forBearer('oauth-token', 'acc', 'https://api.example.com/v1');
                $history = [];
                $mock = new MockHandler();
                $stack = HandlerStack::create($mock);
                $stack->push(Middleware::history($history));
                $guzzle = new Client(['base_uri' => 'https://api.example.com/v1/', 'handler' => $stack]);
                $client = new AssinafyClient($config, new GuzzleHttpClient($config, null, $guzzle));
                $documents = $client->documents();
                $operations = [
                    'upload' => fn () => $documents->upload($pdf),
                    'get' => fn () => $documents->get('d1'),
                    'list' => fn () => $documents->list(1, 20, ['status' => 'metadata_ready']),
                    'search' => fn () => $documents->search('agreement'),
                    'rename' => fn () => $documents->rename('d1', 'Agreement.pdf'),
                    'delete' => fn () => $documents->delete('d1'),
                    'download' => fn () => $documents->download('d1'),
                    'thumbnail' => fn () => $documents->downloadThumbnail('d1'),
                    'page' => fn () => $documents->downloadPage('d1', 'p1'),
                    'activities' => fn () => $documents->activities('d1'),
                    'activityPage' => fn () => $documents->activitiesPage('d1', 2, 10, 'id'),
                    'signedThumbnail' => fn () => $documents->downloadThumbnail('d1', 'certificated'),
                    'signedPage' => fn () => $documents->downloadPage('d1', 'p1', 'certificated'),
                    'workspaceEnvelopeSearch' => fn () => $client->signerDocuments()->searchAsWorkspace('s1', 'agreement', 'e1'),
                    'moveToTeam' => fn () => $documents->moveToTeam('d1', 'team1'),
                    'watchers' => fn () => $documents->watchers('d1'),
                    'setWatchers' => fn () => $documents->setWatchers('d1', ['s1']),
                    'workspaceSignerCapacities' => fn () => $client->assignments()->signerCapacities('d1'),
                    'notificationHistory' => fn () => $client->assignments()->notificationHistory('d1'),
                    'previewReplacement' => fn () => $client->assignments()->previewReplacement('d1', 's1'),
                    'replaceSigner' => fn () => $client->assignments()->replaceSigner('d1', 's1', 's2', ['d1'], 'Director'),
                    'scheduleAssignment' => fn () => $client->assignments()->schedule('d1', ['s1'], 1800000000),
                    'scheduleEnvelope' => fn () => $client->envelopes()->schedule([
                        'name' => 'Agreement', 'signers' => [['id' => 's1']],
                        'documents' => [['id' => 'd1', 'signer_ids' => ['s1']]],
                    ], 1800000000),
                    'scheduledList' => fn () => $client->scheduledSends()->list(),
                    'scheduledCancel' => fn () => $client->scheduledSends()->cancel('send1'),
                    'scheduledSend' => fn () => $client->scheduledSends()->sendNow('send1'),
                    'envelopeReminderEstimate' => fn () => $client->envelopes()->estimateResendCost('e1', 's1'),
                    'statuses' => fn () => $documents->statuses(),
                    'verify' => fn () => $documents->verify('signature-hash'),
                    'publicInfo' => fn () => $documents->publicInfo('d1'),
                    'sendToken' => fn () => $documents->sendToken('d1', 'signer@example.com'),
                    'listTags' => fn () => $documents->listTags('d1'),
                    'replaceTags' => fn () => $documents->replaceTags('d1', ['contracts']),
                    'appendTags' => fn () => $documents->appendTags('d1', ['contracts']),
                    'detachTag' => fn () => $documents->detachTag('d1', 'tag1'),
                    'createFromTemplate' => fn () => $documents->createFromTemplate('t1', [
                        ['id' => 's1', 'role_id' => 'r1'],
                    ]),
                    'estimateTemplate' => fn () => $documents->estimateCostFromTemplate('t1', [['role_id' => 'r1']]),
                    'waitUntilReady' => fn () => $documents->waitUntilReady('d1'),
                    'isFullySigned' => fn () => $documents->isFullySigned('d1'),
                    'progress' => fn () => $documents->getSigningProgress('d1'),
                    'signerSelf' => fn () => $client->signerSession()->self('signer-code'),
                    'signerWorkflow' => fn () => $client->signerSession()->workflow('signer-code'),
                    'signerApprove' => fn () => $client->signerSession()->approve('signer-code', true),
                    'signerHandoff' => fn () => $client->signerSession()->handoff(
                        'signer-code',
                        ['d1'],
                        'Recipient',
                        'New director',
                        'new@example.com'
                    ),
                    'signerTerms' => fn () => $client->signerSession()->acceptTerms('signer-code'),
                    'signerStopReminders' => fn () => $client->signerSession()->stopReminders('signer-code'),
                    'signerLanguage' => fn () => $client->signerSession()->setLanguage('signer-code', 'en'),
                    'signerIdentityStatus' => fn () => $client->signerSession()->identityVerification('signer-code'),
                    'signerIdentityStart' => fn () => $client->signerSession()->startIdentityVerification('signer-code', true),
                    'identityReview' => fn () => $client->assignments()->identityVerification('d1', 'a1', 's1'),
                    'identityEvidence' => fn () => $client->assignments()->identityVerificationImage('d1', 'a1', 's1', 'face'),
                    'identityDecision' => fn () => $client->assignments()->reviewIdentityVerification('d1', 'a1', 's1', 'Approved'),
                    'webhookUrlLookup' => fn () => $client->webhooks()->listEndpoints('https://example.com/hook'),
                    'webhookUrlDelete' => fn () => $client->webhooks()->deleteEndpointByUrl('https://example.com/hook'),
                    'signerVerify' => fn () => $client->signerSession()->verifyCode('signer-code', '123456'),
                    'signerConfirm' => fn () => $client->signerSession()->confirmData('d1', 'signer-code', [
                        'full_name' => 'Example Signer', 'has_accepted_terms' => true,
                    ]),
                    'signerUploadImage' => fn () => $client->signerSession()->uploadSignature('signer-code', 'signature', 'png-bytes'),
                    'signerImage' => fn () => $client->signerSession()->downloadSignature('signer-code', 'signature'),
                    'signerCurrent' => fn () => $client->signerSession()->currentDocument('signer-code'),
                    'signerEnvelopeCurrent' => fn () => $client->signerSession()->currentDocument('signer-code', null, 'd2', 'envelope'),
                    'signerEnvelopeDocument' => fn () => $client->signerDocuments()->current('s1', 'signer-code', 'envelope'),
                    'signerEnvelopeSearch' => fn () => $client->signerDocuments()->search('s1', 'signer-code', 'agreement', 'e1'),
                    'signerSign' => fn () => $client->signerSession()->sign('d1', 'a1', 'signer-code', []),
                    'signerDecline' => fn () => $client->signerSession()->decline('d1', 'a1', 'signer-code', 'Declined'),
                    'signerDocument' => fn () => $client->signerDocuments()->current('s1', 'signer-code'),
                    'signerList' => fn () => $client->signerDocuments()->list('s1', 'signer-code'),
                    'signerSearch' => fn () => $client->signerDocuments()->search('s1', 'signer-code', 'agreement'),
                    'signerSignMultiple' => fn () => $client->signerDocuments()->signMultiple('signer-code', ['d1']),
                    'signerDeclineMultiple' => fn () => $client->signerDocuments()->declineMultiple('signer-code', ['d1'], 'Declined'),
                    'signerDownload' => fn () => $client->signerDocuments()->download('s1', 'd1', 'signer-code'),
                    'signerGet' => fn () => $client->signerDocuments()->get('d1', 'signer-code'),
                    'signerOriginal' => fn () => $client->signerDocuments()->downloadOriginal('d1', 'signer-code'),
                    'signerThumbnail' => fn () => $client->signerDocuments()->downloadThumbnail('d1', 'signer-code'),
                    'signerPage' => fn () => $client->signerDocuments()->downloadPage('d1', 'p1', 'signer-code'),
                    'validateField' => fn () => $client->fields()->validate('f1', 'Example', 'signer-code'),
                    'validateFields' => fn () => $client->fields()->validateMultiple([
                        ['field_id' => 'f1', 'value' => 'Example'],
                    ], 'signer-code'),
                ];
                foreach (['Email', 'Whatsapp', 'DigitalCertificate', 'IdDocumentFaceMatchBasic'] as $verification) {
                    $signers = [['id' => 's1', 'verification_method' => $verification]];
                    $operations['estimate' . $verification] = fn () => $client->assignments()->estimateCost('d1', $signers);
                    $operations['assign' . $verification] = fn () => $client->assignments()->create('d1', $signers);
                }

                foreach ($operations as $name => $operation) {
                    $data = ['id' => 'd1', 'status' => 'metadata_ready'];
                    $body = json_encode(['status' => 200, 'message' => '', 'data' => $data], JSON_THROW_ON_ERROR);
                    $contentType = 'application/json';
                    if (
                        in_array($name, [
                        'download', 'thumbnail', 'page', 'signedThumbnail', 'signedPage',
                        'signerImage', 'signerDownload', 'signerOriginal', 'signerThumbnail',
                        'signerPage', 'identityEvidence',
                        ], true)
                    ) {
                        $isPdf = in_array($name, ['download', 'signerDownload', 'signerOriginal'], true);
                        $body = $isPdf ? '%PDF-1.4 binary' : 'image-bytes';
                        $contentType = $isPdf ? 'application/pdf' : 'image/jpeg';
                    }
                    $mock->append(new GuzzleResponse(200, ['Content-Type' => $contentType], $body));
                    $result = $operation();
                    $request = $history[count($history) - 1]['request'];
                    $public = in_array($name, [
                        'verify', 'publicInfo', 'sendToken', 'validateField', 'validateFields',
                    ], true)
                        || str_starts_with($name, 'signer');
                    $this->assertSame(
                        !$public && $mode === 'api_key' ? 'workspace-key' : '',
                        $request->getHeaderLine('X-Api-Key'),
                        $name
                    );
                    $this->assertSame(
                        !$public && $mode === 'oauth' ? 'Bearer oauth-token' : '',
                        $request->getHeaderLine('Authorization'),
                        $name
                    );
                    $this->assertSame('application/json', $request->getHeaderLine('Accept'));
                    $normalized = $request->withoutHeader('Authorization')->withoutHeader('X-Api-Key');
                    $wireBody = (string) $request->getBody();
                    if ($name === 'upload') {
                        $boundary = explode('boundary=', $request->getHeaderLine('Content-Type'))[1];
                        $wireBody = str_replace($boundary, 'multipart-boundary', $wireBody);
                        $normalized = $normalized->withHeader('Content-Type', 'multipart/form-data; boundary=multipart-boundary');
                    }
                    $snapshots[$mode][$name] = [
                        $request->getMethod(), (string) $request->getUri(),
                        $normalized->getHeaders(), $wireBody, $result,
                    ];
                }
            }
            $this->assertSame($snapshots['api_key'], $snapshots['oauth']);
        } finally {
            unlink($pdf);
        }
    }

    public function testEnvelopeCreationHasApiKeyAndOAuthBearerParity(): void
    {
        $payload = [
            'name' => 'Agreement',
            'signers' => [['id' => 'signer-id', 'verification_method' => 'Email']],
            'documents' => [['id' => 'document-id', 'signer_ids' => ['signer-id']]],
            'max_total_credits' => 0,
        ];
        $results = [];
        foreach ([new Configuration('key', 'account'), Configuration::forBearer('bearer', 'account')] as $config) {
            $history = [];
            $stack = HandlerStack::create(new MockHandler([
                new GuzzleResponse(200, [], '{"status":200,"data":{"id":"envelope-id","status":"open"}}'),
            ]));
            $stack->push(Middleware::history($history));
            $transport = new GuzzleHttpClient($config, null, new Client([
                'base_uri' => $config->getBaseUrl() . '/', 'handler' => $stack,
            ]));
            $client = new AssinafyClient($config, $transport);
            $results[] = $client->envelopes()->create($payload, 'envelope-attempt');
            $request = $history[0]['request'];
            self::assertSame('POST', $request->getMethod());
            self::assertSame('/v1/accounts/account/envelopes', $request->getUri()->getPath());
            self::assertSame($payload, json_decode((string) $request->getBody(), true));
            self::assertSame('envelope-attempt', $request->getHeaderLine('Idempotency-Key'));
            self::assertSame($config->isBearerAuthenticated() ? '' : 'key', $request->getHeaderLine('X-Api-Key'));
            self::assertSame(
                $config->isBearerAuthenticated() ? 'Bearer bearer' : '',
                $request->getHeaderLine('Authorization')
            );
        }
        self::assertSame(['id' => 'envelope-id', 'status' => 'open'], $results[0]);
        self::assertSame($results[0], $results[1]);
    }

    public function testGetSendsQueryStringAndParsesEnvelope(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":[{"id":"d1"}]}')]);

        $response = $client->get(
            'accounts/acc/documents',
            ['per-page' => 2, 'page' => 1],
            ['user-agent' => 'caller-override']
        );

        $this->assertSame('GET', $this->lastRequest()->getMethod());
        $this->assertSame('/v1/accounts/acc/documents', $this->lastRequest()->getUri()->getPath());
        $this->assertSame('per-page=2&page=1', $this->lastRequest()->getUri()->getQuery());
        $this->assertSame([['id' => 'd1']], $response->getData()['data']);
        $this->assertSame('key', $this->lastRequest()->getHeaderLine('X-Api-Key'));
        $this->assertSame(
            'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
            $this->lastRequest()->getHeaderLine('User-Agent')
        );
    }

    public function testExplicitBearerReplacesConfiguredApiKey(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":{"id":"u1"}}')]);

        $client->get('users/self', [], ['Authorization' => 'Bearer access-token']);

        $request = $this->lastRequest();
        $this->assertSame('Bearer access-token', $request->getHeaderLine('Authorization'));
        $this->assertFalse($request->hasHeader('X-Api-Key'));
        $this->assertSame(
            'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
            $request->getHeaderLine('User-Agent')
        );
    }

    public function testPublicAndSignerRequestsDoNotInheritWorkspaceCredentials(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
        ]);

        $client->post('embed/sessions/session-token/exchange', ['parent_origin' => 'https://app.example.com']);
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));

        $client->get('public/documents/d1');
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
        $this->assertSame(
            'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
            $this->lastRequest()->getHeaderLine('User-Agent')
        );

        $client->get('signers/self', ['signer-access-code' => 'signer-code']);
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
        $this->assertSame(
            'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
            $this->lastRequest()->getHeaderLine('User-Agent')
        );

        $client->post('verify', ['signer-access-code' => 'signer-code', 'verification-code' => '123456']);
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
        $this->assertSame(
            'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
            $this->lastRequest()->getHeaderLine('User-Agent')
        );
    }

    public function testSignerPublicAndTokenRoutesNeverInheritWorkspaceCredentials(): void
    {
        $routes = [
            ['GET', 'sign/theme'], ['GET', 'sign/logo'], ['POST', 'sign/certified-copy'],
            ['GET', 'signers/downloads/token'], ['GET', 'signers/downloads/token/pades'],
            ['POST', 'signers/downloads/token/resend'], ['POST', 'embed/sessions/token/exchange'],
            ['GET', 'sign'], ['POST', 'verify'], ['POST', 'signature'], ['GET', 'signature/initial'],
            ['GET', 'signers/self'], ['GET', 'signers/identity-verification'],
            ['POST', 'signers/identity-verification'], ['PUT', 'signers/accept-terms'],
            ['PUT', 'signers/stop-reminders'], ['PUT', 'signers/language'],
            ['PUT', 'signers/documents/sign-multiple'], ['PUT', 'signers/documents/decline-multiple'],
            ['PUT', 'documents/d/signers/confirm-data'], ['POST', 'documents/d/assignments/a'],
            ['PUT', 'documents/d/assignments/a/reject'], ['GET', 'signers/s/document'],
            ['GET', 'signers/s/documents/d/download/original'], ['GET', 'documents/hash/verify'],
            ['GET', 'public/documents/d'], ['PUT', 'public/documents/d/send-token'],
        ];
        foreach ([new Configuration('key', 'account'), Configuration::forBearer('bearer', 'account')] as $config) {
            $history = [];
            $stack = HandlerStack::create(new MockHandler(array_fill(
                0,
                count($routes) + 1,
                new GuzzleResponse(200, [], '{"status":200,"data":{}}')
            )));
            $stack->push(Middleware::history($history));
            $client = new GuzzleHttpClient($config, null, new Client([
                'base_uri' => $config->getBaseUrl() . '/', 'handler' => $stack,
            ]));
            foreach ($routes as [$method, $uri]) {
                match ($method) {
                    'GET' => $client->get($uri),
                    'PUT' => $client->put($uri),
                    default => $client->post($uri),
                };
                $request = $history[count($history) - 1]['request'];
                self::assertFalse($request->hasHeader('X-Api-Key'), "{$method} {$uri}");
                self::assertFalse($request->hasHeader('Authorization'), "{$method} {$uri}");
            }
            $client->post('documents/d/assignments/a/signers/s/embed-sessions');
            $request = $history[count($history) - 1]['request'];
            self::assertTrue($request->hasHeader($config->isBearerAuthenticated() ? 'Authorization' : 'X-Api-Key'));
        }
    }

    public function testSignerDocumentListAndSearchUseWorkspaceCredentialsWithoutAccessCode(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, ['Content-Type' => 'application/pdf'], '%PDF'),
        ]);

        $client->get('signers/s1/documents', ['page' => 1]);
        $this->assertTrue($this->lastRequest()->hasHeader('X-Api-Key'));

        $client->get('signers/s1/documents/search', ['search' => 'a']);
        $this->assertTrue($this->lastRequest()->hasHeader('X-Api-Key'));

        $client->get('signers/s1/documents', ['signer-access-code' => 'code']);
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));

        $client->get('signers/s1/documents/search', ['search' => 'a', 'signer-access-code' => 'code']);
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));

        $client->get('signers/s1/documents/d1/download/original', ['signer-access-code' => 'code']);
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
    }

    public function testSignerAccessCodeInUriQueryAlsoStripsWorkspaceCredentials(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
        ]);

        $client->get('signers/s1/documents?signer-access-code=code');
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));

        $client->get('signers/s1/documents/search?search=a&signer-access-code=code');
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
    }


    public function testSignerDocumentAndFieldValidationRoutesIsolateSignerCredentials(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
            new GuzzleResponse(200, ['Content-Type' => 'application/pdf'], '%PDF'),
            new GuzzleResponse(200, ['Content-Type' => 'image/jpeg'], 'thumbnail'),
            new GuzzleResponse(200, ['Content-Type' => 'image/jpeg'], 'page'),
            new GuzzleResponse(200, [], '{"status":200,"data":{"success":true}}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":{"success":true}}'),
        ]);

        foreach (
            [
                ['GET', 'documents/d1'],
                ['GET', 'documents/d1/download/original'],
                ['GET', 'documents/d1/thumbnail'],
                ['GET', 'documents/d1/pages/p1/download'],
                ['POST', 'accounts/acc/fields/f1/validate'],
                ['POST', 'accounts/acc/fields/validate-multiple'],
            ] as [$method, $uri]
        ) {
            $method === 'GET'
                ? $client->get($uri, ['signer-access-code' => 'signer-code'])
                : $client->post($uri, [], [], ['signer-access-code' => 'signer-code']);
            $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'), $uri);
            $this->assertFalse($this->lastRequest()->hasHeader('Authorization'), $uri);
        }

        $client->post('accounts/acc/fields/f1/validate', ['value' => 'x']);
        $this->assertSame('key', $this->lastRequest()->getHeaderLine('X-Api-Key'));

        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
        ]));
        $stack->push(Middleware::history($history));
        $config = Configuration::forBearer('bearer', 'acc', 'https://api.example.com/v1');
        $oauth = new GuzzleHttpClient($config, null, new Client([
            'base_uri' => $config->getBaseUrl() . '/', 'handler' => $stack,
        ]));
        $oauth->get('documents/d1', ['signer-access-code' => 'signer-code']);
        $this->assertFalse($history[0]['request']->hasHeader('Authorization'));
    }

    public function testOAuthTokenRequestsDoNotInheritWorkspaceCredentials(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"access_token":"fixture-token","token_type":"Bearer"}'),
            new GuzzleResponse(200, [], '{}'),
        ]);

        foreach (['oauth/token', 'oauth/revoke'] as $route) {
            $client->postRaw($route, 'client_id=fixture-client', 'application/x-www-form-urlencoded');
            $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
            $this->assertFalse($this->lastRequest()->hasHeader('Authorization'));
        }
    }

    /**
     * An OAuth access token is refused when sent as `X-Api-Key` or in the query string,
     * so userinfo must travel with the Bearer header alone even on an API-key client.
     */
    public function testUserinfoSendsOnlyTheBearerTokenOnAnApiKeyClient(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"sub":"user-id","email":"person@example.com"}'),
        ]);

        $client->get('oauth/userinfo', [], ['Authorization' => 'Bearer oauth-access-token']);

        $request = $this->lastRequest();
        $this->assertSame('Bearer oauth-access-token', $request->getHeaderLine('Authorization'));
        $this->assertFalse($request->hasHeader('X-Api-Key'));
        $this->assertSame('', $request->getUri()->getQuery());
    }

    public function testOwnerEstimateAndSignerSignWithSimilarPathsUseCorrectCredentials(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
        ]);

        $client->post('documents/d1/assignments/estimate-cost', ['signers' => []]);
        $this->assertSame('key', $this->lastRequest()->getHeaderLine('X-Api-Key'));

        $client->post(
            'documents/d1/assignments/a1',
            [],
            [],
            ['signer-access-code' => 'signer-code']
        );
        $this->assertFalse($this->lastRequest()->hasHeader('X-Api-Key'));
    }

    public function testPatchSendsJsonBodyWithContentType(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":{"name":"new.pdf"}}')]);

        $client->patch('documents/d1', ['name' => 'new.pdf']);

        $request = $this->lastRequest();
        $this->assertSame('PATCH', $request->getMethod());
        $this->assertSame('{"name":"new.pdf"}', (string) $request->getBody());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
    }

    public function testCallersCannotOverrideRequiredMediaHeaders(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":{}}'),
            new GuzzleResponse(200, [], '{"access_token":"token"}'),
        ]);

        $client->post('documents/d1/assignments', [], [
            'accept' => 'text/plain',
            'content-type' => 'text/plain',
        ]);
        $this->assertSame('application/json', $this->lastRequest()->getHeaderLine('Accept'));
        $this->assertSame('application/json', $this->lastRequest()->getHeaderLine('Content-Type'));

        $client->postRaw(
            'oauth/token',
            'grant_type=refresh_token',
            'application/x-www-form-urlencoded',
            [],
            ['ACCEPT' => 'text/plain', 'CONTENT-TYPE' => 'text/plain']
        );
        $this->assertSame('application/json', $this->lastRequest()->getHeaderLine('Accept'));
        $this->assertSame(
            'application/x-www-form-urlencoded',
            $this->lastRequest()->getHeaderLine('Content-Type')
        );
    }

    public function testDeleteSendsNoBodyByDefault(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":null}')]);

        $client->delete('documents/d1');

        $this->assertSame('', (string) $this->lastRequest()->getBody());
    }

    public function testPostAndPutSendNoBodyWhenDataIsOmitted(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":null}'),
            new GuzzleResponse(200, [], '{"status":200,"data":null}'),
        ]);

        $client->post('webhooks/history/retry');
        $post = $this->lastRequest();
        $this->assertSame('', (string) $post->getBody());
        $this->assertSame('', $post->getHeaderLine('Content-Type'));

        $client->put('webhooks/inactivate');
        $put = $this->lastRequest();
        $this->assertSame('', (string) $put->getBody());
        $this->assertSame('', $put->getHeaderLine('Content-Type'));
    }

    public function testExplicitEmptyJsonArrayIsPreserved(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":null}')]);

        $client->post('documents/d1/assignments/a1', []);

        $this->assertSame('[]', (string) $this->lastRequest()->getBody());
        $this->assertSame('application/json', $this->lastRequest()->getHeaderLine('Content-Type'));
    }

    public function testDeleteCanSendAJsonBody(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":null}')]);

        $client->delete('accounts/acc', [], [], ['force' => true]);

        $request = $this->lastRequest();
        $this->assertSame('{"force":true}', (string) $request->getBody());
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
    }

    /**
     * The base_uri must keep its trailing slash or RFC 3986 resolution drops `/v1`.
     */
    public function testRelativeUrisResolveUnderTheVersionedBasePath(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":[]}')]);

        $client->get('documents/statuses');

        $this->assertSame('/v1/documents/statuses', $this->lastRequest()->getUri()->getPath());
    }

    public function testRequestUrisCannotEscapeTheConfiguredApiBaseUrl(): void
    {
        $client = $this->client([]);

        foreach (
            [
                'https://untrusted.example/collect',
                '//untrusted.example/collect',
                '/documents/statuses',
                '../documents/statuses',
                'accounts/../users',
                '%2e%2e/documents/statuses',
            ] as $uri
        ) {
            try {
                $client->get($uri);
                $this->fail("Expected URI to be rejected: {$uri}");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('relative', $e->getMessage());
            }
        }

        $this->assertSame([], $this->transactions, 'Rejected URIs must never reach Guzzle');
    }

    public function testInjectedGuzzleClientCannotDefineDefaultAuthenticationHeaders(): void
    {
        foreach (['Authorization' => 'Bearer injected-secret', 'X-Api-Key' => 'injected-secret'] as $name => $value) {
            $guzzle = new Client([
                'base_uri' => 'https://api.example.com/v1/',
                'headers' => [$name => $value],
            ]);

            try {
                new GuzzleHttpClient(new Configuration('key', 'acc'), null, $guzzle);
                $this->fail("Expected injected {$name} header to be rejected");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('default authentication headers', $e->getMessage());
            }
        }
    }

    public function testInjectedGuzzleClientMustExposeInspectableConfiguration(): void
    {
        $client = $this->createStub(\GuzzleHttp\ClientInterface::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('concrete Client instances');

        new GuzzleHttpClient(new Configuration('key', 'acc'), null, $client);
    }

    public function testInjectedGuzzleClientMustUseConfiguredBaseUri(): void
    {
        $guzzle = new Client(['base_uri' => 'https://untrusted.example/v1/']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('base URI must match');

        new GuzzleHttpClient(new Configuration('key', 'acc'), null, $guzzle);
    }

    public function testInjectedGuzzleClientCannotDefineDefaultHttpAuthentication(): void
    {
        $guzzle = new Client([
            'base_uri' => 'https://api.example.com/v1/',
            'auth' => ['user', 'fixture-password'],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('default HTTP authentication');

        new GuzzleHttpClient(new Configuration('key', 'acc', 'https://api.example.com/v1'), null, $guzzle);
    }

    public function testSanitizedExceptionTracesDoNotRetainTransportExceptions(): void
    {
        $previousSetting = ini_set('zend.exception_ignore_args', '0');
        try {
            $failures = [
                new GuzzleResponse(401, [], '{"message":"Invalid credentials"}'),
                new ConnectException('Connection failed', new Request('GET', 'https://api.example.com/v1/signers/self')),
            ];
            foreach ($failures as $failure) {
                try {
                    $this->client([$failure])->get('signers/self', ['signer-access-code' => 'fixture-secret']);
                    $this->fail('Expected a transport failure');
                } catch (ApiException | NetworkException $exception) {
                    $previous = $exception->getPrevious();
                    $this->assertNotNull($previous);
                    foreach ($previous->getTrace() as $frame) {
                        foreach ($frame['args'] ?? [] as $argument) {
                            $this->assertNotInstanceOf(\GuzzleHttp\Exception\GuzzleException::class, $argument);
                        }
                    }
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previousSetting);
        }
    }

    public function testGetAndRawPostKeepAQueryStringWrittenIntoTheUri(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
        ]);
        $client->get('documents?page=2');
        self::assertSame('page=2', $this->lastRequest()->getUri()->getQuery());
        $client->get('documents', ['page' => 3]);
        self::assertSame('page=3', $this->lastRequest()->getUri()->getQuery());
        $client->postRaw('signature?type=initial', 'png-bytes', 'image/png');
        self::assertSame('type=initial', $this->lastRequest()->getUri()->getQuery());
    }

    public function testSignerDocumentListingKeepsTheAccessCodeOutOfExceptionTraces(): void
    {
        $previousSetting = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['list', 'search'] as $operation) {
                $config = new Configuration('key', 'account');
                $transport = new GuzzleHttpClient($config, null, new Client([
                    'base_uri' => $config->getBaseUrl() . '/',
                    'handler' => HandlerStack::create(new MockHandler([
                        new GuzzleResponse(410, [], '{"status":410,"message":"Closed"}'),
                    ])),
                ]));
                $documents = (new \Assinafy\SDK\AssinafyClient($config, $transport))->signerDocuments();
                try {
                    $operation === 'list'
                        ? $documents->list('signer-id', 'trace-secret-code')
                        : $documents->search('signer-id', 'trace-secret-code', 'agreement');
                    self::fail('Expected the closed access code to be refused');
                } catch (ApiException $exception) {
                    $leaks = 0;
                    foreach ($exception->getTrace() as $frame) {
                        foreach ($frame['args'] ?? [] as $argument) {
                            $leaks += (int) ($argument === 'trace-secret-code'
                                || (is_array($argument) && in_array('trace-secret-code', $argument, true)));
                        }
                    }
                    self::assertSame(0, $leaks, "{$operation} exposed the access code in a trace argument");
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previousSetting);
        }
    }

    public function testTokenPathsAreAbsentFromTransportExceptionTraces(): void
    {
        $previousSetting = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['embed/sessions/path-secret/exchange', 'signers/downloads/path-secret'] as $uri) {
                try {
                    $client = $this->client([new GuzzleResponse(410, [], '{"message":"Expired token"}')]);
                    str_starts_with($uri, 'embed/') ? $client->post($uri) : $client->get($uri);
                    self::fail('Expected token expiration');
                } catch (ApiException $exception) {
                    self::assertStringNotContainsString('path-secret', $exception->getTraceAsString());
                    self::assertNotNull($exception->getPrevious());
                    self::assertStringNotContainsString('path-secret', $exception->getPrevious()->getTraceAsString());
                    foreach ([$exception, $exception->getPrevious()] as $cause) {
                        foreach ($cause->getTrace() as $frame) {
                            foreach ($frame['args'] ?? [] as $argument) {
                                if (is_string($argument)) {
                                    self::assertStringNotContainsString('path-secret', $argument);
                                }
                            }
                        }
                    }
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previousSetting);
        }
    }

    public function testInjectedGuzzleClientKeepsTheApiVersionForAnyTrailingSlash(): void
    {
        foreach (['', '/', '//'] as $slash) {
            $guzzle = new Client([
                'base_uri' => 'https://api.example.com/v1' . $slash,
                'handler' => new MockHandler([new GuzzleResponse(200, [], '{"status":200,"data":[]}')]),
                'on_stats' => static function (\GuzzleHttp\TransferStats $stats) use (&$path): void {
                    $path = $stats->getEffectiveUri()->getPath();
                },
            ]);
            $config = new Configuration('key', 'acc', 'https://api.example.com/v1');
            (new GuzzleHttpClient($config, null, $guzzle))->get('documents/statuses');
            $this->assertSame('/v1/documents/statuses', $path);
        }
    }

    public function testInjectedGuzzleClientAcceptsEquivalentBaseUriCasing(): void
    {
        $guzzle = new Client([
            'base_uri' => 'https://api.example.com/v1/',
            'handler' => new MockHandler([
                new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
            ]),
        ]);
        $client = new GuzzleHttpClient(
            new Configuration('key', 'acc', 'HTTPS://API.EXAMPLE.COM/v1'),
            null,
            $guzzle
        );

        $this->assertSame(200, $client->get('documents/statuses')->getStatusCode());
    }

    public function testInjectedGuzzleClientCannotFollowRedirectsWithApiKey(): void
    {
        $client = $this->client([
            new GuzzleResponse(302, ['Location' => 'https://untrusted.example/collect']),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}'),
        ]);

        try {
            $client->get('documents/statuses');
            $this->fail('A redirect response must not be followed or treated as success');
        } catch (ApiException $e) {
            $this->assertSame(302, $e->getStatusCode());
        }

        $this->assertCount(1, $this->transactions, 'The redirect target must never receive a request');
        $this->assertSame('key', $this->lastRequest()->getHeaderLine('X-Api-Key'));
        $this->assertSame('api.example.com', $this->lastRequest()->getUri()->getHost());
    }

    public function testPaginationHeadersSurviveOntoTheResponse(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, ['X-Pagination-Total-Count' => '17'], '{"status":200,"data":[]}'),
        ]);

        $response = $client->get('accounts/acc/documents');

        $this->assertSame(['17'], $response->getHeaders()['X-Pagination-Total-Count']);
    }

    public function testHttpErrorBecomesApiException(): void
    {
        $client = $this->client([
            new GuzzleResponse(
                404,
                ['X-Request-Id' => 'request-123', 'Retry-After' => '5'],
                '{"status":404,"data":null,"message":"Documento não encontrado."}'
            ),
        ]);

        try {
            $client->get('documents/nope');
            $this->fail('Expected an API exception');
        } catch (ApiException $e) {
            $this->assertSame(404, $e->getStatusCode());
            $this->assertSame('request-123', $e->getResponseHeaderLine('x-request-id'));
            $this->assertSame('5', $e->getResponseHeaderLine('Retry-After'));
            $this->assertNotNull($e->getPrevious());
        }
    }

    public function testRateLimitedResponseExposesRetryAfterAndWindow(): void
    {
        $client = $this->client([
            new GuzzleResponse(
                429,
                [
                    'Retry-After' => '30',
                    'X-Rate-Limit-Limit' => '120',
                    'X-Rate-Limit-Remaining' => '0',
                    'X-Rate-Limit-Reset' => '30',
                ],
                '{"status":429,"data":null,"message":"Too Many Requests"}'
            ),
        ]);

        try {
            $client->get('documents/d1');
            $this->fail('Expected an API exception');
        } catch (ApiException $e) {
            $this->assertTrue($e->isRateLimited());
            $this->assertSame(30, $e->getRetryAfter());
            $this->assertSame(['limit' => 120, 'remaining' => 0, 'reset' => 30], $e->getRateLimit());
        }
    }

    public function testConnectionFailureBecomesNetworkException(): void
    {
        $client = $this->client([new ConnectException('timeout', new Request('GET', 'documents'))]);

        $this->expectException(NetworkException::class);
        $client->get('documents');
    }

    public function testResponseBearingTransferFailureRemainsNetworkException(): void
    {
        $failure = RequestException::create(
            new Request('GET', 'documents'),
            new GuzzleResponse(200, [], '{"status":200,"data":[]}')
        );
        $client = $this->client([$failure]);

        $this->expectException(NetworkException::class);
        $client->get('documents');
    }

    public function testRequestFailureWithoutResponseBecomesNetworkException(): void
    {
        $client = $this->client([
            new RequestException('request body failed', new Request('GET', 'documents')),
        ]);

        $this->expectException(NetworkException::class);
        $client->get('documents');
    }

    public function testSuccessfulMalformedJsonResponseBecomesNetworkException(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], '{"truncated":'),
        ]);

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('invalid JSON response');

        $client->get('documents/d1');
    }

    public function testSuccessfulHtmlResponseBecomesNetworkException(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, ['Content-Type' => 'text/html'], '<h1>proxy error</h1>'),
        ]);

        $this->expectException(NetworkException::class);
        $client->get('documents/d1');
    }

    public function testSuccessfulMalformedDataEnvelopeBecomesNetworkException(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, ['Content-Type' => 'application/json'], '{"status":200,"data":"wrong"}'),
        ]);

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('invalid data envelope');

        $client->get('documents/d1');
    }

    public function testSuccessfulHttpResponseWithErrorEnvelopeBecomesApiException(): void
    {
        $client = $this->client([
            new GuzzleResponse(
                200,
                ['X-Request-Id' => 'envelope-request'],
                '{"status":422,"message":"Validation failed","data":[]}'
            ),
        ]);

        try {
            $client->get('documents/d1');
            $this->fail('Expected an API exception');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertSame('Validation failed', $e->getMessage());
            $this->assertSame('envelope-request', $e->getResponseHeaderLine('X-Request-Id'));
        }
    }

    public function testStatusOnlyErrorEnvelopeBecomesApiException(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":422}')]);

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(422);

        $client->get('documents/d1');
    }

    public function testSuccessfulHttpResponseRejectsMalformedEnvelopeStatus(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, [], '{"status":"ok","message":"wrong type","data":[]}'),
        ]);

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('invalid response envelope status');

        $client->get('documents/d1');
    }

    public function testDocumentedBinaryResponseContentTypeIsAccepted(): void
    {
        $client = $this->client([
            new GuzzleResponse(200, ['Content-Type' => 'application/pdf'], '%PDF-binary'),
        ]);

        $this->assertSame('%PDF-binary', $client->get('documents/d1/download/original')->getBody());
    }

    public function testUploadFileRejectsAMissingFile(): void
    {
        $client = $this->client([]);

        $this->expectException(\InvalidArgumentException::class);
        $client->uploadFile('accounts/acc/documents', '/no/such/file.pdf');
    }

    public function testUploadFileSendsMultipartWithABoundary(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'up');
        $this->assertIsString($temporaryPath);
        $pdf = $temporaryPath . '.pdf';
        rename($temporaryPath, $pdf);
        file_put_contents($pdf, '%PDF-1.4 fixture');

        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":{"id":"d1"}}')]);

        try {
            $client->uploadFile('accounts/acc/documents', $pdf);

            $contentType = $this->lastRequest()->getHeaderLine('Content-Type');
            $this->assertStringStartsWith('multipart/form-data', $contentType);
            $this->assertStringContainsString('boundary=', $contentType, 'Boundary must not be stripped');
            $this->assertStringContainsString('name="file"', (string) $this->lastRequest()->getBody());
            $this->assertSame(
                'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
                $this->lastRequest()->getHeaderLine('User-Agent')
            );
        } finally {
            @unlink($pdf);
        }
    }

    public function testUploadFileClosesItsHandleWhenMultipartEncodingFails(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'up');
        $this->assertIsString($temporaryPath);
        $pdf = $temporaryPath . '.pdf';
        rename($temporaryPath, $pdf);
        file_put_contents($pdf, "%PDF-1.4\n%%EOF\n");
        $client = $this->client([]);
        $streamsBefore = count(get_resources('stream'));

        try {
            $client->uploadFile('accounts/acc/documents', $pdf, ['invalid_json' => [NAN]]);
            $this->fail('Expected JSON encoding to fail');
        } catch (\JsonException) {
            $this->assertCount($streamsBefore, get_resources('stream'));
        } finally {
            @unlink($pdf);
        }
    }

    public function testDebugDumpDoesNotExposeConfiguredCredentials(): void
    {
        $secret = 'debug-dump-api-secret';
        $client = new GuzzleHttpClient(new Configuration($secret, 'debug-account'));

        ob_start();
        var_dump($client);
        $dump = (string) ob_get_clean();

        $this->assertStringNotContainsString($secret, $dump);
        $this->assertStringNotContainsString('debug-account', $dump);
    }

    public function testPostRawSendsBodyVerbatimWithCustomContentType(): void
    {
        $client = $this->client([new GuzzleResponse(200, [], '{"status":200,"data":null}')]);

        $client->postRaw('signature', "\x89PNG-bytes", 'image/png', ['signer-access-code' => 'abc']);

        $request = $this->lastRequest();
        $this->assertSame("\x89PNG-bytes", (string) $request->getBody());
        $this->assertSame('image/png', $request->getHeaderLine('Content-Type'));
        $this->assertSame('signer-access-code=abc', $request->getUri()->getQuery());
        $this->assertSame(
            'Assinafy-PHP-SDK/v' . Configuration::SDK_VERSION,
            $request->getHeaderLine('User-Agent')
        );
    }

    /**
     * The client must never log credentials: debug output records structure and byte counts
     * only, so passwords, bearer tokens, access tokens, signing-URL access codes and personal
     * data never reach the host application's logs.
     */
    public function testDebugLogsNeverContainCredentialsOrPii(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var array<int, string> */
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = $message . ' ' . json_encode($context);
            }
        };

        $client = $this->client(
            [new GuzzleResponse(
                200,
                [],
                '{"status":200,"data":{"access_token":"jwt-secret-value",'
                . '"email":"response-pii@example.com",'
                . '"signing_urls":[{"url":"https://app.example/sign?signer-access-code=url-secret-value"}]}}'
            )],
            $logger
        );

        $client->post('accounts/account/signers', ['email' => 'request-pii@example.com', 'password' => 'hunter2'], [
            'Authorization' => 'Bearer bearer-secret-value',
        ]);

        $log = implode("\n", $logger->lines);

        $this->assertNotSame('', $log, 'Debug logging must still happen');
        $this->assertStringNotContainsString('hunter2', $log, 'Password leaked into logs');
        $this->assertStringNotContainsString('bearer-secret-value', $log, 'Bearer token leaked into logs');
        $this->assertStringNotContainsString('jwt-secret-value', $log, 'Response access_token leaked into logs');
        $this->assertStringNotContainsString('url-secret-value', $log, 'Signing URL access code leaked into logs');
        $this->assertStringNotContainsString('request-pii@example.com', $log, 'Request PII leaked into logs');
        $this->assertStringNotContainsString('response-pii@example.com', $log, 'Response PII leaked into logs');
        $this->assertStringContainsString('json_keys', $log, 'Structural request context should remain useful');
    }

    public function testRequestExceptionLogsNeverContainSignerAccessCodes(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, $message, array $context = []): void
            {
                $this->lines[] = (string) $message . ' ' . json_encode($context);
            }
        };
        $secret = 'signer-secret-that-must-never-be-logged';
        $client = $this->client([
            new GuzzleResponse(401, [], '{"status":401,"message":"Invalid credentials"}'),
        ], $logger);

        try {
            $client->get('signers/self', ['signer-access-code' => $secret]);
            $this->fail('Expected the 401 response to throw');
        } catch (ApiException $e) {
            $this->assertSame(401, $e->getStatusCode());
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertNotNull($e->getPrevious());
            $this->assertStringNotContainsString($secret, $e->getPrevious()->getMessage());
            $this->assertNotInstanceOf(\GuzzleHttp\Exception\RequestException::class, $e->getPrevious());
        }

        $this->assertStringNotContainsString($secret, implode("\n", $logger->lines));
    }
}
