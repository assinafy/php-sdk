<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\AssinafyClient;
use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class TeamResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private AssinafyClient $client;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->client = new AssinafyClient(new Configuration('key', 'account'), $this->http);
    }

    public function testTeamRoutesSendTheDocumentedRequestsAndUnwrapData(): void
    {
        $team = ['id' => 'team', 'name' => 'Legal', 'visibility' => 'team', 'member_ids' => []];
        $cases = [
            [fn () => $this->client->teams()->list(), [$team], 'GET', 'accounts/account/teams', null, []],
            [fn () => $this->client->teams()->create('Legal'), $team, 'POST', 'accounts/account/teams',
                ['name' => 'Legal'], []],
            [fn () => $this->client->teams()->create('Legal', 'sender'), $team, 'POST', 'accounts/account/teams',
                ['name' => 'Legal', 'visibility' => 'sender'], []],
            [fn () => $this->client->teams()->update('team/1', ['visibility' => 'sender']), $team, 'PUT',
                'accounts/account/teams/team%2F1', ['visibility' => 'sender'], []],
            [fn () => $this->client->teams()->delete('team'), ['deleted' => true], 'DELETE',
                'accounts/account/teams/team', [], []],
            [fn () => $this->client->teams()->delete('team', ''), ['deleted' => true], 'DELETE',
                'accounts/account/teams/team', [], ['team_id' => '']],
            [fn () => $this->client->teams()->delete('team', 'other'), ['deleted' => true], 'DELETE',
                'accounts/account/teams/team', [], ['team_id' => 'other']],
            [fn () => $this->client->teams()->addMembers('team', [3 => 'user']), ['team' => $team, 'credentials' => []],
                'POST', 'accounts/account/teams/team/members', ['user_ids' => ['user']], []],
            [fn () => $this->client->teams()->removeMember('team', 'user/1'), $team, 'DELETE',
                'accounts/account/teams/team/members/user%2F1', [], []],
            [fn () => $this->client->teams()->moveContents('team', null), ['documents' => 2, 'envelopes' => 1],
                'PUT', 'accounts/account/teams/team/move', ['team_id' => null], []],
            [fn () => $this->client->teams()->moveContents('team', 'other'), ['documents' => 0, 'envelopes' => 0],
                'PUT', 'accounts/account/teams/team/move', ['team_id' => 'other'], []],
            [fn () => $this->client->documents()->moveToTeam('doc', 'team'), ['id' => 'doc', 'team_id' => 'team'],
                'PUT', 'documents/doc/team', ['team_id' => 'team'], []],
            [fn () => $this->client->documents()->moveToTeam('doc', null), ['id' => 'doc', 'team_id' => null],
                'PUT', 'documents/doc/team', ['team_id' => null], []],
            [fn () => $this->client->envelopes()->moveToTeam('env', 'team'), ['id' => 'env', 'team_id' => 'team'],
                'PUT', 'accounts/account/envelopes/env/team', ['team_id' => 'team'], []],
            [fn () => $this->client->templates()->moveToTeam('t/1', 'team'), ['team_id' => 'team'],
                'PUT', 'accounts/account/templates/t%2F1/team', ['team_id' => 'team'], []],
            [fn () => $this->client->templates()->moveToTeam('t/1', null), ['team_id' => null],
                'PUT', 'accounts/account/templates/t%2F1/team', ['team_id' => null], []],
        ];

        foreach ($cases as [$call, $data, $method, $uri, $body, $query]) {
            $this->http->queueJson(200, $data);
            self::assertSame($data, $call(), $uri);
            $last = $this->http->lastCall();
            self::assertSame($method, $last['method'], $uri);
            self::assertSame($uri, $last['uri']);
            self::assertSame($body, $last['body'] ?? null, $uri);
            self::assertSame($query, $last['query'], $uri);
        }
    }

    public function testUploadSendsTeamOnlyWhenGiven(): void
    {
        $temporary = (string) tempnam(sys_get_temp_dir(), 'team');
        $pdf = $temporary . '.pdf';
        rename($temporary, $pdf);
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\n%%EOF\n");
        try {
            $this->http->queueJson(200, ['id' => 'doc'])->queueJson(200, ['id' => 'doc']);
            $this->client->documents()->upload($pdf);
            self::assertSame([], $this->http->lastCall()['body']);
            $this->client->documents()->upload($pdf, 'team');
            self::assertSame(['team_id' => 'team'], $this->http->lastCall()['body']);
        } finally {
            unlink($pdf);
        }
    }

    public function testInvalidTeamInputMakesNoRequest(): void
    {
        $operations = [
            fn () => $this->client->teams()->create(' '),
            fn () => $this->client->teams()->update('team', []),
            fn () => $this->client->teams()->update('', ['name' => 'Legal']),
            fn () => $this->client->teams()->addMembers('team', []),
            fn () => $this->client->teams()->addMembers('team', ['']),
            fn () => $this->client->teams()->removeMember('team', ''),
            fn () => $this->client->teams()->moveContents('team', ''),
            fn () => $this->client->documents()->moveToTeam('doc', ' '),
            fn () => $this->client->envelopes()->moveToTeam('', null),
            fn () => $this->client->templates()->moveToTeam('template', ''),
        ];
        foreach ($operations as $index => $operation) {
            try {
                $operation();
                self::fail("Operation {$index} was accepted");
            } catch (ValidationException) {
                self::assertSame([], $this->http->calls);
            }
        }
    }

    public function testAccessorIsMemoizedAndRefusesPublicClients(): void
    {
        self::assertSame($this->client->teams(), $this->client->teams());
        $this->expectException(\RuntimeException::class);
        (new AssinafyClient(Configuration::forPublic(), $this->http))->teams()->list();
    }
}
