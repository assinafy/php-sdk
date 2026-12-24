<?php

declare(strict_types=1);

namespace Assinafy\SDK\Resources;

use Assinafy\SDK\Exceptions\ValidationException;

/**
 * Signer-facing session resource — endpoints consumed by the end-signer in the
 * browser, authenticated by a `signer-access-code` (not by the workspace API key).
 *
 * Covers:
 *   - GET  /signers/self
 *   - GET  /signers/workflow
 *   - POST /signers/approve
 *   - POST /signers/handoff
 *   - PUT  /signers/accept-terms
 *   - PUT  /signers/stop-reminders
 *   - PUT  /signers/language
 *   - POST /verify
 *   - PUT  /documents/{documentId}/signers/confirm-data
 *   - POST /signature
 *   - GET  /signature/{type}
 *   - GET  /sign                                       (current document/assignment view)
 *   - POST /documents/{documentId}/assignments/{id}    (sign — collect method)
 *   - PUT  /documents/{documentId}/assignments/{id}/reject (decline)
 *   - GET  /signers/identity-verification              (identity document check state)
 *   - POST /signers/identity-verification              (start the identity document check)
 *   - GET  /sign/theme
 *   - GET  /sign/logo
 *   - POST /sign/certified-copy
 *
 * The access code is required for every call.
 */
class SignerSessionResource extends AbstractResource
{
    public const TYPE_SIGNATURE = 'signature';
    public const TYPE_INITIAL = 'initial';

    /**
     * Get the signer's own profile.
     * `GET /signers/self?signer-access-code={code}`
     *
     * The signer's "who am I". The `has_signature` / `has_initial` flags tell you whether
     * they still need to draw one before signing — see {@see self::uploadSignature()}.
     * `verification_method` is this signature request's method (`Email`, `Whatsapp`,
     * `DigitalCertificate` or `IdDocumentFaceMatchBasic`). This call works before
     * verification, so the signing page can pick its first step.
     *
     * Request (query string): `signer-access-code`.
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'id' => 'signer-id',
     *     'full_name' => 'John Signer',
     *     'email' => 'person@example.com',
     *     'whatsapp_phone_number' => '+5548999990000',
     *     'government_id' => null,
     *     'has_accepted_terms' => false,
     *     'has_signature' => true,
     *     'has_initial' => false,
     *     'is_signature_reusable' => false,
     *     'verification_method' => 'Email',
     * ]
     * ```
     *
     * @return array<string, mixed>
     * @throws ValidationException when the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 when the access code is wrong
     */
    public function self(#[\SensitiveParameter] string $accessCode): array
    {
        $response = $this->httpClient->get('signers/self', $this->accessCodeQuery($accessCode));

        return $this->data($response);
    }

    /**
     * Accept terms of use.
     * `PUT /signers/accept-terms`
     *
     * Records acceptance on the signer, not per document; `has_accepted_terms` on
     * {@see self::self()} then reads true. {@see self::confirmData()} with
     * `has_accepted_terms: true` records it too. The API requires accepted terms before
     * viewing, signing or declining only for `DigitalCertificate` signers (`400`
     * `TermsNotAccepted`). Before this call, Email/WhatsApp signers must have verified their
     * code, identity-check signers must have passed the check, and `DigitalCertificate`
     * signers must have confirmed their data.
     *
     * Request: no body; the credential travels as the `signer-access-code` query parameter.
     *
     * Example response (SDK return):
     * ```php
     * [
     *     'full_name' => 'John Signer',
     *     'email' => 'person@example.com',
     *     'has_accepted_terms' => true,
     * ]
     * ```
     *
     * @return array<array-key, mixed>
     * @throws ValidationException when the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 while a verification or data
     *     confirmation step is pending; 401 when the access code is wrong; 410 once the
     *     signer's access closed
     */
    public function acceptTerms(#[\SensitiveParameter] string $accessCode): array
    {
        $response = $this->httpClient->put(
            'signers/accept-terms',
            null,
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Stop this signer's automatic reminders.
     * `PUT /signers/stop-reminders`
     *
     * For an envelope document, this stops automatic reminders for the whole envelope.
     * Manual reminders and the notice before the deadline are unchanged. The signer may
     * call this before verification, and repeating the call is safe.
     *
     * Example request:
     * ```php
     * $query = ['signer-access-code' => '<access-code>'];
     * $body = null;
     * ```
     *
     * Example API response and SDK return:
     * ```php
     * $response = ['data' => [], 'status' => 200, 'message' => ''];
     * $result = [];
     * ```
     *
     * @return array<array-key, mixed>
     * @throws ValidationException when the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 while a sequential step is pending;
     *     401 when the access code is wrong; 410 once the signer's access closed
     */
    public function stopReminders(#[\SensitiveParameter] string $accessCode): array
    {
        $response = $this->httpClient->put(
            'signers/stop-reminders',
            null,
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Save the language of the signer's signing page and messages.
     * `PUT /signers/language`
     *
     * The choice stays on the signer, so their later requests in the same workspace use it.
     * Callable before verification, so the signer can choose it on the first screen.
     * Supported values are `pt-BR` and `en`; regional variants are accepted and normalised
     * (`en-US` is saved as `en`).
     *
     * Example request:
     * ```php
     * $query = ['signer-access-code' => '<access-code>'];
     * $body = ['language' => 'en'];
     * ```
     *
     * Example SDK return (the unwrapped `data`):
     * ```php
     * ['language' => 'en']
     * ```
     *
     * @param string $language `pt-BR`, `en` or a regional variant of either
     * @return array<string, mixed> the saved language
     * @throws ValidationException when the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 for an unsupported language; 401 when
     *     the access code is wrong; 410 once the signer's access closed
     */
    public function setLanguage(#[\SensitiveParameter] string $accessCode, string $language): array
    {
        $response = $this->httpClient->put(
            'signers/language',
            ['language' => $language],
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Read the participant's role and eligible documents after verification.
     * GET /signers/workflow with query ['signer-access-code' => '<signer-access-code>'] only.
     * Response: ['role' => 'signer', 'handoff' => ['documents' => [
     * ['id' => 'document-id', 'name' => 'Terms.pdf']], 'channels' => ['Email'], 'credits' => 0]].
     * An approver receives ['role' => 'approver', 'handoff' => null].
     *
     * @param string $accessCode Open participant code
     * @return array<string, mixed> A null handoff means transfer is unavailable
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 for a revoked code, 410 for closed access
     */
    public function workflow(#[\SensitiveParameter] string $accessCode): array
    {
        return $this->data($this->httpClient->get('signers/workflow', $this->accessCodeQuery($accessCode)));
    }

    /**
     * Record a verified approver's decision without signing. Use decline() to reject.
     * POST /signers/approve with query ['signer-access-code' => '<signer-access-code>'].
     * Request: no body by default, or ['scrolled_to_end' => true]. Response: [].
     * The first signing step starts after the last required approval.
     *
     * @param string $accessCode Open approver code for a pending review
     * @param bool $scrolledToEnd True only after the approver reached the document's end
     * @return array<array-key, mixed> Empty on success
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 if scrolling is required, 409 if no longer pending
     */
    public function approve(#[\SensitiveParameter] string $accessCode, bool $scrolledToEnd = false): array
    {
        return $this->data($this->httpClient->post(
            'signers/approve',
            $scrolledToEnd ? ['scrolled_to_end' => true] : null,
            [],
            $this->accessCodeQuery($accessCode)
        ));
    }

    /**
     * Transfer a verified signer's pending documents once when workflow() allows it.
     * POST /signers/handoff with query ['signer-access-code' => '<signer-access-code>'].
     * Request: ['document_ids' => ['document-id'], 'reason' => 'New director',
     * 'full_name' => 'New Recipient', 'email' => 'new@example.com']. For Whatsapp use
     * 'whatsapp_phone_number' => '+5548999990000'. Response: []. Old pending links expire.
     *
     * @param string $accessCode Open signer code for the active step
     * @param array<int, string> $documentIds All handoff document IDs from workflow(), in order
     * @param string $fullName New recipient's full name
     * @param string $reason Plain text, 1 to 255 characters
     * @param string|null $email New email for the Email channel
     * @param string|null $whatsappPhoneNumber New phone for the Whatsapp channel
     * @return array<array-key, mixed> Empty on success
     * @throws ValidationException for invalid input or missing contact details
     * @throws \Assinafy\SDK\Exceptions\ApiException 403 if unavailable, 409 if the document list changed
     */
    public function handoff(
        #[\SensitiveParameter] string $accessCode,
        array $documentIds,
        #[\SensitiveParameter] string $fullName,
        #[\SensitiveParameter] string $reason,
        #[\SensitiveParameter] ?string $email = null,
        #[\SensitiveParameter] ?string $whatsappPhoneNumber = null
    ): array {
        $payload = $this->transferPayload($documentIds, $reason);
        if (trim($fullName) === '' || ($email === null && $whatsappPhoneNumber === null)) {
            throw new ValidationException('Handoff requires a full name and recipient contact details');
        }
        $payload['full_name'] = $fullName;
        if ($email !== null) {
            $this->assertEmail($email, 'Invalid email address');
            $payload['email'] = $email;
        }
        if ($whatsappPhoneNumber !== null) {
            if (trim($whatsappPhoneNumber) === '') {
                throw new ValidationException('WhatsApp phone number cannot be empty');
            }
            $payload['whatsapp_phone_number'] = $whatsappPhoneNumber;
        }

        return $this->data($this->httpClient->post('signers/handoff', $payload, [], $this->accessCodeQuery($accessCode)));
    }

    /**
     * Verify the one-time code sent to the signer's email/WhatsApp.
     * `POST /verify`
     *
     * Unlocks the signing flow. `$verificationCode` is the OTP from the notification;
     * `$accessCode` is the session credential delivered through the signer channel.
     * It is separate from both the verification code and the signing URL path token.
     *
     * Request — the code goes in the body under a **kebab-case** key, while the access code
     * travels as a query parameter:
     * ```
     * POST /verify?signer-access-code=<access code>
     * ['verification-code' => '482913']
     * ```
     *
     * Five wrong codes within 15 minutes of the first lock the request until those 15
     * minutes end; every attempt then returns `429`, the right code included.
     *
     * Example response (SDK return; the API sends an empty `data` list):
     * ```php
     * []
     * ```
     *
     * @return array<array-key, mixed>
     * @throws ValidationException when the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 on a wrong code; 410 once the signer's
     *     access closed; 429 while wrong codes lock the request
     */
    public function verifyCode(
        #[\SensitiveParameter] string $accessCode,
        #[\SensitiveParameter] string $verificationCode
    ): array {
        $response = $this->httpClient->post(
            'verify',
            ['verification-code' => $verificationCode],
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Confirm the signer's contact information and terms acceptance.
     * `PUT /documents/{documentId}/signers/confirm-data?signer-access-code={code}`
     *
     * The access code is a query credential; the body accepts email, whatsapp_phone_number
     * and has_accepted_terms. Set the name and government ID through the workspace signer
     * before assignment creation; this endpoint ignores those fields.
     * DigitalCertificate signers must send has_accepted_terms: true before currentDocument().
     *
     * Request:
     * ```
     * PUT /documents/{documentId}/signers/confirm-data?signer-access-code=<access code>
     * [
     *   'email'              => 'jane@example.com',
     *   'has_accepted_terms' => true,
     * ]
     * ```
     *
     * Example response (SDK return; the API sends an empty `data` list):
     * ```php
     * []
     * ```
     *
     * @param array<string, mixed> $data subset of { email, whatsapp_phone_number,
     *     has_accepted_terms }
     * @return array<string, mixed> an empty array on success
     * @throws ValidationException when the document ID or access code is blank
     */
    public function confirmData(
        string $documentId,
        #[\SensitiveParameter] string $accessCode,
        #[\SensitiveParameter] array $data
    ): array {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $response = $this->httpClient->put(
            "documents/{$documentId}/signers/confirm-data",
            $data,
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Upload a signature or initial image (PNG/JPEG bytes).
     * `POST /signature?type=signature|initial&signer-access-code={code}`
     *
     * The drawn or typed mark that gets stamped onto the document. Sent as a **raw image
     * body** with a `Content-Type` of `image/png` or `image/jpeg` — not multipart, and not
     * base64. Pass the bytes themselves:
     * ```php
     * $client->signerSession()->uploadSignature(
     *     $accessCode,
     *     SignerSessionResource::TYPE_SIGNATURE,
     *     file_get_contents('signature.png'),
     * );
     * ```
     *
     * `$reuse = true` stores the image for the signer's later documents, so they don't have
     * to redraw it; that is what `is_signature_reusable` on {@see self::self()} reports.
     *
     * Request (query string): `type=signature|initial`, `signer-access-code`, and `reuse`
     * when supplied. Body: the raw image bytes.
     *
     * Example response (SDK return; the API sends an empty `data` list):
     * ```php
     * []
     * ```
     *
     * @param string    $type      {@see self::TYPE_SIGNATURE} or {@see self::TYPE_INITIAL}
     * @param string    $imageBytes raw PNG/JPEG bytes
     * @param string    $mimeType  `image/png` or `image/jpeg`
     * @param bool|null $reuse     store the image for the signer's future documents
     * @return array<array-key, mixed>
     * @throws ValidationException on an unknown type, empty bytes, an unsupported mime type,
     *     or a blank access code
     */
    public function uploadSignature(
        #[\SensitiveParameter] string $accessCode,
        string $type,
        #[\SensitiveParameter] string $imageBytes,
        string $mimeType = 'image/png',
        ?bool $reuse = null
    ): array {
        $this->assertType($type);

        if ($imageBytes === '') {
            throw new ValidationException('Signature image cannot be empty');
        }

        if (!in_array($mimeType, ['image/png', 'image/jpeg'], true)) {
            throw new ValidationException("Unsupported image mime type '{$mimeType}'");
        }

        $query = array_merge(['type' => $type], $this->accessCodeQuery($accessCode));
        if ($reuse !== null) {
            $query['reuse'] = $reuse ? 'true' : 'false';
        }

        $response = $this->httpClient->postRaw(
            'signature',
            $imageBytes,
            $mimeType,
            $query
        );

        return $this->data($response);
    }

    /**
     * Download the signer's saved signature or initial image (raw PNG/JPEG bytes).
     * `GET /signature/{type}?signer-access-code={code}`
     *
     * Reads back what {@see self::uploadSignature()} stored — useful for showing a signer
     * their existing mark and offering to reuse it. Check `has_signature` / `has_initial` on
     * {@see self::self()} first to avoid a 404.
     *
     * Request (query string): `signer-access-code`. The type is a path segment.
     *
     * Response: raw image bytes — not the JSON envelope.
     *
     * Authentication: signer access code only, with no workspace credential.
     * Example query and result:
     * ```php
     * ['signer-access-code' => '<signer-access-code>']
     * // downloadSignature($accessCode, 'signature') returns the stored image bytes.
     * // Content-Type is image/png or image/jpeg; no request body is sent.
     * ```
     *
     * @param string $accessCode the current signer access code
     * @param string $type {@see self::TYPE_SIGNATURE} or {@see self::TYPE_INITIAL}
     * @return string raw PNG/JPEG bytes
     * @throws ValidationException on an unknown type or a blank access code
     * @throws \Assinafy\SDK\Exceptions\ApiException 404 when nothing has been stored
     */
    public function downloadSignature(#[\SensitiveParameter] string $accessCode, string $type): string
    {
        $this->assertType($type);

        $response = $this->httpClient->get(
            "signature/{$type}",
            $this->accessCodeQuery($accessCode)
        );

        return $response->getBody();
    }

    /**
     * Retrieve the document/assignment the signer currently has access to.
     * `GET /sign?signer-access-code={code}`
     *
     * The signer's view of what they have been asked to sign. Requires the access code and
     * a completed {@see self::verifyCode()}. The response mirrors the document shape, plus
     * the signer's `current_signer` and the assignment `items` they must complete — those
     * `items[].id` values are the `itemId`s {@see self::sign()} expects. The assignment carries
     * only this signer's items and omits the other signers, `signing_urls`, the copy receivers
     * and the signing `summary`. `current_signer.completed` says whether this signer has signed;
     * `certified_copy` says whether {@see self::sendCertifiedCopy()} is available. Marks the
     * document as viewed.
     *
     * Request: no body; query ['signer-access-code' => '<code>', 'has_accepted_terms' => true,
     * 'document_id' => 'second-document-id', 'expand' => 'envelope']; all but the code are optional.
     * With an envelope code, document_id selects another member assigned to this signer and carries
     * email/WhatsApp verification there once. Other codes ignore document_id. Workspace credentials
     * are not sent. expand=envelope adds ['id' => 'envelope-id', 'name' => 'Agreement'] to the response
     * below, or null outside an envelope. A closed code returns only `id`, `name`, `status`,
     * `current_signer`, `certified_copy` and `is_signer_access_closed: true`; only envelope expansion remains available.
     * An open code with expand=require_scroll_to_end adds a boolean require_scroll_to_end.
     *
     * DigitalCertificate signers must first call {@see self::confirmData()} with
     * `has_accepted_terms: true` before opening the document — the query flag here alone
     * is too late, and the API answers 400 while that gate is unmet. A 409 `DocumentNotReady`
     * means the document is still being prepared (retry with backoff); a 409 `DocumentClosed`
     * means it was declined, cancelled, expired or failed (do not retry).
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * [
     *     'id' => 'document-id',
     *     'account_id' => 'account-id',
     *     'template_id' => null,
     *     'name' => 'agreement.pdf',
     *     'status' => 'pending_signature',
     *     'artifacts' => [
     *         'original' => 'https://sandbox.assinafy.com.br/v1/documents/document-id/download/original',
     *         'thumbnail' => 'https://sandbox.assinafy.com.br/v1/documents/document-id/thumbnail',
     *     ],
     *     'is_closed' => false,
     *     'signing_url' => 'https://app-sandbox.assinafy.com.br/sign/document-id',
     *     'verification_code' => null,
     *     'verification_url' => null,
     *     'decline_reason' => null,
     *     'declined_by' => null,
     *     'tags' => [],
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'updated_at' => '2026-09-01T12:00:00Z',
     *     'pages' => [
     *         [
     *             'id' => 'page-id',
     *             'number' => 1,
     *             'height' => 1651,
     *             'width' => 1275,
     *             'download_url' => 'https://sandbox.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
     *         ],
     *     ],
     *     'current_signer' => [
     *         'id' => 'signer-id',
     *         'full_name' => 'Example Signer',
     *         'email' => 'person@example.com',
     *         'whatsapp_phone_number' => null,
     *         'government_id' => null,
     *         'has_accepted_terms' => false,
     *         'verification_method' => 'Email',
     *         'notification_methods' => ['Email'],
     *         'completed' => false,
     *     ],
     *     'is_signer_access_closed' => false,
     *     'certified_copy' => [
     *         'available' => false,
     *         'notification_method' => 'Email',
     *         'resends_left' => null,
     *     ],
     *     'assignment' => [
     *         'id' => 'assignment-id',
     *         'document_id' => 'document-id',
     *         'created_at' => '2026-09-01T12:00:00Z',
     *         'sender_email' => 'person@example.com',
     *         'method' => 'collect',
     *         'expires_at' => null,
     *         'message' => null,
     *         'items' => [
     *             [
     *                 'id' => 'assignment-item-id',
     *                 'page' => [
     *                     'id' => 'page-id',
     *                     'number' => 1,
     *                     'height' => 1651,
     *                     'width' => 1275,
     *                     'download_url' => 'https://sandbox.assinafy.com.br/v1/documents/document-id/pages/page-id/download',
     *                 ],
     *                 'signer' => [
     *                     'id' => 'signer-id',
     *                     'full_name' => 'Example Signer',
     *                     'email' => 'person@example.com',
     *                     'whatsapp_phone_number' => null,
     *                     'government_id' => null,
     *                     'has_accepted_terms' => false,
     *                 ],
     *                 'field' => [
     *                     'id' => 'field-id',
     *                     'name' => 'Assinatura',
     *                     'type' => 'signature',
     *                     'regex' => null,
     *                     'is_pre_defined' => true,
     *                     'is_active' => true,
     *                     'is_required' => true,
     *                     'is_standard' => true,
     *                     'is_read_only' => false,
     *                     'is_visible' => true,
     *                 ],
     *                 'display_settings' => [
     *                     'top' => 10,
     *                     'left' => 10,
     *                     'width' => 240,
     *                     'height' => 60,
     *                     'fontSize' => 18,
     *                 ],
     *                 'value' => null,
     *                 'completed' => false,
     *             ],
     *         ],
     *     ],
     * ]
     * ```
     *
     * @param bool|null $hasAcceptedTerms sent as a query flag when supplied; it does not
     *     satisfy the DigitalCertificate confirm-data gate — see above
     * @param string|null $documentId another envelope member assigned to this signer
     * @param string|null $expand Comma-separated envelope and/or require_scroll_to_end (open codes only)
     * @return array<string, mixed>
     * @throws ValidationException when the access code or supplied document ID is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when the confirm-data gate is unmet or
     *     the code or identity check is not done; 401 when the access code is wrong; 409 while
     *     the document is being prepared or once it closed
     */
    public function currentDocument(
        #[\SensitiveParameter] string $accessCode,
        ?bool $hasAcceptedTerms = null,
        ?string $documentId = null,
        ?string $expand = null
    ): array {
        $query = $this->accessCodeQuery($accessCode);
        if ($hasAcceptedTerms !== null) {
            $query['has_accepted_terms'] = $hasAcceptedTerms ? 'true' : 'false';
        }
        if ($documentId !== null) {
            if (trim($documentId) === '') {
                throw new ValidationException('Document ID cannot be empty');
            }
            $query['document_id'] = $documentId;
        }
        if ($expand !== null) {
            $query['expand'] = $expand;
        }

        $response = $this->httpClient->get('sign', $query);

        return $this->data($response);
    }

    /**
     * Sign a document with input fields (collect method).
     * `POST /documents/{documentId}/assignments/{assignmentId}?signer-access-code={code}`
     *
     * Collect signing requires saved signature and initial images, even without an initial field.
     * Omitted optional/read-only values are filled by the server. Values for signature, initial
     * and signatureDate items come from the saved images/date, not the supplied value.
     * Still send a nonempty value for required items; the API validates it before rendering.
     * For virtual assignments
     * the signer must first call {@see confirmData()}. Take the three IDs from the
     * `assignment.items` array on {@see self::currentDocument()}.
     *
     * The request body is a bare JSON **array**, not an object with a wrapper key — the SDK
     * re-indexes `$fields` so a filtered PHP array still encodes as a JSON list.
     *
     * Request:
     * ```
     * POST /documents/{documentId}/assignments/{assignmentId}?signer-access-code=<access code>
     * [
     *   [
     *     'itemId'  => 'assignment-item-id',
     *     'fieldId' => 'field-id',
     *     'pageId'  => 'page-id',
     *     'value'   => '111.444.777-35',
     *   ],
     * ]
     * ```
     *
     * Example response (SDK return; optional fields depend on state). The assignment as the
     * signer's document list shows it: no `signing_urls`, only this signer's `items`, and the
     * other parties' `email`, `whatsapp_phone_number` and `government_id` null, with empty
     * `notification_history`:
     * ```php
     * [
     *     'resource' => 'assignment',
     *     'id' => 'assignment-id',
     *     'document_id' => 'document-id',
     *     'created_at' => '2026-09-01T12:00:00Z',
     *     'sender_email' => 'person@example.com',
     *     'method' => 'collect',
     *     'expires_at' => null,
     *     'message' => null,
     *     'signers' => [
     *         [
     *             'id' => 'signer-id', 'full_name' => 'Example Signer',
     *             'email' => 'signer@example.com', 'whatsapp_phone_number' => null,
     *             'government_id' => null, 'has_accepted_terms' => true, 'completed' => true,
     *             'notification_history' => [], 'verification_method' => 'Email',
     *             'notification_methods' => ['Email'], 'step' => 1, 'notified' => true,
     *             'identity_verification_status' => null,
     *         ],
     *         [
     *             'id' => 'other-signer-id', 'full_name' => 'Other Signer',
     *             'email' => null, 'whatsapp_phone_number' => null, 'government_id' => null,
     *             'has_accepted_terms' => false, 'completed' => false,
     *             'notification_history' => [], 'verification_method' => 'Email',
     *             'notification_methods' => ['Email'], 'step' => 1, 'notified' => true,
     *             'identity_verification_status' => null,
     *         ],
     *     ],
     *     'copy_receivers' => [],
     *     'items' => [
     *         // this signer's items, shaped as in currentDocument(), now with 'completed' => true
     *     ],
     *     'summary' => [
     *         'signer_count' => 2,
     *         'completed_count' => 1,
     *         'signers' => [
     *             ['id' => 'signer-id', 'full_name' => 'Example Signer',
     *              'email' => 'signer@example.com', 'whatsapp_phone_number' => null,
     *              'government_id' => null, 'has_accepted_terms' => true, 'completed' => true],
     *             ['id' => 'other-signer-id', 'full_name' => 'Other Signer', 'email' => null,
     *              'whatsapp_phone_number' => null, 'government_id' => null,
     *              'has_accepted_terms' => false, 'completed' => false],
     *         ],
     *     ],
     * ]
     * ```
     *
     * Signing again after this signer has signed changes nothing and returns the current
     * assignment. When this signer is the last one outstanding, the document moves to
     * `certificating` (or `pending_identity_review` while an identity check awaits the
     * workspace's review) and then becomes `certificated`.
     *
     * A checkbox takes a boolean, a choice takes the exact label and a number also accepts JSON numbers.
     * Pass scrolledToEnd only after the signer reaches the end. This adds scrolled_to_end=true to the
     * query. Omitting it on a document requiring it returns 400 ScrollToEndRequired.
     *
     * A collect assignment, or one sent with require_signature_image, needs the signer's image from
     * uploadSignature() first; otherwise the API answers 400 SignatureMissing or InitialsMissing.
     * getErrorCode() names the step a refused signer still has to complete.
     *
     * @param bool $scrolledToEnd Whether the signing page observed the signer reach the end
     * @param array<int, array{itemId: string, fieldId: string, pageId: string, value?: string|int|float|bool|null}> $fields
     *     empty for a virtual assignment, which carries no collect fields
     * @return array<array-key, mixed>
     * @throws ValidationException when an identifier or the access code is blank
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when an item is missing or invalid
     */
    public function sign(
        string $documentId,
        string $assignmentId,
        #[\SensitiveParameter] string $accessCode,
        #[\SensitiveParameter] array $fields,
        bool $scrolledToEnd = false
    ): array {
        $documentId = $this->pathSegment($documentId, 'document ID');
        $assignmentId = $this->pathSegment($assignmentId, 'assignment ID');

        $response = $this->httpClient->post(
            "documents/{$documentId}/assignments/{$assignmentId}",
            array_values($fields),
            [],
            $this->accessCodeQuery($accessCode, $scrolledToEnd)
        );

        return $this->data($response);
    }

    /**
     * Decline (reject) an assignment as a signer.
     * `PUT /documents/{documentId}/assignments/{assignmentId}/reject?signer-access-code={code}`
     *
     * Terminal for the whole document, not just this signer: the status becomes
     * `rejected_by_signer` and the remaining signers are never asked. The reason is
     * mandatory and is surfaced on the document as `decline_reason`.
     *
     * Request:
     * ```
     * PUT /documents/{documentId}/assignments/{assignmentId}/reject?signer-access-code=<access code>
     * ['decline_reason' => 'The payment terms are wrong']
     * ```
     *
     * Example response (SDK return; optional fields depend on state):
     * ```php
     * []
     * ```
     *
     * @param string $reason why the signer refuses; required, non-empty, and at most 2000
     *     characters (the API answers 400 beyond that)
     * @return array<array-key, mixed>
     * @throws ValidationException when no reason is provided, the reason exceeds 2000
     *     characters, or an identifier is blank
     */
    public function decline(
        string $documentId,
        string $assignmentId,
        #[\SensitiveParameter] string $accessCode,
        #[\SensitiveParameter] string $reason
    ): array {
        $this->assertDeclineReason($reason);

        $documentId = $this->pathSegment($documentId, 'document ID');
        $assignmentId = $this->pathSegment($assignmentId, 'assignment ID');

        $response = $this->httpClient->put(
            "documents/{$documentId}/assignments/{$assignmentId}/reject",
            ['decline_reason' => $reason],
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * Read the current signer's identity-document verification state.
     * `GET /signers/identity-verification`
     *
     * Authentication: signer access code only. Query: ['signer-access-code' => '<access-code>'];
     * no body. Requires an IdDocumentFaceMatchBasic assignment. can_start is true before a
     * session exists or after it expires. Pending, InReview, Approved, Declined and Abandoned
     * sessions cannot be restarted here. InReview signers may continue signing while review
     * holds certification. The API synchronizes pending provider decisions on this read.
     * Example SDK response:
     * ```php
     * [
     *     'can_start' => false, 'status' => 'Pending',
     *     'url' => 'https://verify.assinafy.com.br/c/session-id#t=<capture-token>',
     *     'expires_at' => '2026-10-16T13:00:00Z', 'completed_at' => null,
     * ]
     * ```
     * Open the capture URL unchanged, including its fragment. It is a bearer credential;
     * keep it out of logs and browser storage. It is null outside Pending.
     *
     * @param string $accessCode the current signer access code
     * @return array<string, mixed> the unwrapped can_start/status/url/expires_at/completed_at object
     * @throws ValidationException when the access code is empty
     * @throws \Assinafy\SDK\Exceptions\ApiException 401 on invalid signer credentials
     */
    public function identityVerification(#[\SensitiveParameter] string $accessCode): array
    {
        $response = $this->httpClient->get('signers/identity-verification', $this->accessCodeQuery($accessCode));

        return $this->data($response);
    }

    /**
     * Record explicit biometric-processing consent and open a hosted provider session.
     * `POST /signers/identity-verification`
     *
     * Authentication: signer access code only, as ['signer-access-code' => '<access-code>'].
     * Request body: ['consent' => true]. The caller must obtain the signer's consent first.
     * Allowed before a session exists or after it Expires; other existing states return 400.
     * A resend preserves a live session. A restart has no extra charge; billing is once per
     * signer at assignment creation. Declined/Abandoned require a new document and assignment.
     * Example SDK response:
     * ```php
     * [
     *     'id' => 'verification-id',
     *     'url' => 'https://verify.assinafy.com.br/c/session-id#t=<capture-token>',
     *     'expires_at' => '2026-10-16T13:00:00Z',
     * ]
     * ```
     * Redirect to the exact returned URL, including #t=. Never log or store this bearer link
     * in browser storage. expires_at can be null; review/processing may outlive link expiry.
     *
     * @param string $accessCode the current signer access code
     * @param bool $consent explicit consent to biometric processing; must be true
     * @return array<string, mixed> the unwrapped id/url/expires_at object
     * @throws ValidationException on an empty access code or missing consent
     * @throws \Assinafy\SDK\Exceptions\ApiException 400 when a non-expired session exists; 401 on invalid credentials
     */
    public function startIdentityVerification(#[\SensitiveParameter] string $accessCode, bool $consent): array
    {
        if (!$consent) {
            throw new ValidationException('Explicit consent to biometric processing is required');
        }
        $response = $this->httpClient->post(
            'signers/identity-verification',
            ['consent' => true],
            [],
            $this->accessCodeQuery($accessCode)
        );

        return $this->data($response);
    }

    /**
     * GET /sign/theme. Signer access code only; available before verification and after deletion.
     * Request query: ['signer-access-code' => '<access-code>']; no body.
     * Response: ['account_name' => 'Example workspace', 'primary_color' => '123456',
     * 'secondary_color' => 'ffffff', 'logo' => null]. Colors omit the # prefix.
     * @param string $accessCode signer access code; a pending sequential step returns 400
     * @return array<string, mixed> workspace brand; logo URLs require signer-access-code
     */
    public function theme(#[\SensitiveParameter] string $accessCode): array
    {
        return $this->data($this->httpClient->get('sign/theme', $this->accessCodeQuery($accessCode)));
    }

    /**
     * GET /sign/logo. Signer access code only; available before verification and after deletion.
     * Request query: ['signer-access-code' => '<access-code>']; no body.
     * Response: image/* bytes. 404 if no logo; 400 while the signer's step is pending.
     * @param string $accessCode signer access code
     * @return string logo image bytes
     */
    public function logo(#[\SensitiveParameter] string $accessCode): string
    {
        return $this->httpClient->get('sign/logo', $this->accessCodeQuery($accessCode))->getBody();
    }

    /**
     * POST /sign/certified-copy. Signer access code only, including a closed code after signing.
     * The document must be certified. Query: ['signer-access-code' => '<access-code>'];
     * optional body: ['document_id' => 'document-id'] selects another document of the envelope.
     * Response: ['available' => true, 'notification_method' => 'Email', 'resends_left' => null,
     * 'sent_to' => 's***@example.com']. Sends only to the original signing contact, on its channel.
     * Email: once per 2 minutes, 10 times per 24 hours. Whatsapp: once per request. Links last 30 minutes.
     * @param string $accessCode signer access code
     * @param string|null $documentId another envelope document signed by this signer
     * @return array<string, mixed> delivery result; 409 when unavailable, 429 when limited
     */
    public function sendCertifiedCopy(#[\SensitiveParameter] string $accessCode, ?string $documentId = null): array
    {
        if ($documentId !== null && trim($documentId) === '') {
            throw new ValidationException('Document ID cannot be empty');
        }
        return $this->data($this->httpClient->post(
            'sign/certified-copy',
            $documentId === null ? null : ['document_id' => $documentId],
            [],
            $this->accessCodeQuery($accessCode)
        ));
    }

    private function assertType(string $type): void
    {
        if (!in_array($type, [self::TYPE_SIGNATURE, self::TYPE_INITIAL], true)) {
            throw new ValidationException("Invalid signature type '{$type}'", [
                'allowed' => [self::TYPE_SIGNATURE, self::TYPE_INITIAL],
            ]);
        }
    }
}
