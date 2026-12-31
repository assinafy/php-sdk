<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Field definitions resource — `/accounts/{account_id}/fields` plus the global
 * `/field-types` catalog.
 *
 * Field definitions describe the inputs (text, CPF, e-mail, date, …) that can be
 * placed on a document when building a `collect` assignment. The `validate` and
 * `validateMultiple` endpoints accept workspace credentials or a signer access code.
 * With `$signerAccessCode` the query carries only the signer code for authentication.
 * The API then applies the signer's rules (400 before the signer's
 * step, 410 once their access closed).
 *
 * @see https://api.assinafy.com.br/v1/docs
 */
class FieldResource extends AbstractResource
{
    /**
     * Create a field definition.
     * `POST /accounts/{account_id}/fields`
     *
     * Defines a reusable input for the workspace. The definition is what a `collect`
     * assignment places on a page — see {@see AssignmentResource::create()} `entries`.
     *
     * Typed fields (`cpf`, `cnpj`, `email`, `date`, …) validate their own format; add `regex`
     * only to narrow a `text` field further.
     *
     * Request body:
     * ```
     * [
     *   'type'        => 'text',            // required — a code from types()
     *   'name'        => 'Job title',       // required — the label the signer sees
     *   'regex'       => '^[A-Z].*$',       // checked for text, personName and companyName only
     *   'is_required' => true,              // optional, defaults to true
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'field_definition',
     *     'id' => 'field-id',
     *     'name' => 'Job title',
     *     'type' => 'text',
     *     'regex' => '^[A-Z].*$',
     *     'is_pre_defined' => false,
     *     'is_active' => true,
     *     'is_required' => true,
     *     'is_standard' => false,
     *     'is_read_only' => false,
     *     'is_visible' => true,
     * ]
     * ```
     *
     * @param string               $type    field type code (see {@see types()})
     * @param string               $name    label shown for the input
     * @param array<string, mixed> $options optional regex, is_required, is_active and, for choice,
     *     ['choices' => ['Monthly', 'Annual'], 'display' => 'radio'] (default menu)
     * @param string|null $idempotencyKey `Idempotency-Key` header (a UUID, say), new for each field you mean to
     *     create. Repeating it after a lost response returns the field already created, whatever the body;
     *     404 if it was deleted since, 409 `IdempotencyKeyInUse` while the first request is still running.
     *     An OAuth token also needs `documents:read`, or its key is ignored.
     * @return array<string, mixed> the created field definition
     *
     * @throws ValidationException when type or name is empty
     */
    public function create(
        string $type,
        string $name,
        array $options = [],
        ?string $idempotencyKey = null
    ): array {
        if (trim($type) === '') {
            throw new ValidationException('Field type is required', ['type' => $type]);
        }
        if (trim($name) === '') {
            throw new ValidationException('Field name is required', ['name' => $name]);
        }

        unset($options['type'], $options['name']);
        $payload = array_merge(['type' => $type, 'name' => $name], $options);

        $response = $this->httpClient->post(
            $this->accountPath('fields'),
            self::fieldPayload($payload),
            $this->idempotencyHeaders($idempotencyKey)
        );

        return $this->data($response);
    }

    /**
     * List field definitions.
     * `GET /accounts/{account_id}/fields`
     *
     * Defaults to the active, non-standard fields — the ones a person would pick from when
     * preparing a document. Not paginated; the whole set comes back at once.
     *
     * Set `$includeStandard` to also get the platform's `signature`, `initial` and
     * `signatureDate` fields, which every `collect` assignment needs but which are hidden
     * from the default listing.
     *
     * Request (query string): `include_inactive=true`, `include_standard=true` — each sent
     * only when its flag is set.
     *
     * Example query (no request body):
     * ```php
     * ['include_inactive' => 'true', 'include_standard' => 'true']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'resource' => 'field_definition',
     *         'id' => 'field-id',
     *         'name' => 'Example',
     *         'type' => 'text',
     *         'regex' => null,
     *         'is_pre_defined' => false,
     *         'is_active' => true,
     *         'is_required' => true,
     *         'is_standard' => false,
     *         'is_read_only' => false,
     *         'is_visible' => true,
     *     ],
     * ]
     * ```
     *
     * @param bool $includeInactive also return fields that have been deactivated
     * @param bool $includeStandard also return the platform's signature/initial fields
     * @return array<int, array<string, mixed>>
     */
    public function list(bool $includeInactive = false, bool $includeStandard = false): array
    {
        $params = [];
        if ($includeInactive) {
            $params['include_inactive'] = 'true';
        }
        if ($includeStandard) {
            $params['include_standard'] = 'true';
        }

        $response = $this->httpClient->get($this->accountPath('fields'), $params);

        return $this->data($response);
    }

    /**
     * Retrieve a single field definition.
     * `GET /accounts/{account_id}/fields/{field_id}`
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'field_definition',
     *     'id' => 'field-id',
     *     'name' => 'Example',
     *     'type' => 'text',
     *     'regex' => null,
     *     'is_pre_defined' => false,
     *     'is_active' => true,
     *     'is_required' => true,
     *     'is_standard' => false,
     *     'is_read_only' => false,
     *     'is_visible' => true,
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when `$fieldId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when the field does not exist
     */
    public function get(string $fieldId): array
    {
        $fieldId = $this->pathSegment($fieldId, 'field ID');
        $response = $this->httpClient->get($this->accountPath("fields/{$fieldId}"));

        return $this->data($response);
    }

    /**
     * Update a field definition.
     * `PUT /accounts/{account_id}/fields/{field_id}`
     *
     * Standard fields cannot change. Other predefined fields allow only is_active and is_required.
     * Placed fields cannot change into or out of choice or checkbox. Setting
     * `is_active => false` retires a field from the picker without breaking documents that
     * already use it; that is the graceful alternative to {@see self::delete()}.
     *
     * Request body (send only what changes):
     * ```
     * ['name' => 'Job title', 'regex' => null, 'is_active' => false]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'resource' => 'field_definition',
     *     'id' => 'field-id',
     *     'name' => 'Job title',
     *     'type' => 'text',
     *     'regex' => null,
     *     'is_pre_defined' => false,
     *     'is_active' => false,
     *     'is_required' => true,
     *     'is_standard' => false,
     *     'is_read_only' => false,
     *     'is_visible' => true,
     * ]
     * ```
     *
     * @param array<string, mixed> $data subset of name, type, regex, is_active, is_required, choices and display
     * @return array<string, mixed> the updated field definition
     * @throws ValidationException when `$data` is empty or `$fieldId` is empty
     */
    public function update(string $fieldId, array $data): array
    {
        if ($data === []) {
            throw new ValidationException('Provide at least one field property to update');
        }

        $fieldId = $this->pathSegment($fieldId, 'field ID');
        $response = $this->httpClient->put($this->accountPath("fields/{$fieldId}"), self::fieldPayload($data));

        return $this->data($response);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function fieldPayload(array $data): array
    {
        if (is_array($data['choices'] ?? null)) {
            $data['choices'] = array_values($data['choices']);
        }

        return $data;
    }

    /**
     * Delete a field definition. A field already used in a document cannot be deleted.
     * `DELETE /accounts/{account_id}/fields/{field_id}`
     *
     * Because a field in use is undeletable, prefer `is_active => false` via
     * {@see self::update()} for anything that has ever been placed on a document.
     *
     * Request: no body.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * []
     * ```
     *
     * @return array<array-key, mixed>
     * @throws ValidationException when `$fieldId` is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the field is in use
     */
    public function delete(string $fieldId): array
    {
        $fieldId = $this->pathSegment($fieldId, 'field ID');
        $response = $this->httpClient->delete($this->accountPath("fields/{$fieldId}"));

        return $this->data($response);
    }

    /**
     * Validate a single input value against a field definition.
     * `POST /accounts/{account_id}/fields/{field_id}/validate`
     *
     * Runs the field's own rules (type check plus any `regex`) server-side, so a form can
     * give the same verdict the API will give at signing time. Punctuation is ignored for
     * `cpf`/`cnpj`.
     *
     * A failed validation is **not** an error: the call answers 200 and reports the verdict
     * in `success`. Branch on `success`, not on the HTTP status.
     *
     * Request body:
     * ```
     * ['value' => '111.444.777-35']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'type' => 'text',
     *     'success' => true,
     *     'error_message' => '',
     * ]
     * ```
     * …and invalid:
     * ```
     * ['type' => 'cpf', 'success' => false, 'error_message' => 'CPF inválido.']
     * ```
     *
     * @param mixed       $value            the input to check
     * @param string|null $signerAccessCode optional signer access code; the API then applies
     *                                       the signer's rules
     * @return array<string, mixed> `{ type, success, error_message }`
     * @throws ValidationException when `$fieldId` is empty or the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when `value` is missing or the signer's
     *     step has not started; 403 when a membership, role or OAuth scope refuses it; 404 when
     *     the field is not in the workspace; 410 when the signer access code is closed
     */
    public function validate(
        string $fieldId,
        #[\SensitiveParameter] mixed $value,
        #[\SensitiveParameter] ?string $signerAccessCode = null
    ): array {
        $fieldId = $this->pathSegment($fieldId, 'field ID');
        $response = $this->httpClient->post(
            $this->accountPath("fields/{$fieldId}/validate"),
            ['value' => $value],
            [],
            $this->accessCodeQuery($signerAccessCode)
        );

        return $this->data($response);
    }

    /**
     * Validate several input values at once.
     * `POST /accounts/{account_id}/fields/validate-multiple`
     *
     * One round trip for a whole form. As with {@see self::validate()}, failures come back
     * as 200 with `success => false` — branch on the per-entry flag, not the HTTP status.
     *
     * The request body is a bare JSON **array**, not an object with a wrapper key. Results
     * come back in request order and each carries its `field_id`, so the same field may
     * appear more than once.
     *
     * Request body:
     * ```
     * [
     *   ['field_id' => 'field-id', 'value' => '111.444.777-35'],
     *   ['field_id' => 'field-id', 'value' => '123'],
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'field_id' => 'field-id',
     *         'type' => 'cpf',
     *         'success' => false,
     *         'error_message' => 'Invalid CPF.',
     *     ],
     * ]
     * ```
     *
     * @param array<int, array{field_id: string, value: mixed}> $values
     * @param string|null                                       $signerAccessCode optional signer
     *     access code; the API then applies the signer's rules
     * @return array<int, array<string, mixed>> one verdict per input, in request order
     * @throws ValidationException when the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when a `value` is missing or the signer's
     *     step has not started; 403 when a membership, role or OAuth scope refuses it; 404 when
     *     a field is not in the workspace; 410 when the signer access code is closed
     */
    public function validateMultiple(
        #[\SensitiveParameter] array $values,
        #[\SensitiveParameter] ?string $signerAccessCode = null
    ): array {
        $response = $this->httpClient->post(
            $this->accountPath('fields/validate-multiple'),
            array_values($values),
            [],
            $this->accessCodeQuery($signerAccessCode)
        );

        return $this->data($response);
    }

    /**
     * List the field types supported by the platform.
     * `GET /field-types` (not account-scoped).
     *
     * The vocabulary for the `type` argument of {@see self::create()}. `name` is a
     * Portuguese display label; `type` is the code to send.
     *
     * `cpf` expects 11 digits. `cnpj` accepts 14 characters, where positions 1–12 may
     * include letters A–Z under the CNPJ Alfanumérico rule and the two check digits stay
     * numeric. Punctuation is ignored during validation.
     *
     * Request: no parameters.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     [
     *         'type' => 'personName',
     *         'name' => 'Nome',
     *     ],
     *     [
     *         'type' => 'cpf',
     *         'name' => 'CPF',
     *     ],
     *     [
     *         'type' => 'phoneNumber',
     *         'name' => 'Número de Telefone',
     *     ],
     *     [
     *         'type' => 'postalCode',
     *         'name' => 'CEP',
     *     ],
     *     [
     *         'type' => 'email',
     *         'name' => 'E-mail',
     *     ],
     *     [
     *         'type' => 'cnpj',
     *         'name' => 'CNPJ',
     *     ],
     *     [
     *         'type' => 'companyName',
     *         'name' => 'Nome da empresa',
     *     ],
     *     [
     *         'type' => 'email',
     *         'name' => 'E-mail',
     *     ],
     *     [
     *         'type' => 'text',
     *         'name' => 'Texto',
     *     ],
     *     [
     *         'type' => 'number',
     *         'name' => 'Número',
     *     ],
     *     [
     *         'type' => 'date',
     *         'name' => 'Data',
     *     ],
     * ]
     * ```
     *
     * The live list repeats `email`; de-duplicate on `type` before rendering a picker.
     *
     * @return array<int, array{type: string, name: string}>
     */
    public function types(): array
    {
        $response = $this->httpClient->get('field-types');

        return $this->data($response);
    }
}
