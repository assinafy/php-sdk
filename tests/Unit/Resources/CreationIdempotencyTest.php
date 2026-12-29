<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CreationIdempotencyTest extends TestCase
{
    /** @return array<string, array{string, \Closure(AssinafyClient, ?string): array<string, mixed>}> */
    public static function creations(): array
    {
        return [
            'account' => ['accounts', static fn (AssinafyClient $client, ?string $key): array =>
                $client->accounts()->create('Acme', idempotencyKey: $key)],
            'document' => ['accounts/acc/documents', static function (AssinafyClient $client, ?string $key): array {
                $path = tempnam(sys_get_temp_dir(), 'sdk');
                file_put_contents($path, "%PDF-1.4\n%%EOF\n");
                rename($path, $path .= '.pdf');
                try {
                    return $client->documents()->upload($path, idempotencyKey: $key);
                } finally {
                    unlink($path);
                }
            }],
            'field' => ['accounts/acc/fields', static fn (AssinafyClient $client, ?string $key): array =>
                $client->fields()->create('text', 'Job title', idempotencyKey: $key)],
            'signer' => ['accounts/acc/signers', static fn (AssinafyClient $client, ?string $key): array =>
                $client->signers()->create('Jane Doe', idempotencyKey: $key)],
            'tag' => ['accounts/acc/tags', static fn (AssinafyClient $client, ?string $key): array =>
                $client->tags()->create('contracts', idempotencyKey: $key)],
            'team' => ['accounts/acc/teams', static fn (AssinafyClient $client, ?string $key): array =>
                $client->teams()->create('Legal', idempotencyKey: $key)],
        ];
    }

    /** @param \Closure(AssinafyClient, ?string): array<string, mixed> $create */
    #[DataProvider('creations')]
    public function testKeyIsAHeaderSentOnlyWhenGiven(string $uri, \Closure $create): void
    {
        $http = new FakeHttpClient();
        $client = new AssinafyClient(new Configuration('key', 'acc'), $http);

        $http->queueJson(200, ['id' => 'new'])->queueJson(200, ['id' => 'new']);

        self::assertSame(['id' => 'new'], $create($client, 'request-1'));
        $keyed = $http->lastCall();
        self::assertSame($uri, $keyed['uri']);
        self::assertSame(['Idempotency-Key' => 'request-1'], $keyed['headers']);

        $create($client, null);
        self::assertSame([], $http->lastCall()['headers']);
        self::assertSame($keyed['body'], $http->lastCall()['body']);
    }
}
