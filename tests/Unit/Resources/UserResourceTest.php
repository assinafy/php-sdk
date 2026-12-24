<?php

declare(strict_types=1);

namespace Assinafy\SDK\Tests\Unit\Resources;

use Assinafy\SDK\Configuration;
use Assinafy\SDK\Exceptions\ValidationException;
use Assinafy\SDK\Resources\UserResource;
use Assinafy\SDK\Tests\Unit\Support\FakeHttpClient;
use PHPUnit\Framework\TestCase;

final class UserResourceTest extends TestCase
{
    private FakeHttpClient $http;
    private UserResource $users;

    protected function setUp(): void
    {
        $this->http = new FakeHttpClient();
        $this->users = new UserResource($this->http, new Configuration('key', 'account'));
    }

    public function testGetReturnsAuthenticatedUser(): void
    {
        $this->http->queueJson(200, ['id' => 'user-1', 'email' => 'user@example.com']);

        $user = $this->users->get();

        $this->assertSame('users/self', $this->http->lastCall()['uri']);
        $this->assertSame('user-1', $user['id']);
    }

    public function testGetNormalizesSandboxNestedUserShape(): void
    {
        $this->http->queueJson(200, [
            'user' => ['id' => 'user-1', 'email' => 'user@example.com'],
            'accounts' => [['id' => 'account-1']],
        ]);

        $user = $this->users->get();

        $this->assertSame('user-1', $user['id']);
        $this->assertArrayNotHasKey('accounts', $user);
    }

    public function testGetSupportsBearerOnPublicClient(): void
    {
        $users = new UserResource($this->http, Configuration::forPublic());
        $this->http->queueJson(200, ['id' => 'user-1']);

        $users->get('token');

        $this->assertSame(
            ['Authorization' => 'Bearer token'],
            $this->http->lastCall()['headers']
        );
    }

    public function testMonthlyAndDailyStatsQueries(): void
    {
        $this->http->queueJson(200, [['period' => '2026-08', 'documents_uploaded' => 1]]);
        $monthly = $this->users->stats();
        $this->assertSame(['granularity' => 'monthly'], $this->http->lastCall()['query']);
        $this->assertSame('2026-08', $monthly[0]['period']);

        $this->http->queueJson(200, []);
        $this->users->stats(UserResource::GRANULARITY_DAILY, '2026-08');
        $this->assertSame(
            ['granularity' => 'daily', 'month' => '2026-08'],
            $this->http->lastCall()['query']
        );
    }

    public function testDailyStatsRequireValidMonth(): void
    {
        $this->expectException(ValidationException::class);
        $this->users->stats(UserResource::GRANULARITY_DAILY, '2026-13');
    }

    public function testMonthlyStatsRejectMalformedOptionalMonth(): void
    {
        $this->expectException(ValidationException::class);
        $this->users->stats(UserResource::GRANULARITY_MONTHLY, 'abcde12junk');
    }

    public function testGetsAndUpdatesNotificationPreferences(): void
    {
        $this->assertContains('ContractRenewalNotice', UserResource::NOTIFICATION_PREFERENCE_CODES);
        $this->assertContains('ContractExpiring', UserResource::NOTIFICATION_PREFERENCE_CODES);
        $this->assertContains('ContractExpired', UserResource::NOTIFICATION_PREFERENCE_CODES);
        $this->assertContains('ContractRenewed', UserResource::NOTIFICATION_PREFERENCE_CODES);

        $all = array_fill_keys(UserResource::NOTIFICATION_PREFERENCE_CODES, true);
        $this->http->queueJson(200, $all);
        $this->assertSame($all, $this->users->notificationPreferences());
        $this->assertSame('users/self/notification-preferences', $this->http->lastCall()['uri']);

        $changes = ['SignerDeclined' => false, 'SignerEmailFailed' => false, 'PlanLimitNear' => false, 'PlanLimitReached' => true];
        $this->http->queueJson(200, [...$all, ...$changes]);
        $updated = $this->users->updateNotificationPreferences($changes);
        $call = $this->http->lastCall();
        $this->assertSame('PUT', $call['method']);
        $this->assertSame($changes, $call['body']);
        $this->assertSame([...$all, ...$changes], $updated);
    }

    public function testNotificationPreferenceUpdateRejectsInvalidPayloads(): void
    {
        foreach ([[], ['Unknown' => true], ['DocumentCompleted' => 1]] as $payload) {
            try {
                $this->users->updateNotificationPreferences($payload);
                $this->fail('Expected invalid notification preferences to be rejected');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testPushPreferencesAreIndependentAndPreserveFutureKeys(): void
    {
        $preferences = array_fill_keys(UserResource::PUSH_PREFERENCE_CODES, true);
        $this->http->queueJson(200, $preferences);
        $this->assertSame($preferences, $this->users->pushPreferences());
        $this->assertSame('users/self/push-preferences', $this->http->lastCall()['uri']);
        $this->http->queueJson(200, $preferences);
        $this->users->updatePushPreferences(['SignerViewed' => false, 'FutureAlert' => true], 'access-token');
        $this->assertSame(['SignerViewed' => false, 'FutureAlert' => true], $this->http->lastCall()['body']);
        $this->assertSame(['Authorization' => 'Bearer access-token'], $this->http->lastCall()['headers']);
    }

    public function testPushPreferencesValidateBeforeNetwork(): void
    {
        foreach ([[], ['SignerViewed' => 1], ['' => true], [true]] as $preferences) {
            try {
                $this->users->updatePushPreferences($preferences);
                $this->fail('Invalid preferences accepted');
            } catch (ValidationException) {
                $this->assertSame([], $this->http->calls);
            }
        }
    }
}
