<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Resources\SignerResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class SignerResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private SignerResource $signers;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $config = new Configuration('key', 'acc');
        $this->signers = new SignerResource($this->http, $config);
    }

    public function testCreateSendsOnlyDocumentedFields(): void
    {
        $this->http->queueJson(201, [
            'id' => 's1',
            'full_name' => 'Alice',
            'email' => 'a@example.com',
            'whatsapp_phone_number' => '+5548999990000',
        ]);

        $result = $this->signers->create('Alice', 'a@example.com', '+5548999990000');

        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertSame('accounts/acc/signers', $call['uri']);
        $this->assertSame(
            ['full_name' => 'Alice', 'email' => 'a@example.com', 'whatsapp_phone_number' => '+5548999990000'],
            $call['body']
        );
        $this->assertArrayNotHasKey('cpf', $call['body']);
        $this->assertArrayNotHasKey('metadata', $call['body']);

        $this->assertSame('s1', $result['id']);
    }

    public function testCreateOmitsOptionalFields(): void
    {
        $this->http->queueJson(201, ['id' => 's2', 'full_name' => 'Bob']);

        $this->signers->create('Bob');

        $this->assertSame(['full_name' => 'Bob'], $this->http->lastCall()['body']);
    }

    public function testCreateRejectsEmptyName(): void
    {
        $this->expectException(ValidationException::class);
        $this->signers->create('');
    }

    public function testCreateRejectsInvalidEmail(): void
    {
        $this->expectException(ValidationException::class);
        $this->signers->create('Alice', 'not-an-email');
    }

    public function testCreateNormalizesPhoneToE164(): void
    {
        $this->http->queueJson(201, ['id' => 's3']);

        $this->signers->create('Alice', null, '+55 (48) 99999-0000');

        $this->assertSame('+5548999990000', $this->http->lastCall()['body']['whatsapp_phone_number']);
    }

    public function testCreateAcceptsLocalBrazilianPhoneAndRejectsMalformedInternationalPhone(): void
    {
        $this->http->queueJson(201, ['id' => 's3', 'whatsapp_phone_number' => '+5548999990000']);

        $this->signers->create('Alice', null, '(48) 99999-0000');

        $this->assertSame('(48) 99999-0000', $this->http->lastCall()['body']['whatsapp_phone_number']);

        try {
            $this->signers->create('Alice', null, '+55abc48999990000');
            $this->fail('Expected malformed international phone to fail');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('phone', strtolower($e->getMessage()));
        }

        $this->assertCount(1, $this->http->calls);
    }

    public function testCreateAcceptsGovernmentId(): void
    {
        $this->http->queueJson(201, ['id' => 's1', 'government_id' => '52998224725']);

        $result = $this->signers->create('Alice', 'a@example.com', null, '52998224725');

        $this->assertSame(
            ['full_name' => 'Alice', 'email' => 'a@example.com', 'government_id' => '52998224725'],
            $this->http->lastCall()['body']
        );
        $this->assertSame('52998224725', $result['government_id']);
    }

    public function testCreateRejectsBlankGovernmentId(): void
    {
        $this->expectException(ValidationException::class);
        $this->signers->create('Alice', 'a@example.com', null, '   ');
    }

    public function testListUsesHyphenatedPerPage(): void
    {
        $this->http->queueJson(200, []);
        $this->signers->list(3, 25, 'alice');

        $this->assertSame(
            ['page' => 3, 'per-page' => 25, 'search' => 'alice'],
            $this->http->lastCall()['query']
        );
    }

    public function testGetUpdateDeletePaths(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);
        $this->signers->get('s1');
        $this->assertSame('accounts/acc/signers/s1', $this->http->lastCall()['uri']);

        $this->http->queueJson(200, ['id' => 's1', 'full_name' => 'New']);
        $this->signers->update('s1', ['full_name' => 'New']);
        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('accounts/acc/signers/s1', $call['uri']);
        $this->assertSame(['full_name' => 'New'], $call['body']);

        $this->http->queueJson(200, []);
        $this->assertSame(['status' => 200, 'message' => '', 'data' => []], $this->signers->delete('s1'));
        $this->assertSame('DELETE', $this->http->lastCall()['method']);
    }

    public function testUpdateSupportsGovernmentId(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);

        $this->signers->update('s1', ['government_id' => '39053344705']);

        $this->assertSame(['government_id' => '39053344705'], $this->http->lastCall()['body']);
    }

    public function testUpdateCanClearOptionalContactFields(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);
        $changes = ['email' => null, 'whatsapp_phone_number' => null, 'government_id' => null];
        $this->signers->update('s1', $changes);
        $this->assertSame($changes, $this->http->lastCall()['body']);
    }

    public function testUpdateSendsEmptyStringsAsClearingNulls(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);
        $this->signers->update('s1', ['email' => '', 'whatsapp_phone_number' => '', 'government_id' => '']);
        $this->assertSame(
            ['email' => null, 'whatsapp_phone_number' => null, 'government_id' => null],
            $this->http->lastCall()['body']
        );
    }

    public function testUpdateRejectsBlankGovernmentId(): void
    {
        $this->expectException(ValidationException::class);
        $this->signers->update('s1', ['government_id' => '   ']);
    }

    public function testUpdateRejectsEmptyData(): void
    {
        $this->expectException(ValidationException::class);
        $this->signers->update('s1', []);
    }

    public function testUpdateNormalizesPhoneToE164(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);

        $this->signers->update('s1', ['whatsapp_phone_number' => '+55 (48) 99999-0000']);

        $this->assertSame('+5548999990000', $this->http->lastCall()['body']['whatsapp_phone_number']);
    }

    public function testUpdateForwardsLocalBrazilianPhoneForServerNormalization(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);

        $this->signers->update('s1', ['whatsapp_phone_number' => '(48) 99999-0000']);

        $this->assertSame('(48) 99999-0000', $this->http->lastCall()['body']['whatsapp_phone_number']);
    }

    public function testFindByEmailTraversesEveryPageBeforeGivingUp(): void
    {
        $headers = static fn (int $page, int $pageCount): array => [
            'x-pagination-current-page' => [(string) $page],
            'x-pagination-page-count' => [(string) $pageCount],
            'x-pagination-per-page' => ['100'],
            'x-pagination-total-count' => ['101'],
        ];
        $this->http->queueJson(200, [['id' => 's1', 'email' => 'other@example.com']], $headers(1, 2));
        $this->http->queueJson(200, [['id' => 's2', 'email' => 'Wanted@example.com']], $headers(2, 2));

        $hit = $this->signers->findByEmail('wanted@example.com');

        $this->assertNotNull($hit);
        $this->assertSame('s2', $hit['id']);
        $this->assertCount(2, $this->http->calls);
        foreach ([1, 2] as $page) {
            $this->assertSame(
                ['search' => 'wanted@example.com', 'page' => $page, 'per-page' => 100],
                $this->http->calls[$page - 1]['query']
            );
        }
    }

    public function testFindByEmailStopsWhenThePageCountKeepsGrowing(): void
    {
        foreach ([2, 3, 4] as $page => $pageCount) {
            $this->http->queueJson(200, [], [
                'x-pagination-current-page' => [(string) ($page + 1)],
                'x-pagination-page-count' => [(string) $pageCount],
                'x-pagination-per-page' => ['100'],
                'x-pagination-total-count' => [(string) ($pageCount * 100)],
            ]);
        }

        $this->assertNull($this->signers->findByEmail('wanted@example.com'));
        $this->assertCount(2, $this->http->calls);
    }

    public function testFindByEmailReturnsExactMatch(): void
    {
        $this->http->queueJson(200, [
            ['id' => 's1', 'email' => 'OTHER@example.com'],
            ['id' => 's2', 'email' => 'Wanted@example.com'],
        ]);

        $hit = $this->signers->findByEmail('wanted@example.com');
        $this->assertNotNull($hit);
        $this->assertSame('s2', $hit['id']);
    }

    public function testFindByEmailReturnsNullWhenNotFound(): void
    {
        $this->http->queueJson(200, [['id' => 's1', 'email' => 'other@example.com']]);
        $this->assertNull($this->signers->findByEmail('missing@example.com'));
    }

    public function testListSortsOnlyWhenAsked(): void
    {
        $this->http->queueJson(200, [])->queueJson(200, []);

        $this->signers->list(sort: '-updated_at');
        $this->assertSame(['page' => 1, 'per-page' => 20, 'sort' => '-updated_at'], $this->http->lastCall()['query']);

        $this->signers->list();
        $this->assertSame(['page' => 1, 'per-page' => 20], $this->http->lastCall()['query']);
    }

    public function testUpdateForwardsPreviousLinkCancellation(): void
    {
        $this->http->queueJson(200, ['id' => 's1']);
        $changes = ['email' => 'new@example.com', 'cancel_previous_links' => true];

        $this->signers->update('s1', $changes);
        $this->assertSame($changes, $this->http->lastCall()['body']);
    }
}
