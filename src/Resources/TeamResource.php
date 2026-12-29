<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Teams decide which workspace members see which documents and envelopes.
 *
 * A document or envelope filed under a team is seen by its members (or, for a `sender` team,
 * only by its sender) and by owners and its creator; one with no team is seen by the whole workspace. Members
 * get 404 for documents they cannot see, and lists leave them out. Only owners manage teams.
 * Plans without Teams answer 403 `PlanRestricted` to creating or changing a team, adding
 * members and filing under one; listing, removing members, deleting and moving out still work.
 * OAuth applications need `teams:read` to list and `teams:write` for every other method.
 *
 * File single items with {@see DocumentResource::moveToTeam()}, {@see TemplateResource::moveToTeam()} or
 * {@see EnvelopeResource::moveToTeam()}; new uploads accept a team through
 * {@see DocumentResource::upload()} and template documents through `team_id` in
 * {@see DocumentResource::createFromTemplate()} options.
 */
class TeamResource extends AbstractResource
{
    public const VISIBILITY_TEAM = 'team';
    public const VISIBILITY_SENDER = 'sender';

    /**
     * List the workspace's teams by name. `GET /accounts/{accountId}/teams`. No query or body.
     * Any member may call it; OAuth needs `teams:read`.
     *
     * Response (SDK return, unwrapped and unpaginated):
     * ```php
     * [
     *     [
     *         'id' => 'team-id',
     *         'name' => 'Legal',
     *         'visibility' => 'team',
     *         'member_ids' => ['user-id'],
     *         'created_at' => '2026-12-01T12:00:00Z',
     *         'updated_at' => '2026-12-01T12:00:00Z',
     *     ],
     * ]
     * ```
     *
     * @return array<int, array<string, mixed>> teams; [] when the workspace has none
     */
    public function list(): array
    {
        return $this->data($this->httpClient->get($this->accountPath('teams')));
    }

    /**
     * Create a team. `POST /accounts/{accountId}/teams`. Owners only; needs the Teams plan feature.
     *
     * Request body: `['name' => 'Legal', 'visibility' => 'team']`; `visibility` is sent only
     * when given and defaults to `team` on the server. `sender` shows each document only to its
     * sender (and owners).
     *
     * Response (SDK return): the team, as one entry of {@see self::list()}, with `member_ids` [].
     *
     * @param string $name at most 64 characters
     * @param string|null $visibility {@see self::VISIBILITY_TEAM} or {@see self::VISIBILITY_SENDER}
     * @param string|null $idempotencyKey `Idempotency-Key` header (a UUID, say), new for each team you mean to
     *     create. Repeating it after a lost response returns the team already created, whatever the body;
     *     404 if it was deleted since, 409 `IdempotencyKeyInUse` while the first request is still running.
     *     An OAuth token also needs `teams:read`, or its key is ignored.
     * @return array<string, mixed> the created team
     * @throws ValidationException when the name is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 for an invalid name or visibility;
     *     403 for a non-owner or `PlanRestricted`
     */
    public function create(
        string $name,
        ?string $visibility = null,
        ?string $idempotencyKey = null
    ): array {
        if (trim($name) === '') {
            throw new ValidationException('Team name cannot be empty');
        }

        $payload = ['name' => $name];
        if ($visibility !== null) {
            $payload['visibility'] = $visibility;
        }

        return $this->data($this->httpClient->post(
            $this->accountPath('teams'),
            $payload,
            $this->idempotencyHeaders($idempotencyKey)
        ));
    }

    /**
     * Rename a team or change its visibility. `PUT /accounts/{accountId}/teams/{teamId}`.
     * Owners only. Omitted fields stay unchanged.
     *
     * Request body: `['name' => 'Legal & Compliance', 'visibility' => 'sender']` (either key).
     * Response (SDK return): the updated team, as one entry of {@see self::list()}.
     *
     * @param array<string, mixed> $changes subset of `{ name, visibility }`
     * @return array<string, mixed> the updated team
     * @throws ValidationException when `$changes` is empty or the team ID is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 for an invalid value; 403 for a
     *     non-owner or `PlanRestricted`; 404 for an unknown team
     */
    public function update(string $teamId, array $changes): array
    {
        if ($changes === []) {
            throw new ValidationException('Provide at least one of name or visibility to update');
        }

        return $this->data($this->httpClient->put($this->teamPath($teamId), $changes));
    }

    /**
     * Delete a team. `DELETE /accounts/{accountId}/teams/{teamId}`. Owners only.
     *
     * Documents, envelopes or templates block deletion (409) unless `$moveTo` says where
     * they go: another team's ID, or `''` for no team (the whole workspace then sees them).
     * Moving into a team needs the Teams plan feature; moving to no team does not.
     *
     * Request query: none by default; `['team_id' => 'other-team-id']` or `['team_id' => '']`
     * when `$moveTo` is given. No body.
     *
     * Response (SDK return): `['deleted' => true]`
     *
     * @param string|null $moveTo destination team ID, `''` for no team, or null to refuse a non-empty team
     * @return array<string, mixed>
     * @throws ValidationException when the team ID is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when `$moveTo` names no team of the
     *     workspace or this team; 403 for a non-owner or `PlanRestricted`; 404 for an unknown
     *     team; 409 for a nonempty team without a destination, including documents hidden by retention
     */
    public function delete(string $teamId, ?string $moveTo = null): array
    {
        return $this->data($this->httpClient->delete(
            $this->teamPath($teamId),
            [],
            $moveTo === null ? [] : ['team_id' => $moveTo]
        ));
    }

    /**
     * Add workspace members to a team. `POST /accounts/{accountId}/teams/{teamId}/members`.
     * Owners only; needs the Teams plan feature.
     *
     * Request body: `['user_ids' => ['user-id']]` (member IDs as the team's `member_ids` give them).
     *
     * Response (SDK return): the team plus, for each added member, whether their API key in
     * this workspace and their integrations' OAuth grants see every team. OAuth applications
     * receive an empty `credentials` list.
     * ```php
     * [
     *     'team' => ['id' => 'team-id', 'name' => 'Legal', 'visibility' => 'team',
     *         'member_ids' => ['user-id'], 'created_at' => '2026-12-01T12:00:00Z',
     *         'updated_at' => '2026-12-01T12:05:00Z'],
     *     'credentials' => [
     *         ['user_id' => 'user-id', 'api_key' => false,
     *             'oauth_grants' => [['id' => 'grant-id', 'client' => 'Example App', 'workspace_wide' => false]]],
     *     ],
     * ]
     * ```
     *
     * @param array<int, mixed> $userIds workspace member IDs
     * @return array<string, mixed>
     * @throws ValidationException when the list is empty or holds a blank entry
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 for an ID that is not a workspace
     *     member; 403 for a non-owner or `PlanRestricted`; 404 for an unknown team
     */
    public function addMembers(string $teamId, array $userIds): array
    {
        $userIds = $this->stringList(
            $userIds,
            'Team member IDs must be non-empty strings',
            'At least one team member ID is required'
        );

        return $this->data($this->httpClient->post(
            $this->teamPath($teamId) . '/members',
            ['user_ids' => $userIds]
        ));
    }

    /**
     * Remove one member from a team.
     * `DELETE /accounts/{accountId}/teams/{teamId}/members/{userId}`. Owners only. No body.
     *
     * Response (SDK return): the updated team, as one entry of {@see self::list()}.
     *
     * @return array<string, mixed> the updated team
     * @throws ValidationException when an ID is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 403 for a non-owner; 404 for an unknown team
     */
    public function removeMember(string $teamId, string $userId): array
    {
        return $this->data($this->httpClient->delete(
            $this->teamPath($teamId) . '/members/' . $this->pathSegment($userId, 'user ID')
        ));
    }

    /**
     * Move every document, template and envelope a team holds. `PUT /accounts/{accountId}/teams/{teamId}/move`.
     * Owners only. Moving into a team needs the Teams plan feature; moving to no team does not.
     * Includes hidden documents awaiting erasure. Scheduled sends still go at their time.
     *
     * Request body: `['team_id' => 'other-team-id']`, or `['team_id' => null]` for no team.
     *
     * Response (SDK return): counts of what moved, `['documents' => 12, 'envelopes' => 2, 'templates' => 3]`.
     *
     * @param string|null $targetTeamId destination team ID, or null for no team
     * @return array<string, mixed>
     * @throws ValidationException when an ID is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the target names no team of the
     *     workspace or this team; 403 for a non-owner or `PlanRestricted`; 404 for an unknown team
     */
    public function moveContents(string $teamId, ?string $targetTeamId): array
    {
        return $this->data($this->httpClient->put(
            $this->teamPath($teamId) . '/move',
            $this->teamBody($targetTeamId)
        ));
    }

    private function teamPath(string $teamId): string
    {
        return $this->accountPath('teams/' . $this->pathSegment($teamId, 'team ID'));
    }
}
