<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Resources\TagResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class TagResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private TagResource $tags;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->tags = new TagResource($this->http, new Configuration('key', 'acc'));
    }

    public function testTagUsageExpansionIsAQueryOnReadsAndWrites(): void
    {
        $expand = 'in_use,documents_count';
        $tag = ['id' => 'tag', 'in_use' => false, 'documents_count' => 0];
        $this->http->queueJson(200, [$tag])->queueJson(200, $tag)->queueJson(200, $tag);
        self::assertSame([$tag], $this->tags->list('Legal', $expand));
        self::assertSame($tag, $this->tags->create('Legal', expand: $expand));
        self::assertSame($tag, $this->tags->update('tag', ['color' => null], $expand));
        self::assertSame('Legal', $this->http->calls[0]['query']['search']);
        foreach ($this->http->calls as $call) {
            self::assertSame($expand, $call['query']['expand']);
            self::assertArrayNotHasKey('expand', $call['body'] ?? []);
        }
    }

    public function testListUnwrapsDataAndOmitsEmptySearch(): void
    {
        $this->http->queueJson(200, [['id' => 't1', 'name' => 'Contracts']]);

        $result = $this->tags->list('');

        $call = $this->http->lastCall();
        $this->assertSame('GET', $call['method']);
        $this->assertSame('accounts/acc/tags', $call['uri']);
        $this->assertSame(['page' => 1, 'per-page' => 50], $call['query']);
        $this->assertSame('t1', $result[0]['id']);
    }

    public function testListPassesSearchAndFollowsEveryPage(): void
    {
        $pages = static fn (int $current): array => [
            'X-Pagination-Current-Page' => (string) $current,
            'X-Pagination-Page-Count' => '2',
            'X-Pagination-Per-Page' => '50',
            'X-Pagination-Total-Count' => '51',
        ];
        $this->http->queueJson(200, [['id' => 't1']], $pages(1));
        $this->http->queueJson(200, [['id' => 't51']], $pages(2));

        $result = $this->tags->list('contract');

        $this->assertSame([['id' => 't1'], ['id' => 't51']], $result);
        $this->assertSame(
            [['page' => 1, 'per-page' => 50, 'search' => 'contract'], ['page' => 2, 'per-page' => 50, 'search' => 'contract']],
            array_column($this->http->calls, 'query')
        );
    }

    public function testListStopsAtTheFirstPageCountEvenIfItGrows(): void
    {
        foreach ([1, 2, 3] as $current) {
            $this->http->queueJson(200, [['id' => 't' . $current]], [
                'X-Pagination-Current-Page' => (string) $current,
                'X-Pagination-Page-Count' => (string) ($current + 1),
                'X-Pagination-Per-Page' => '50',
                'X-Pagination-Total-Count' => '100',
            ]);
        }

        $this->assertSame([['id' => 't1'], ['id' => 't2']], $this->tags->list());
        $this->assertCount(2, $this->http->calls);
    }

    public function testNameLengthIsCheckedAfterWhitespaceNormalization(): void
    {
        $this->http->queueJson(200, ['id' => 't1']);
        $this->tags->create('  ' . str_repeat('a', 64) . '  ');
        $this->assertCount(1, $this->http->calls);

        $this->expectException(ValidationException::class);
        $this->tags->create(str_repeat('a', 65));
    }

    public function testCreateSendsNameAndColor(): void
    {
        $this->http->queueJson(200, ['id' => 't1', 'name' => 'Contracts', 'color' => 'ff8800']);

        $this->tags->create('Contracts', 'ff8800');

        $call = $this->http->lastCall();
        $this->assertSame('POST', $call['method']);
        $this->assertSame('accounts/acc/tags', $call['uri']);
        $this->assertSame(['name' => 'Contracts', 'color' => 'ff8800'], $call['body']);
    }

    public function testCreateOmitsColorWhenNull(): void
    {
        $this->http->queueJson(200, ['id' => 't1']);
        $this->tags->create('Contracts');
        $this->assertSame(['name' => 'Contracts'], $this->http->lastCall()['body']);
    }

    public function testCreateRejectsBlankName(): void
    {
        $this->expectException(ValidationException::class);
        $this->tags->create('   ');
    }

    public function testUpdatePathAndBody(): void
    {
        $this->http->queueJson(200, ['id' => 't1', 'name' => 'New']);

        $this->tags->update('t1', ['name' => 'New', 'color' => null]);

        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame('accounts/acc/tags/t1', $call['uri']);
        $this->assertSame(['name' => 'New', 'color' => null], $call['body']);
    }

    public function testUpdateRejectsEmptyPayload(): void
    {
        $this->expectException(ValidationException::class);
        $this->tags->update('t1', []);
    }

    public function testUpdateRejectsMalformedColor(): void
    {
        $this->expectException(ValidationException::class);
        $this->tags->update('t1', ['color' => 'zzzzzz']);
    }

    public function testUpdateRejectsNonStringNameOrColor(): void
    {
        foreach ([['name' => 42], ['color' => 7]] as $data) {
            try {
                $this->tags->update('t1', $data);
                $this->fail('Expected ValidationException');
            } catch (ValidationException) {
                $this->assertSame([], $this->http->calls);
            }
        }
    }

    public function testUpdateRejectsNameOver64Characters(): void
    {
        $this->expectException(ValidationException::class);
        $this->tags->update('t1', ['name' => str_repeat('a', 65)]);
    }

    public function testEmptyTagIdIsRejected(): void
    {
        foreach (
            [
                fn () => $this->tags->update('', ['name' => 'x']),
                fn () => $this->tags->delete('  '),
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

    public function testDeleteWithoutForce(): void
    {
        $this->http->queueJson(200, ['deleted' => true]);
        $this->assertSame(['deleted' => true], $this->tags->delete('t1'));

        $call = $this->http->lastCall();
        $this->assertSame('DELETE', $call['method']);
        $this->assertSame('accounts/acc/tags/t1', $call['uri']);
        $this->assertSame([], $call['query']);
    }

    public function testDeleteWithForceSendsQuery(): void
    {
        $this->http->queueJson(200, ['deleted' => true]);
        $this->tags->delete('t1', true);
        $this->assertSame(['force' => 'true'], $this->http->lastCall()['query']);
    }
}
