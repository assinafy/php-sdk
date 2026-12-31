<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\NetworkException;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Http\HttpClientInterface;
use Assinafy\SDK\Http\Response;
use Assinafy\SDK\Resources\AssignmentResource;
use Assinafy\SDK\Resources\DocumentResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private DocumentResource $documents;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $config = new Configuration('key', 'acc');
        $this->documents = new DocumentResource($this->http, $config);
    }

    public function testDocumentTagsSupportUsageExpansion(): void
    {
        $expand = 'templates_count,default_for_templates_count';
        $this->http->queueJson(200, [])->queueJson(200, [])->queueJson(200, []);
        $this->documents->listTags('doc', $expand);
        $this->documents->appendTags('doc', ['Legal'], $expand);
        $this->documents->replaceTags('doc', ['Legal'], $expand);
        foreach ($this->http->calls as $call) {
            self::assertSame(['expand' => $expand], $call['query']);
            self::assertArrayNotHasKey('expand', $call['body'] ?? []);
        }
    }

    public function testWatchersAreReplacedClearedAndReadAsLists(): void
    {
        $http = new FakeHttpClient();
        $documents = new DocumentResource($http, new Configuration('key', 'account'));
        $watchers = [['id' => 'signer', 'email' => 'observer@example.com']];
        $http->queueJson(200, $watchers);
        self::assertSame($watchers, $documents->setWatchers('doc/id', [2 => 'signer', 5 => 'signer']));
        self::assertSame(['watcher_ids' => ['signer']], $http->lastCall()['body']);
        self::assertSame('documents/doc%2Fid/watchers', $http->lastCall()['uri']);
        $http->queueJson(200, []);
        self::assertSame([], $documents->setWatchers('doc/id', []));
        self::assertSame(['watcher_ids' => []], $http->lastCall()['body']);
        $http->queueJson(200, []);
        self::assertSame([], $documents->watchers('doc/id'));
        self::assertSame('GET', $http->lastCall()['method']);
        foreach ([[''], [null], range(1, 11), array_map('strval', range(1, 11))] as $invalid) {
            $before = count($http->calls);
            try {
                $documents->setWatchers('doc', $invalid);
                self::fail('Invalid watchers accepted');
            } catch (ValidationException) {
                self::assertCount($before, $http->calls);
            }
        }
    }

    public function testGetCanExpandEnvelopeWithoutChangingDefaultRequest(): void
    {
        $this->http->queueJson(200, ['id' => 'doc', 'envelope_id' => 'env']);
        $result = $this->documents->get('doc', 'envelope_id,envelope');
        $this->assertSame('env', $result['envelope_id']);
        $this->assertSame(['expand' => 'envelope_id,envelope'], $this->http->lastCall()['query']);
    }

    public function testTemplateCreationSupportsEmailEmbeddedCeilingAndIdempotency(): void
    {
        $this->http->queueJson(200, ['id' => 'doc']);
        $signers = [['role_id' => 'role', 'email' => 'signer@example.com', 'name' => 'Example Signer',
            'embedded' => true]];
        $this->documents->createFromTemplate('template', $signers, [
            'max_total_credits' => 0.5, 'require_signature_image' => true, 'hide_signers' => true,
        ], 'request-1');
        $call = $this->http->lastCall();
        $this->assertSame(['Idempotency-Key' => 'request-1'], $call['headers']);
        $this->assertSame([
            'signers' => $signers, 'max_total_credits' => 0.5, 'require_signature_image' => true,
            'hide_signers' => true,
        ], $call['body']);
    }

    public function testTemplateCreationRejectsInvalidEmailWithoutIdBeforeNetwork(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->createFromTemplate('template', [['role_id' => 'role', 'email' => 'invalid']]);
    }

    public function testUploadHitsAccountScopedPathWithFileOnly(): void
    {
        $pdf = $this->writeFixturePdf();

        $this->http->queueJson(201, ['id' => 'doc1', 'status' => 'uploaded']);

        try {
            $result = $this->documents->upload($pdf);

            $call = $this->http->lastCall();
            $this->assertSame('UPLOAD', $call['method']);
            $this->assertSame('accounts/acc/documents', $call['uri']);
            $this->assertSame($pdf, $call['file_path']);
            $this->assertSame([], $call['body'], 'No extra multipart fields beyond `file` are sent');
            $this->assertSame('doc1', $result['id']);
        } finally {
            @unlink($pdf);
        }
    }

    public function testUploadRejectsNonPdf(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn');
        $this->assertIsString($temporaryPath);
        $tmp = $temporaryPath . '.txt';
        rename($temporaryPath, $tmp);
        file_put_contents($tmp, 'hello');

        $this->expectException(ValidationException::class);
        try {
            $this->documents->upload($tmp);
        } finally {
            @unlink($tmp);
        }
    }

    public function testUploadAcceptsWordAndOpenDocumentFilesButNotEmptyOnes(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn');
        $this->assertIsString($temporaryPath);
        $docx = $temporaryPath . '.DOCX';
        rename($temporaryPath, $docx);

        try {
            file_put_contents($docx, "PK\x03\x04 word document");
            DocumentResource::assertUploadable($docx);

            file_put_contents($docx, '');
            $this->expectException(ValidationException::class);
            $this->expectExceptionMessage('File is empty');
            DocumentResource::assertUploadable($docx);
        } finally {
            @unlink($docx);
        }
    }

    public function testUploadRejectsTextRenamedAsPdf(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn');
        $this->assertIsString($temporaryPath);
        $pdf = $temporaryPath . '.pdf';
        rename($temporaryPath, $pdf);
        file_put_contents($pdf, 'plain text');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('valid PDF');
        try {
            $this->documents->upload($pdf);
        } finally {
            @unlink($pdf);
        }
    }

    public function testUploadRejectsPdfWithoutEndMarker(): void
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn');
        $this->assertIsString($temporaryPath);
        $pdf = $temporaryPath . '.pdf';
        rename($temporaryPath, $pdf);
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj\n");

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('valid PDF');
        try {
            $this->documents->upload($pdf);
        } finally {
            @unlink($pdf);
        }
    }

    public function testUploadRejectsPdfLargerThanApiLimit(): void
    {
        $pdf = $this->writeSparsePdf((25 * 1024 * 1024) + 1);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('25 MB');
        try {
            DocumentResource::assertUploadable($pdf);
        } finally {
            @unlink($pdf);
        }
    }

    public function testUploadAcceptsPdfAtApiLimit(): void
    {
        $pdf = $this->writeSparsePdf(25 * 1024 * 1024);

        try {
            DocumentResource::assertUploadable($pdf);
            $this->addToAssertionCount(1);
        } finally {
            @unlink($pdf);
        }
    }

    public function testUploadRejectsMissingFile(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->upload('/no/such/file.pdf');
    }

    public function testWhitespaceOnlyPathIdentifierIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->get('   ');
    }

    public function testListUsesHyphenatedPerPage(): void
    {
        $this->http->queueJson(200, []);

        $this->documents->list(2, 50, ['status' => 'pending_signature']);

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('accounts/acc/documents', $call['uri']);
        $this->assertSame(
            ['page' => 2, 'per-page' => 50, 'status' => 'pending_signature'],
            $call['query']
        );
    }

    public function testGetUnwrapsDataEnvelope(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1', 'status' => 'metadata_ready']);

        $doc = $this->documents->get('doc1');

        $this->assertSame('documents/doc1', $this->http->lastCall()['uri']);
        $this->assertSame('metadata_ready', $doc['status']);
    }

    public function testDownloadHitsArtifactPath(): void
    {
        $this->http->queueRaw(200, 'PDFDATA');

        $body = $this->documents->download('doc1', DocumentResource::ARTIFACT_ORIGINAL);

        $this->assertSame('PDFDATA', $body);
        $this->assertSame('documents/doc1/download/original', $this->http->lastCall()['uri']);
    }

    public function testDownloadAcceptsPadesArtifact(): void
    {
        $this->http->queueRaw(200, 'PDFDATA');

        $this->documents->download('doc1', DocumentResource::ARTIFACT_PADES);

        $this->assertSame('documents/doc1/download/pades', $this->http->lastCall()['uri']);
    }

    public function testDownloadRejectsUnknownArtifact(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->download('doc1', 'frobnicated');
    }

    public function testThumbnailAndPageDownloadPaths(): void
    {
        $this->http->queueRaw(200, 'JPGDATA');
        $this->documents->downloadThumbnail('doc1');
        $this->assertSame('documents/doc1/thumbnail', $this->http->lastCall()['uri']);

        $this->http->queueRaw(200, 'JPGDATA');
        $this->documents->downloadPage('doc1', 'p1');
        $this->assertSame('documents/doc1/pages/p1/download', $this->http->lastCall()['uri']);
    }

    public function testActivitiesAndStatusesAndVerify(): void
    {
        $this->http->queueJson(200, [['event' => 'created']]);
        $this->documents->activities('doc1');
        $this->assertSame('documents/doc1/activities', $this->http->lastCall()['uri']);

        $this->http->queueJson(200, [['code' => 'uploaded', 'deletable' => false]]);
        $this->documents->statuses();
        $this->assertSame('documents/statuses', $this->http->lastCall()['uri']);

        $this->http->queueJson(200, ['is_valid' => true, 'agreement_code' => 'AGREEMENT-CODE']);
        $verification = $this->documents->verify('HASH');
        $this->assertSame('documents/HASH/verify', $this->http->lastCall()['uri']);
        $this->assertSame('AGREEMENT-CODE', $verification['agreement_code']);
    }

    public function testSignedRendersForwardArtifactAndReturnBytes(): void
    {
        $this->http->queueRaw(200, 'SIGNED-THUMB')->queueRaw(200, 'SIGNED-PAGE');
        $this->assertSame('SIGNED-THUMB', $this->documents->downloadThumbnail('doc1', 'certificated'));
        $this->assertSame(['artifact' => 'certificated'], $this->http->lastCall()['query']);
        $this->assertSame('SIGNED-PAGE', $this->documents->downloadPage('doc1', 'p1', 'certificated'));
        $this->assertSame(['artifact' => 'certificated'], $this->http->lastCall()['query']);
    }

    public function testActivityPagesRetainMetadataAndLegacyReturnShape(): void
    {
        $events = [['id' => 21, 'event' => 'document_uploaded']];
        $headers = [
            'X-Pagination-Current-Page' => ['2'], 'X-Pagination-Page-Count' => ['2'],
            'X-Pagination-Per-Page' => ['20'], 'X-Pagination-Total-Count' => ['21'],
        ];
        $this->http->queueJson(200, $events, $headers)->queueJson(200, $events, $headers);
        $result = $this->documents->activitiesPage('doc/1', 2, 20, 'id');
        $this->assertSame($events, $result['data']);
        $this->assertSame([
            'current_page' => 2, 'page_count' => 2, 'per_page' => 20, 'total_count' => 21,
        ], $result['pagination']);
        $this->assertSame('documents/doc%2F1/activities', $this->http->lastCall()['uri']);
        $this->assertSame(['page' => 2, 'per-page' => 20, 'sort' => 'id'], $this->http->lastCall()['query']);
        $this->assertSame($events, $this->documents->activities('doc/1', 2, 20, 'id'));
        $this->http->queueJson(200, []);
        $this->assertSame([], $this->documents->activities('doc1', 99));
    }

    public function testActivityPagesRejectInvalidPaginationAndSortBeforeNetwork(): void
    {
        foreach ([[0, 20, '-id'], [1, 0, '-id'], [1, 20, 'name']] as [$page, $perPage, $sort]) {
            try {
                $this->documents->activitiesPage('doc1', $page, $perPage, $sort);
                $this->fail('Expected validation failure');
            } catch (ValidationException) {
                $this->assertSame([], $this->http->calls);
            }
        }
    }

    public function testPublicInfoAndSendToken(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1', 'name' => 'x.pdf']);
        $this->documents->publicInfo('doc1');
        $this->assertSame('public/documents/doc1', $this->http->lastCall()['uri']);

        $this->http->queueJson(200, ['channel' => 'email']);
        $this->documents->sendToken('doc1', 'a@example.com');

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('public/documents/doc1/send-token', $call['uri']);
        $this->assertSame(['recipient' => 'a@example.com', 'channel' => 'email'], $call['body']);
    }

    /**
     * `email` is the only send-token channel, and the guard is deliberate.
     *
     * Live-verified: `whatsapp` draws `400 "Canal inválido"` from the API — the same error a
     * nonsense channel gets — despite the published prose claiming "email/WhatsApp". Lowercase
     * `sms` passes the API's channel check but can never succeed, because it needs an SMS signer
     * entry and neither `verification_method` nor `notification_methods` accepts SMS. Rejecting
     * both locally saves a round trip that could only ever fail.
     *
     */
    #[DataProvider('unsupportedSendTokenChannels')]
    public function testSendTokenRejectsUnsupportedChannel(string $channel): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->sendToken('doc1', 'a@example.com', $channel);
    }

    /** @return array<string, array{0: string}> */
    public static function unsupportedSendTokenChannels(): array
    {
        return [
            'whatsapp — API answers 400 Canal inválido' => ['whatsapp'],
            'sms — recognised by the API but unreachable' => ['sms'],
            'uppercase EMAIL — the API enum is case-sensitive' => ['EMAIL'],
            'nonsense' => ['carrier-pigeon'],
        ];
    }

    public function testDelete(): void
    {
        $this->http->queueJson(200, []);
        $this->assertSame(['status' => 200, 'message' => '', 'data' => []], $this->documents->delete('doc1'));

        $call = $this->http->lastCall();
        $this->assertSame('DELETE', $call['method']);
        $this->assertSame('documents/doc1', $call['uri']);
        $this->assertSame([], $call['query']);

        $this->http->queueJson(200, []);
        $this->documents->delete('doc1', true);
        $this->assertSame(['unassigned_only' => 'true'], $this->http->lastCall()['query']);
    }

    public function testActivitiesAcceptEventOrdering(): void
    {
        foreach (['event', '-event'] as $sort) {
            $this->http->queueJson(200, []);
            $this->documents->activitiesPage('doc1', 1, 20, $sort);
            $this->assertSame($sort, $this->http->lastCall()['query']['sort']);
        }
    }

    public function testCancelKeepsTheDocumentAndUnwrapsIt(): void
    {
        $this->http->queueJson(200, ['id' => 'doc/1', 'status' => DocumentResource::STATUS_REJECTED_BY_USER]);

        $result = $this->documents->cancel('doc/1');

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('documents/doc%2F1/cancel', $call['uri']);
        $this->assertNull($call['body']);
        $this->assertSame(DocumentResource::STATUS_REJECTED_BY_USER, $result['status']);

        $this->expectException(ValidationException::class);
        $this->documents->cancel(' ');
    }

    public function testCreateFromTemplateAndEstimate(): void
    {
        $this->http->queueJson(201, ['id' => 'newdoc']);
        $this->documents->createFromTemplate('tmpl1', [['role_id' => 'r', 'id' => 's']], ['name' => 'X']);

        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertSame('accounts/acc/templates/tmpl1/documents', $call['uri']);
        $this->assertSame([
            'signers' => [['role_id' => 'r', 'id' => 's']],
            'name' => 'X',
        ], $call['body']);

        $this->http->queueJson(200, ['total_credits' => 1]);
        $this->documents->estimateCostFromTemplate('tmpl1', [['role_id' => 'r']]);
        $this->assertSame('accounts/acc/templates/tmpl1/documents/estimate-cost', $this->http->lastCall()['uri']);
    }

    public function testBiometricTemplateSignersArePreserved(): void
    {
        $signer = [
            'role_id' => 'role-id', 'id' => 'signer-id',
            'verification_method' => 'IdDocumentFaceMatchBasic', 'notification_methods' => ['Whatsapp'],
        ];
        $this->http->queueJson(200, ['id' => 'document-id'])->queueJson(200, ['total_credits' => 1]);

        $this->documents->createFromTemplate('template-id', [$signer]);
        $this->assertSame([$signer], $this->http->lastCall()['body']['signers']);
        unset($signer['id']);
        $this->documents->estimateCostFromTemplate('template-id', [$signer]);
        $this->assertSame([$signer], $this->http->lastCall()['body']['signers']);
    }

    public function testIsFullySignedAndProgress(): void
    {
        $this->http->queueJson(200, [
            'id' => 'doc1',
            'status' => DocumentResource::STATUS_CERTIFICATED,
            'assignment' => null,
        ]);
        $this->assertTrue($this->documents->isFullySigned('doc1'));

        $this->http->queueJson(200, [
            'id' => 'doc1',
            'status' => DocumentResource::STATUS_PENDING_SIGNATURE,
            'assignment' => [
                'signers' => [
                    ['id' => 's1', 'full_name' => 'A'],
                    ['id' => 's2', 'full_name' => 'B'],
                ],
                'items' => [
                    ['signer' => ['id' => 's1'], 'completed' => true],
                    ['signer' => ['id' => 's2'], 'completed' => false],
                ],
            ],
        ]);
        $progress = $this->documents->getSigningProgress('doc1');
        $this->assertSame(1, $progress['signed']);
        $this->assertSame(2, $progress['total']);
        $this->assertSame(1, $progress['pending']);
        $this->assertSame(50.0, $progress['percentage']);

        $this->http->queueJson(200, [
            'id' => 'doc1',
            'status' => DocumentResource::STATUS_READY,
            'assignment' => [
                'signers' => [['id' => 's1'], ['id' => 's2']],
                'items' => [],
            ],
        ]);
        $progress = $this->documents->getSigningProgress('doc1');
        $this->assertSame(2, $progress['signed']);
        $this->assertSame(0, $progress['pending']);
        $this->assertSame(100.0, $progress['percentage']);
    }

    public function testMalformedSuccessfulDataEnvelopeIsRejected(): void
    {
        $this->http->queueRaw(200, '{"status":200,"data":"wrong"}');

        $this->expectException(NetworkException::class);
        $this->documents->get('doc1');
    }

    public function testCompletedSignaturesCanWaitForIdentityReview(): void
    {
        $document = [
            'id' => 'doc1',
            'status' => 'PENDING_IDENTITY_REVIEW',
            'assignment' => ['signers' => [['id' => 's1'], ['id' => 's2']], 'items' => []],
        ];
        $this->http->queueJson(200, $document)->queueJson(200, $document)->queueJson(200, $document);

        $this->assertTrue($this->documents->isFullySigned('doc1'));
        $this->assertSame([
            'signed' => 2, 'total' => 2, 'pending' => 0, 'percentage' => 100.0,
        ], $this->documents->getSigningProgress('doc1'));
        $this->assertSame($document, $this->documents->waitUntilReady('doc1', 1, 1));
    }

    public function testWaitUntilReadyReturnsWhenReady(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1', 'status' => DocumentResource::STATUS_METADATA_READY]);

        $result = $this->documents->waitUntilReady('doc1', 5, 1);

        $this->assertSame(DocumentResource::STATUS_METADATA_READY, $result['status']);
    }

    public function testWaitUntilReadyThrowsOnFailure(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1', 'status' => DocumentResource::STATUS_FAILED]);

        try {
            $this->documents->waitUntilReady('doc1', 5, 1);
            self::fail('A failed document must stop the wait');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(DocumentResource::STATUS_FAILED, $e->getMessage());
            $this->assertCount(1, $this->http->calls);
        }
    }

    public function testWaitUntilReadyAcceptsAReadyResponseArrivingAtTheDeadline(): void
    {
        $body = json_encode([
            'status' => 200,
            'message' => '',
            'data' => ['id' => 'doc1', 'status' => DocumentResource::STATUS_METADATA_READY],
        ]);
        $this->assertIsString($body);
        $response = new Response(200, [], $body);

        $http = $this->createStub(HttpClientInterface::class);
        $http->method('get')->willReturnCallback(static function () use ($response): Response {
            usleep(1_100_000);

            return $response;
        });

        $documents = new DocumentResource($http, new Configuration('key', 'acc'));

        $result = $documents->waitUntilReady('doc1', 1, 1);

        $this->assertSame(DocumentResource::STATUS_METADATA_READY, $result['status']);
    }

    public function testReadinessComparisonsAreCaseInsensitive(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1', 'status' => 'METADATA_READY']);
        $result = $this->documents->waitUntilReady('doc1', 5, 1);
        $this->assertSame('METADATA_READY', $result['status']);

        $this->http->queueJson(200, ['id' => 'doc1', 'status' => 'Ready', 'assignment' => null]);
        $this->assertTrue($this->documents->isFullySigned('doc1'));

        $this->http->queueJson(200, [
            'id' => 'doc1',
            'status' => 'Certificated',
            'assignment' => [
                'signers' => [['id' => 's1'], ['id' => 's2']],
                'items' => [],
            ],
        ]);
        $progress = $this->documents->getSigningProgress('doc1');
        $this->assertSame(2, $progress['signed']);
        $this->assertSame(100.0, $progress['percentage']);
    }

    public function testDocumentTagsLifecyclePaths(): void
    {
        $this->http->queueJson(200, [['id' => 't1', 'name' => 'Contracts']]);
        $this->documents->listTags('doc1');
        $list = $this->http->lastCall();
        $this->assertSame('GET', $list['method']);
        $this->assertSame('accounts/acc/documents/doc1/tags', $list['uri']);

        $this->http->queueJson(200, []);
        $this->documents->appendTags('doc1', ['Urgent']);
        $append = $this->http->lastCall();
        $this->assertSame('POST', $append['method']);
        $this->assertSame('accounts/acc/documents/doc1/tags', $append['uri']);
        $this->assertSame(['tags' => ['Urgent']], $append['body']);

        $this->http->queueJson(200, []);
        $this->documents->replaceTags('doc1', ['A', 'B']);
        $replace = $this->http->lastCall();
        $this->assertSame('PUT', $replace['method']);
        $this->assertSame(['tags' => ['A', 'B']], $replace['body']);

        $this->http->queueJson(200, ['detached' => true]);
        $this->documents->detachTag('doc1', 't1');
        $detach = $this->http->lastCall();
        $this->assertSame('DELETE', $detach['method']);
        $this->assertSame('accounts/acc/documents/doc1/tags/t1', $detach['uri']);
    }

    public function testTemplateSignerListsAreReindexedForJson(): void
    {
        $signers = [4 => [
            'role_id' => 'r1',
            'id' => 's1',
            'notification_methods' => [3 => 'Email', 8 => 'Email'],
        ]];
        $expected = [[
            'role_id' => 'r1',
            'id' => 's1',
            'notification_methods' => ['Email', 'Email'],
        ]];

        $this->http->queueJson(200, ['id' => 'doc1']);
        $this->documents->createFromTemplate('template1', $signers);
        $this->assertSame($expected, $this->http->lastCall()['body']['signers']);

        $this->http->queueJson(200, ['total' => 1]);
        $this->documents->estimateCostFromTemplate('template1', $signers);
        $this->assertSame($expected, $this->http->lastCall()['body']['signers']);
    }

    public function testTemplateFlowsForwardDigitalCertificateForServerEligibilityChecks(): void
    {
        foreach (['createFromTemplate', 'estimateCostFromTemplate'] as $operation) {
            $http = new FakeHttpClient();
            $documents = new DocumentResource($http, new Configuration('key', 'acc'));

            $http->queueJson(200, []);
            $documents->{$operation}('template1', [[
                'role_id' => 'r1',
                'id' => 's1',
                'verification_method' => AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE,
            ]]);

            $this->assertSame(
                AssignmentResource::VERIFICATION_DIGITAL_CERTIFICATE,
                $http->lastCall()['body']['signers'][0]['verification_method']
            );
        }
    }

    public function testTemplateSignerRejectsWhitespaceRoleId(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->estimateCostFromTemplate('template1', [['role_id' => '   ']]);
    }

    public function testAppendTagsRejectsEmpty(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->appendTags('doc1', []);
    }

    public function testReplaceTagsAllowsEmptyToDetachAll(): void
    {
        $this->http->queueJson(200, []);
        $this->documents->replaceTags('doc1', []);
        $this->assertSame(['tags' => []], $this->http->lastCall()['body']);
    }

    public function testRenameSendsPatchWithNameBody(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1', 'name' => 'renamed.pdf']);

        $result = $this->documents->rename('doc1', 'renamed.pdf');

        $call = $this->http->lastCall();
        $this->assertSame('PATCH', $call['method']);
        $this->assertSame('documents/doc1', $call['uri']);
        $this->assertSame(['name' => 'renamed.pdf'], $call['body']);
        $this->assertSame('renamed.pdf', $result['name']);
    }

    public function testRenameRejectsAnEmptyName(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->rename('doc1', '');
    }

    public function testRenameRejectsANameOver255Characters(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->rename('doc1', str_repeat('a', 256));
    }

    /**
     * The 255 cap is a character limit, not a byte limit — multibyte names near the
     * boundary must not be rejected by a naive strlen().
     */
    public function testRenameAcceptsMultibyteNameAtTheBoundary(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1']);

        $this->documents->rename('doc1', str_repeat('á', 255));

        $this->assertSame('PATCH', $this->http->lastCall()['method']);
    }

    public function testExpandedSearchPreservesCertificationWaitFlag(): void
    {
        $row = ['status' => 'pending_signature', 'awaiting_certification' => true];
        $this->http->queueJson(200, [$row]);
        $result = $this->documents->search('contract', filters: ['expand' => 'awaiting_certification']);

        self::assertSame('awaiting_certification', $this->http->lastCall()['query']['expand']);
        self::assertSame([$row], $result['data']);
    }

    public function testErasedDocumentCanStillVerify(): void
    {
        $result = ['is_valid' => true, 'erased_at' => '2027-02-07T00:00:00Z'];
        $this->http->queueJson(200, $result);
        self::assertSame($result, $this->documents->verify('hash'));
    }

    public function testSearchHitsTheSearchPath(): void
    {
        $this->http->queueJson(200, [['id' => 'doc1']]);

        $this->documents->search('contract');

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('accounts/acc/documents/search', $call['uri']);
        $this->assertSame('contract', $call['query']['search']);
        $this->assertSame(20, $call['query']['per-page']);
    }

    public function testListSendsKebabCasePerPage(): void
    {
        $this->http->queueJson(200, []);

        $this->documents->list(2, 50);

        $query = $this->http->lastCall()['query'];
        $this->assertSame(2, $query['page']);
        $this->assertSame(50, $query['per-page'], 'The API spells it per-page, not perPage');
    }

    /**
     * The API reports pagination only through X-Pagination-* response headers — there is no
     * `meta` key on any endpoint — so list() lifts them into a `pagination` key.
     */
    public function testListLiftsPaginationHeadersIntoTheResult(): void
    {
        $this->http->queueJson(200, [['id' => 'doc1']], [
            'x-pagination-current-page' => ['1'],
            'x-pagination-page-count' => ['9'],
            'x-pagination-per-page' => ['2'],
            'x-pagination-total-count' => ['17'],
        ]);

        $result = $this->documents->list();

        $this->assertSame(
            ['current_page' => 1, 'page_count' => 9, 'per_page' => 2, 'total_count' => 17],
            $result['pagination']
        );
        $this->assertSame([['id' => 'doc1']], $result['data'], 'data must stay untouched');
    }

    public function testPaginationIsOmittedWhenTheServerSendsNoHeaders(): void
    {
        $this->http->queueJson(200, [['id' => 'doc1']]);

        $result = $this->documents->list();

        $this->assertArrayNotHasKey('pagination', $result);
    }

    public function testPaginationIsOmittedWhenHeadersArePartial(): void
    {
        $this->http->queueJson(200, [], ['x-pagination-total-count' => ['17']]);

        $this->assertArrayNotHasKey('pagination', $this->documents->list());
    }

    public function testMalformedCompletePaginationHeadersAreRejected(): void
    {
        $this->http->queueJson(200, [], [
            'x-pagination-current-page' => ['1'],
            'x-pagination-page-count' => ['many'],
            'x-pagination-per-page' => ['10'],
            'x-pagination-total-count' => ['20'],
        ]);

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('invalid pagination headers');

        $this->documents->list();
    }

    public function testSendTokenRejectsMalformedRecipientEmail(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->sendToken('doc1', 'not-an-email');
    }

    public function testCreateFromTemplateRejectsEmptySigners(): void
    {
        $this->expectException(ValidationException::class);
        $this->documents->createFromTemplate('tmpl1', []);
    }

    public function testCreateFromTemplateRejectsASignerMissingId(): void
    {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('requires an id');
        $this->documents->createFromTemplate('tmpl1', [['role_id' => 'r1']]);
    }

    public function testWaitUntilReadyRejectsNonPositiveIntervals(): void
    {
        foreach ([[0, 1], [5, 0]] as [$maxWait, $pollInterval]) {
            try {
                $this->documents->waitUntilReady('doc1', $maxWait, $pollInterval);
                $this->fail('Expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame([], $this->http->calls);
            }
        }
    }

    public function testTagMutationRejectsNonStringTagNames(): void
    {
        foreach ([123, ['nested']] as $name) {
            try {
                $this->documents->appendTags('doc1', [$name]);
                $this->fail('Expected ValidationException');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }

            try {
                $this->documents->replaceTags('doc1', [$name]);
                $this->fail('Expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame([], $this->http->calls);
            }
        }
    }

    private function writeFixturePdf(): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn');
        $this->assertIsString($temporaryPath);
        $path = $temporaryPath . '.pdf';
        rename($temporaryPath, $path);
        file_put_contents($path, "%PDF-1.4\n%%EOF\n");

        return $path;
    }

    private function writeSparsePdf(int $size): string
    {
        $temporaryPath = tempnam(sys_get_temp_dir(), 'asn');
        $this->assertIsString($temporaryPath);
        $pdf = $temporaryPath . '.pdf';
        rename($temporaryPath, $pdf);

        $handle = fopen($pdf, 'w+b');
        $this->assertIsResource($handle);
        $trailer = "%%EOF\n";
        try {
            $this->assertNotFalse(fwrite($handle, "%PDF-1.4\n"));
            $this->assertTrue(ftruncate($handle, $size));
            $this->assertSame(0, fseek($handle, $size - strlen($trailer)));
            $this->assertNotFalse(fwrite($handle, $trailer));
        } finally {
            fclose($handle);
        }

        return $pdf;
    }

    public function testUnsignedDocumentsAreNotFullySigned(): void
    {
        $assignment = ['signers' => [['id' => 's1', 'completed' => true], ['id' => 's2', 'completed' => false]]];
        $this->http->queueJson(200, ['id' => 'doc1', 'status' => 'metadata_ready', 'assignment' => null]);
        $this->assertFalse($this->documents->isFullySigned('doc1'));

        $document = ['id' => 'doc1', 'status' => 'pending_signature', 'assignment' => $assignment];
        $this->http->queueJson(200, $document)->queueJson(200, $document);
        $this->assertFalse($this->documents->isFullySigned('doc1'));
        $this->assertSame(
            ['signed' => 1, 'total' => 2, 'pending' => 1, 'percentage' => 50.0],
            $this->documents->getSigningProgress('doc1')
        );
    }

    public function testEstimateCostFromTemplateForwardsOptions(): void
    {
        $this->http->queueJson(200, ['total_credits' => 0]);
        $signer = ['role_id' => 'role'];
        $this->documents->estimateCostFromTemplate('template', [$signer], ['require_signature_image' => true]);
        $this->assertSame(
            ['require_signature_image' => true, 'signers' => [$signer]],
            $this->http->lastCall()['body']
        );
    }

    /** Lists left with gaps by array_filter() must still encode as JSON arrays. */
    public function testEstimateCostFromTemplateSendsFilteredListsAsArrays(): void
    {
        $this->http->queueJson(200, ['total_credits' => 0]);
        $field = ['field_id' => 'field', 'value' => true];
        $this->documents->estimateCostFromTemplate('template', [3 => ['role_id' => 'role']], [
            'tags' => [2 => 'Legal'],
            'editor_fields' => [5 => $field],
        ]);
        $this->assertSame(
            ['tags' => ['Legal'], 'editor_fields' => [$field], 'signers' => [['role_id' => 'role']]],
            $this->http->lastCall()['body']
        );
    }
}
