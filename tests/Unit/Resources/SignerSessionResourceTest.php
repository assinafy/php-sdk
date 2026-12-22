<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Resources\SignerSessionResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class SignerSessionResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private SignerSessionResource $session;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->session = new SignerSessionResource($this->http, new Configuration('k', 'a'));
    }

    public function testWorkflowAndApprovalUseTheCodeAndExplicitBodyConfirmation(): void
    {
        $workflow = ['role' => 'approver', 'handoff' => null];
        $this->http->queueJson(200, $workflow)->queueJson(200, [])->queueJson(200, []);
        self::assertSame($workflow, $this->session->workflow('code'));
        self::assertSame([], $this->session->approve('code'));
        self::assertNull($this->http->lastCall()['body']);
        self::assertSame([], $this->session->approve('code', scrolledToEnd: true));
        self::assertSame(['scrolled_to_end' => true], $this->http->lastCall()['body']);
        self::assertSame(['GET', 'POST', 'POST'], array_column($this->http->calls, 'method'));
        self::assertSame(['signers/workflow', 'signers/approve', 'signers/approve'], array_column($this->http->calls, 'uri'));
        foreach ($this->http->calls as $call) {
            self::assertSame(['signer-access-code' => 'code'], $call['query']);
        }
    }

    public function testHandoffPreservesScopeAndOnlySendsProvidedContactDetails(): void
    {
        foreach ([['new@example.com', null], [null, '+5548999990000']] as [$email, $phone]) {
            $this->http->queueJson(200, []);
            $result = $this->session->handoff('code', [2 => 'd2', 5 => 'd1'], 'New Recipient', str_repeat('á', 255), $email, $phone);
            self::assertSame([], $result);
            $call = $this->http->lastCall();
            self::assertSame('POST', $call['method']);
            self::assertSame('signers/handoff', $call['uri']);
            self::assertSame(['signer-access-code' => 'code'], $call['query']);
            self::assertSame(array_filter([
                'document_ids' => ['d2', 'd1'], 'reason' => str_repeat('á', 255),
                'full_name' => 'New Recipient', 'email' => $email, 'whatsapp_phone_number' => $phone,
            ]), $call['body']);
        }
    }

    public function testInvalidParticipantRequestsStopBeforeSending(): void
    {
        $operations = [
            fn () => $this->session->workflow(' '),
            fn () => $this->session->approve(''),
            fn () => $this->session->handoff('code', ['d'], 'New Recipient', str_repeat('x', 256), 'new@example.com'),
            fn () => $this->session->handoff('code', ['d'], 'New Recipient', 'Director'),
            fn () => $this->session->handoff('code', ['d'], 'New Recipient', 'Director', 'invalid'),
            fn () => $this->session->handoff('code', ['d'], 'New Recipient', 'Director', whatsappPhoneNumber: ' '),
            fn () => $this->session->handoff('code', ['d'], 'New Recipient', ' ', 'new@example.com'),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Invalid participant request accepted');
            } catch (ValidationException) {
                self::assertSame([], $this->http->calls);
            }
        }
    }

    public function testScrollRequirementIsReadAndConfirmedExplicitly(): void
    {
        $this->http->queueJson(200, ['require_scroll_to_end' => true])->queueJson(200, []);
        $document = $this->session->currentDocument('CODE', expand: 'envelope,require_scroll_to_end');
        self::assertTrue($document['require_scroll_to_end']);
        self::assertSame('envelope,require_scroll_to_end', $this->http->lastCall()['query']['expand']);
        $item = ['itemId' => 'item', 'fieldId' => 'field', 'pageId' => 'page', 'value' => false];
        $this->session->sign('doc', 'assignment', 'CODE', [$item], scrolledToEnd: true);
        self::assertSame([$item], $this->http->lastCall()['body']);
        self::assertSame(['signer-access-code' => 'CODE', 'scrolled_to_end' => 'true'], $this->http->lastCall()['query']);
    }

    public function testBrandAndCertifiedCopyUseOnlySignerCodeQuery(): void
    {
        $theme = ['account_name' => 'Workspace', 'primary_color' => '123456',
            'secondary_color' => 'ffffff', 'logo' => null];
        $this->http->queueJson(200, $theme)->queueRaw(200, 'IMAGE', ['Content-Type' => ['image/png']])
            ->queueJson(200, ['available' => true, 'notification_method' => 'Email', 'resends_left' => null]);
        $this->assertSame($theme, $this->session->theme('code'));
        $this->assertSame('IMAGE', $this->session->logo('code'));
        $this->assertTrue($this->session->sendCertifiedCopy('code', 'doc')['available']);
        $this->assertSame(['document_id' => 'doc'], $this->http->lastCall()['body']);
        foreach ($this->http->calls as $call) {
            $this->assertSame(['signer-access-code' => 'code'], $call['query']);
        }
        $this->assertSame(['sign/theme', 'sign/logo', 'sign/certified-copy'], array_column($this->http->calls, 'uri'));
    }

    public function testSelfSendsAccessCodeAsQuery(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);
        $this->session->self('CODE');

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('signers/self', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testWhitespaceAccessCodeIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->session->self('   ');
    }

    public function testIdentityVerificationUsesSignerCredentialsAndPreservesCaptureUrl(): void
    {
        $status = ['can_start' => true, 'status' => null, 'url' => null, 'expires_at' => null, 'completed_at' => null];
        $capture = ['id' => 'session-id', 'url' => 'https://verify.assinafy.com.br/c/session#t=token', 'expires_at' => null];
        $this->http->queueJson(200, $status)->queueJson(200, $capture);

        $this->assertSame($status, $this->session->identityVerification('CODE'));
        $this->assertSame('GET', $this->http->lastCall()['method']);
        $this->assertSame($capture, $this->session->startIdentityVerification('CODE', true));
        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertSame('signers/identity-verification', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
        $this->assertSame(['consent' => true], $call['body']);
    }

    public function testIdentityVerificationRequiresExplicitConsent(): void
    {
        try {
            $this->session->startIdentityVerification('CODE', false);
            $this->fail('Expected missing consent to be rejected');
        } catch (ValidationException) {
            $this->assertSame([], $this->http->calls);
        }
    }

    public function testAcceptTerms(): void
    {
        $this->http->queueJson(200, ['has_accepted_terms' => true]);
        $this->session->acceptTerms('CODE');

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('signers/accept-terms', $call['uri']);
        $this->assertNull($call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testStopReminders(): void
    {
        $this->http->queueJson(200, []);
        $this->assertSame([], $this->session->stopReminders('CODE'));

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('signers/stop-reminders', $call['uri']);
        $this->assertNull($call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testSetLanguage(): void
    {
        $this->http->queueJson(200, ['language' => 'en']);
        $this->assertSame(['language' => 'en'], $this->session->setLanguage('CODE', 'en-US'));

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('signers/language', $call['uri']);
        $this->assertSame(['language' => 'en-US'], $call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testVerifyCode(): void
    {
        $this->http->queueJson(200, ['message' => 'ok']);
        $this->session->verifyCode('CODE', '123456');

        $call = $this->http->lastCall();
        $this->assertSame('verify', $call['uri']);
        $this->assertSame(['verification-code' => '123456'], $call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testConfirmDataKeepsAccessCodeOnQuery(): void
    {
        $this->http->queueJson(200, []);
        $this->session->confirmData('doc1', 'CODE WITH SPACE', [
            'email' => 'a@example.com',
            'government_id' => '12345678900',
            'has_accepted_terms' => true,
        ]);

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('documents/doc1/signers/confirm-data', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE WITH SPACE'], $call['query']);
        $this->assertSame([
            'email' => 'a@example.com',
            'government_id' => '12345678900',
            'has_accepted_terms' => true,
        ], $call['body']);
    }

    public function testUploadSignatureSendsRawBinary(): void
    {
        $this->http->queueJson(201, []);
        $this->session->uploadSignature('CODE', SignerSessionResource::TYPE_SIGNATURE, "\x89PNG\r\n", 'image/png');

        $call = $this->http->lastCall();
        $this->assertSame('POST_RAW', $call['method']);
        $this->assertSame('signature', $call['uri']);
        $this->assertSame('image/png', $call['content_type']);
        $this->assertSame("\x89PNG\r\n", $call['body']);
        $this->assertSame(['type' => 'signature', 'signer-access-code' => 'CODE'], $call['query']);
    }

    public function testUploadSignatureSendsOptionalReuseQuery(): void
    {
        $this->http->queueJson(200, []);
        $this->session->uploadSignature(
            'CODE',
            SignerSessionResource::TYPE_INITIAL,
            "\x89PNG",
            'image/png',
            true
        );

        $this->assertSame(
            ['type' => 'initial', 'signer-access-code' => 'CODE', 'reuse' => 'true'],
            $this->http->lastCall()['query']
        );
    }

    public function testUploadSignatureRejectsBadType(): void
    {
        $this->expectException(ValidationException::class);
        $this->session->uploadSignature('CODE', 'stamp', 'x');
    }

    public function testUploadSignatureRejectsBadMime(): void
    {
        $this->expectException(ValidationException::class);
        $this->session->uploadSignature('CODE', SignerSessionResource::TYPE_SIGNATURE, 'x', 'image/gif');
    }

    public function testDownloadSignature(): void
    {
        $this->http->queueRaw(200, 'PNGBYTES');
        $body = $this->session->downloadSignature('CODE', SignerSessionResource::TYPE_INITIAL);

        $this->assertSame('PNGBYTES', $body);
        $call = $this->http->lastCall();
        $this->assertSame('signature/initial', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testCurrentDocumentHitsSignEndpoint(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1']);
        $this->session->currentDocument('CODE');

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('sign', $call['uri']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testCurrentDocumentSendsOptionalTermsState(): void
    {
        $this->http->queueJson(200, ['id' => 'doc1']);
        $this->session->currentDocument('CODE', true);

        $this->assertSame(
            ['signer-access-code' => 'CODE', 'has_accepted_terms' => 'true'],
            $this->http->lastCall()['query']
        );
    }

    public function testCurrentDocumentSelectsEnvelopeMemberWithoutChangingSignerCode(): void
    {
        $document = ['id' => 'second/document', 'envelope' => ['id' => 'envelope', 'name' => 'Agreement']];
        $this->http->queueJson(200, $document);
        $this->assertSame($document, $this->session->currentDocument('CODE', false, 'second/document', 'envelope'));
        $this->assertSame([
            'signer-access-code' => 'CODE', 'has_accepted_terms' => 'false',
            'document_id' => 'second/document', 'expand' => 'envelope',
        ], $this->http->lastCall()['query']);
    }

    public function testCurrentDocumentRejectsBlankSelectionBeforeNetwork(): void
    {
        $this->expectException(ValidationException::class);
        $this->session->currentDocument('CODE', documentId: ' ');
    }

    public function testSignPostsFieldArrayWithAccessCodeOnQuery(): void
    {
        $this->http->queueJson(200, []);

        $fields = [['itemId' => 'i1', 'fieldId' => 'f1', 'pageId' => 'p1', 'value' => 'Signed']];
        $this->session->sign('doc1', 'a1', 'CODE', $fields);

        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertSame('documents/doc1/assignments/a1', $call['uri']);
        $this->assertSame($fields, $call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testSignAllowsEmptyFieldsForVirtualAssignments(): void
    {
        $this->http->queueJson(200, []);
        $this->session->sign('doc1', 'a1', 'CODE', []);

        $this->assertSame([], $this->http->lastCall()['body']);
    }

    public function testDeclineSendsReasonAndAccessCode(): void
    {
        $this->http->queueJson(200, []);
        $this->session->decline('doc1', 'a1', 'CODE', 'No thanks');

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('documents/doc1/assignments/a1/reject', $call['uri']);
        $this->assertSame(['decline_reason' => 'No thanks'], $call['body']);
        $this->assertSame(['signer-access-code' => 'CODE'], $call['query']);
    }

    public function testDeclineRejectsEmptyReason(): void
    {
        $this->expectException(ValidationException::class);
        $this->session->decline('doc1', 'a1', 'CODE', '');
    }

    public function testDeclineRejectsReasonOver2000Characters(): void
    {
        $this->expectException(ValidationException::class);
        $this->session->decline('doc1', 'a1', 'CODE', str_repeat('a', 2001));
    }

    public function testDeclineAcceptsExactly2000Characters(): void
    {
        $this->http->queueJson(200, []);
        $this->session->decline('doc1', 'a1', 'CODE', str_repeat('a', 2000));

        $this->assertSame(
            ['decline_reason' => str_repeat('a', 2000)],
            $this->http->lastCall()['body']
        );
    }
}
