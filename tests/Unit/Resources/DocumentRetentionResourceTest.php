<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Resources\DocumentRetentionResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class DocumentRetentionResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private DocumentRetentionResource $retention;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $client = new AssinafyClient(new Configuration('key', 'account'), $this->http);
        $this->retention = $client->retention();
        self::assertSame($this->retention, $client->retention());
    }

    public function testPeriodCanBeReadSetAndExplicitlyDisabled(): void
    {
        $path = 'accounts/account/document-retention';
        $this->http->queueJson(200, ['period' => null]);
        self::assertSame(['period' => null], $this->retention->getPeriod());
        self::assertSame('GET', $this->http->lastCall()['method']);
        self::assertSame($path, $this->http->lastCall()['uri']);

        foreach (['P3M', 'P6M', 'P12M', 'P24M', 'P60M', null] as $period) {
            $setting = ['period' => $period];
            $this->http->queueJson(200, $setting);
            self::assertSame($setting, $this->retention->setPeriod($period));
            self::assertSame('PUT', $this->http->lastCall()['method']);
            self::assertSame($path, $this->http->lastCall()['uri']);
            self::assertSame($setting, $this->http->lastCall()['body']);
        }
    }

    public function testDocumentRoutesReturnTheActualRetentionState(): void
    {
        $pending = ['deletes_on' => '2027-01-08', 'kept' => false];
        $kept = ['deletes_on' => null, 'kept' => true];
        $this->http->queueJson(200, $pending)->queueJson(200, $kept)->queueJson(200, $kept);
        self::assertSame($pending, $this->retention->get('doc/id'));
        self::assertSame($kept, $this->retention->keep('doc/id'));
        self::assertSame($kept, $this->retention->restore('doc/id'));
        self::assertSame(['GET', 'PUT', 'PUT'], array_column($this->http->calls, 'method'));
        self::assertSame([
            'documents/doc%2Fid/retention',
            'documents/doc%2Fid/retention/keep',
            'accounts/account/document-retention/hidden/doc%2Fid/restore',
        ], array_column($this->http->calls, 'uri'));
        self::assertSame([null, null], array_column($this->http->calls, 'body'));
    }

    public function testHiddenDocumentsPreserveNullableNamesAndPagination(): void
    {
        $rows = [['id' => 'doc', 'name' => null, 'hidden_on' => '2027-01-08', 'erases_on' => '2027-02-07']];
        $this->http->queueJson(200, $rows, [
            'X-Pagination-Current-Page' => ['2'], 'X-Pagination-Page-Count' => ['2'],
            'X-Pagination-Per-Page' => ['100'], 'X-Pagination-Total-Count' => ['101'],
        ]);
        $result = $this->retention->hidden(2, 100);
        self::assertSame($rows, $result['data']);
        self::assertSame(101, $result['pagination']['total_count']);
        self::assertSame('GET', $this->http->lastCall()['method']);
        self::assertSame('accounts/account/document-retention/hidden', $this->http->lastCall()['uri']);
        self::assertSame(['page' => 2, 'per-page' => 100], $this->http->lastCall()['query']);
    }

    public function testInvalidInputsNeverReachTheWorkspace(): void
    {
        $operations = [
            fn () => $this->retention->setPeriod('P1Y'),
            fn () => $this->retention->setPeriod(''),
            fn () => $this->retention->hidden(0),
            fn () => $this->retention->get(''),
            fn () => $this->retention->keep(' '),
            fn () => $this->retention->restore(''),
        ];
        foreach ($operations as $operation) {
            try {
                $operation();
                self::fail('Expected invalid input to be rejected');
            } catch (ValidationException) {
                self::assertSame([], $this->http->calls);
            }
        }
    }
}
