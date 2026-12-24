<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Resources\DocumentResource;
use Assinafy\SDK\Resources\SignerDocumentResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class SignerDocumentResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private SignerDocumentResource $docs;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->docs = new SignerDocumentResource($this->http, new Configuration('key', 'acc'));
    }

    public function testScrollConfirmationAppliesToTheWholeBatch(): void
    {
        $this->http->queueJson(200, []);
        $this->docs->signMultiple('CODE', ['d1', 'd2'], scrolledToEnd: true);
        self::assertSame(['document_ids' => ['d1', 'd2']], $this->http->lastCall()['body']);
        self::assertSame(['signer-access-code' => 'CODE', 'scrolled_to_end' => 'true'], $this->http->lastCall()['query']);
    }

    public function testDownloadTokensAreEncodedAndUseNoSignerQuery(): void
    {
        $http = new FakeHttpClient();
        $resource = new SignerDocumentResource($http, new Configuration('key', 'account'));
        foreach ([false, true] as $pades) {
            $http->queueRaw(200, '%PDF', ['Content-Type' => ['application/pdf']]);
            $this->assertSame('%PDF', $resource->downloadFromToken('token/value', $pades));
            $this->assertSame('signers/downloads/token%2Fvalue' . ($pades ? '/pades' : ''), $http->lastCall()['uri']);
            $this->assertSame([], $http->lastCall()['query']);
        }
        $http->queueJson(200, ['available' => false, 'notification_method' => 'Whatsapp', 'resends_left' => 0]);
        $this->assertSame(0, $resource->resendDownload('token/value')['resends_left']);
        $this->assertSame('signers/downloads/token%2Fvalue/resend', $http->lastCall()['uri']);
        $this->assertNull($http->lastCall()['body']);
    }

    public function testCurrentSendsAccessCode(): void
    {
        $this->http->queueJson(200, ['id' => 'd1']);

        $this->docs->current('s1', 'CODE');

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('signers/s1/document', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testCurrentCanExpandEnvelopeBeforeSignerConfirmation(): void
    {
        $document = ['id' => 'd1', 'envelope' => ['id' => 'env1', 'name' => 'Agreement']];
        $this->http->queueJson(200, $document);
        $this->assertSame($document, $this->docs->current('s1', 'CODE', 'envelope'));
        $this->assertSame(['signer-access-code' => 'CODE', 'expand' => 'envelope'], $this->http->lastCall()['query']);
    }

    public function testSignerCanReadDocumentAndOriginalRenders(): void
    {
        $document = ['id' => 'document/id'];
        $this->http->queueJson(200, $document)
            ->queueRaw(200, '%PDF')
            ->queueRaw(200, 'thumbnail')
            ->queueRaw(200, 'page');

        $this->assertSame($document, $this->docs->get('document/id', 'CODE'));
        $this->assertSame('documents/document%2Fid', $this->http->lastCall()['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $this->http->lastCall()['query']);

        $this->assertSame('%PDF', $this->docs->downloadOriginal('document/id', 'CODE'));
        $this->assertSame('documents/document%2Fid/download/original', $this->http->lastCall()['uri']);

        $this->assertSame('thumbnail', $this->docs->downloadThumbnail('document/id', 'CODE'));
        $this->assertSame('documents/document%2Fid/thumbnail', $this->http->lastCall()['uri']);

        $this->assertSame('page', $this->docs->downloadPage('document/id', 'page/id', 'CODE'));
        $this->assertSame(
            'documents/document%2Fid/pages/page%2Fid/download',
            $this->http->lastCall()['uri']
        );
        $this->assertSame(['signer-access-code' => 'CODE'], $this->http->lastCall()['query']);
    }

    public function testSearchFiltersEnvelopeWithEitherAuthenticationMode(): void
    {
        $documents = [['id' => 'd1']];
        $this->http->queueJson(200, $documents)->queueJson(200, $documents);
        $this->assertSame($documents, $this->docs->search('s1', 'CODE', 'contract', 'env/1'));
        $this->assertSame([
            'search' => 'contract', 'envelope_id' => 'env/1', 'signer-access-code' => 'CODE',
        ], $this->http->lastCall()['query']);
        $this->assertSame($documents, $this->docs->searchAsWorkspace('s1', 'contract', 'env/1'));
        $this->assertSame(['search' => 'contract', 'envelope_id' => 'env/1'], $this->http->lastCall()['query']);
    }

    public function testListMergesFilters(): void
    {
        $this->http->queueJson(200, []);

        $this->docs->list('s1', 'CODE', ['status' => 'pending_signature']);

        $this->assertSame(
            [
                'page' => 1,
                'per-page' => 20,
                'status' => 'pending_signature',
                'signer-access-code' => 'CODE',
            ],
            $this->http->lastCall()['query']
        );
    }

    public function testListValidatesPaginationAndCannotOverrideAccessCode(): void
    {
        $this->http->queueJson(200, []);

        $this->docs->list('s1', 'CODE', [
            'page' => 2,
            'per-page' => 100,
            'signer-access-code' => 'ATTACKER-CODE',
        ]);

        $this->assertSame([
            'page' => 2,
            'per-page' => 100,
            'signer-access-code' => 'CODE',
        ], $this->http->lastCall()['query']);

        $this->expectException(ValidationException::class);
        $this->docs->list('s1', 'CODE', ['page' => 0]);
    }

    public function testWorkspaceListAndSearchSendNoAccessCode(): void
    {
        $this->http->queueJson(200, ['data' => []]);
        $this->docs->listAsWorkspace('s1');
        $this->assertSame('signers/s1/documents', $this->http->lastCall()['uri']);
        $this->assertSame(['page' => 1, 'per-page' => 20], $this->http->lastCall()['query']);

        $this->http->queueJson(200, ['data' => []]);
        $this->docs->searchAsWorkspace('s1', 'contract');
        $this->assertSame('signers/s1/documents/search', $this->http->lastCall()['uri']);
        $this->assertSame(['search' => 'contract'], $this->http->lastCall()['query']);
    }

    public function testWorkspaceListIgnoresAnAccessCodeSmuggledInFilters(): void
    {
        $this->http->queueJson(200, ['data' => []]);
        $this->docs->listAsWorkspace('s1', ['signer-access-code' => 'CODE']);
        $this->assertArrayNotHasKey('signer-access-code', $this->http->lastCall()['query']);
    }

    public function testPublicClientCannotUseWorkspaceListOrSearch(): void
    {
        $public = new SignerDocumentResource($this->http, Configuration::forPublic());

        try {
            $public->listAsWorkspace('s1');
            $this->fail('Expected a validation exception');
        } catch (ValidationException) {
        }

        $this->expectException(ValidationException::class);
        $public->searchAsWorkspace('s1', 'contract');
    }

    public function testListAndSearchNeverFallBackToWorkspaceCredentialsWithoutAnAccessCode(): void
    {
        foreach (
            [
                fn () => $this->docs->list('s1', null), // @phpstan-ignore argument.type
                fn () => $this->docs->search('s1', null, 'contract'), // @phpstan-ignore argument.type
            ] as $call
        ) {
            try {
                $call();
                $this->fail('Expected a TypeError for a null access code');
            } catch (\TypeError) {
            }
        }
        $this->assertSame([], $this->http->calls);
    }

    public function testListRejectsNonIntegerPagination(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->list('s1', 'CODE', ['per-page' => '100']);
    }

    public function testSearchUsesOfficialPathAndAccessCodeQuery(): void
    {
        $this->http->queueJson(200, [['id' => 'd1']]);

        $result = $this->docs->search('s1', 'CODE', 'contract');

        $call = $this->http->lastCall();
        $this->assertSame('signers/s1/documents/search', $call['uri']);
        $this->assertSame(
            ['search' => 'contract', 'signer-access-code' => 'CODE'],
            $call['query']
        );
        $this->assertSame('d1', $result[0]['id']);
    }

    public function testSignMultipleBodyAndQuery(): void
    {
        $this->http->queueJson(200, []);

        $this->docs->signMultiple('CODE', ['d1', 'd2']);

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('signers/documents/sign-multiple', $call['uri']);
        $this->assertSame(['document_ids' => ['d1', 'd2']], $call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testSignMultipleRejectsEmpty(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->signMultiple('CODE', []);
    }

    public function testSignMultipleRejectsWhitespaceDocumentId(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->signMultiple('CODE', ['   ']);
    }

    public function testDeclineMultipleSendsReason(): void
    {
        $this->http->queueJson(200, []);

        $this->docs->declineMultiple('CODE', ['d1'], 'Bad terms');

        $call = $this->http->lastCall();
        $this->assertSame('signers/documents/decline-multiple', $call['uri']);
        $this->assertSame(['document_ids' => ['d1'], 'decline_reason' => 'Bad terms'], $call['body']);
    }

    public function testDeclineMultipleRejectsEmptyReason(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->declineMultiple('CODE', ['d1'], '');
    }

    public function testDeclineMultipleRejectsReasonOver2000Characters(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->declineMultiple('CODE', ['d1'], str_repeat('a', 2001));
    }

    public function testDownloadReturnsBodyAndValidatesArtifact(): void
    {
        $this->http->queueRaw(200, '%PDF-1.4 binary');

        $bytes = $this->docs->download('s1', 'd1', 'CODE', DocumentResource::ARTIFACT_CERTIFICATED);

        $call = $this->http->lastCall();
        $this->assertSame('signers/s1/documents/d1/download/certificated', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
        $this->assertStringStartsWith('%PDF', $bytes);
    }

    public function testDownloadRejectsUnknownArtifact(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->download('s1', 'd1', 'CODE', 'nope');
    }

    public function testBlankAccessCodeIsRejectedEverywhere(): void
    {
        foreach (
            [
                fn () => $this->docs->current('s1', '  '),
                fn () => $this->docs->get('d1', ' '),
                fn () => $this->docs->downloadOriginal('d1', ' '),
                fn () => $this->docs->downloadThumbnail('d1', ' '),
                fn () => $this->docs->downloadPage('d1', 'p1', ' '),
                fn () => $this->docs->list('s1', ' '),
                fn () => $this->docs->download('s1', 'd1', ''),
                fn () => $this->docs->search('s1', "\t", 'contract'),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('Expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame([], $this->http->calls);
            }
        }
    }

    public function testDeclineMultipleRejectsEmptyDocumentIds(): void
    {
        $this->expectException(ValidationException::class);
        $this->docs->declineMultiple('CODE', [], 'Bad terms');
    }

    public function testSearchFiltersCannotReplaceTheTermEnvelopeOrAccessCode(): void
    {
        $filters = [
            'status' => 'certificated', 'page' => 2, 'per-page' => 50,
            'search' => 'other', 'envelope_id' => 'other', 'signer-access-code' => 'other',
        ];
        $expected = [
            'page' => 2, 'per-page' => 50, 'status' => 'certificated', 'search' => 'term', 'envelope_id' => 'env',
        ];

        $this->http->queueJson(200, [['id' => 'd1']])->queueJson(200, [['id' => 'd1']]);
        $this->assertSame([['id' => 'd1']], $this->docs->search('s1', 'CODE', 'term', 'env', $filters));
        $this->assertSame($expected + ['signer-access-code' => 'CODE'], $this->http->lastCall()['query']);

        $this->docs->searchAsWorkspace('s1', 'term', 'env', $filters);
        $this->assertSame($expected, $this->http->lastCall()['query']);
    }
}
