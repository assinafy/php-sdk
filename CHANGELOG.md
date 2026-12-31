# Changelog

All notable changes to the Assinafy PHP SDK are documented here.
Versions follow [Semantic Versioning](https://semver.org/).

## [3.7.1] - 2026-12-31

### Fixed

- Send `tags` and `editor_fields` in template estimates, and `external_references` in contract updates, as JSON arrays after filtering.

### Documentation

- Assignment items: `signer` is `null` once the contact is deleted, and `value` can be text, a number, a boolean, or a list or object for signatures and initials.
- Webhooks: sort `dispatches()` with `sort`, expect `response_body` to end at 2,000 bytes, and treat the event’s `origin.location` as personal data.
- Embedded signing: sessions need an owner or organizer and are limited to 30 per hour for each signer of an assignment.
- OAuth: an unverified application holds up to 25 active connections, one per user and workspace. The authorize and token endpoints share 50 requests per minute per IP.
- Template estimates accept the same signers and options as `createFromTemplate()`.
- Document tags take up to 1,000 names per request, and a field’s `regex` applies to `text`, `personName` and `companyName` values.

## [3.7.0] - 2026-12-29

### Added

- Repeat `create()` on accounts, signers, fields, tags and teams, and `documents()->upload()`, safely after a lost response by passing `idempotencyKey`. OAuth tokens also need `documents:read` (`teams:read` for teams).
- Set a workspace’s `primary_color` and `secondary_color` with `colors` on `accounts()->create()` and `update()`.
- Sort `signers()->list()` by `full_name` or `updated_at` with `sort`.
- Guides for hiding signers from each other with `hide_signers` and `hide_signer_count`, naming a placed field with `field_name` and `field_required`, and replacing links already sent with `cancel_previous_links`.

### Fixed

- Estimate a `collect` assignment without field entries, and estimate signing steps that are not contiguous.
- Accept Unix seconds as text in assignment expirations, and `''` or `'0'` in `resetExpiration()` to remove one.
- Correct the documented `uploadLogo()` return value, and the authentication accepted by `signerDocuments()->listAsWorkspace()` and `searchAsWorkspace()`.

## [3.6.0] - 2026-12-24

### Added

- Repeat `assignments()->create()` safely after a lost response by passing `idempotencyKey`.
- Require a stored signature image with `require_signature_image` on assignments, envelopes, scheduled sends and template documents, and include it in `documents()->estimateCostFromTemplate()`.
- Filter and page signer document searches with `filters` on `signerDocuments()->search()` and `searchAsWorkspace()`.
- Pass Unix seconds to `assignments()->resetExpiration()`.
- Configure the `SignerEmailFailed` email alert with `users()->updateNotificationPreferences()`.

### Fixed

- Keep the `/v1` path when an injected Guzzle client’s base URI has no trailing slash.
- Keep existing query parameters in a custom OAuth `authorization_endpoint`.
- Stop `signers()->findByEmail()` at the first page count, even if the workspace grows during the lookup.
- Ignore `Retry-After` values that are not seconds or an HTTP date.
- Verify webhook signatures on PHP builds without the ctype extension.

## [3.5.0] - 2026-12-22

### Added

- Read a participant’s role with `signerSession()->workflow()`, approve a document with `approve()` and transfer pending documents with `handoff()`.
- Preview invitation costs and replace a pending signer with `assignments()->previewReplacement()` and `replaceSigner()`.
- Subscribe to `document_approved`, `approval_rejected`, `signer_handoff` and `signer_replaced` using `WebhookResource` constants.

### Fixed

- Preserve filtered approver lists as JSON arrays in estimates, assignments and scheduled sends.

## [3.4.0] - 2026-12-18

### Added

- Manage the workspace retention period, protect individual documents and restore hidden documents through `retention()`.
- Configure the monthly Free plan email alerts `PlanLimitNear` and `PlanLimitReached` with `users()->updateNotificationPreferences()`.

## [3.3.0] - 2026-12-17

### Added

- Move templates between teams with `templates()->moveToTeam()`. Future documents inherit the template’s team.
- Set the workspace login policy with `accounts()->update(requireMfa: true)`.
- Confirm scrolling at signing time with `scrolledToEnd` on `sign()` and `signMultiple()`.
- Request tag usage counts with `expand` on workspace and document tag operations.

### Fixed

- Allow an existing contact to sign in two distinct capacities in the upload workflow and in a digital certificate step.
- Preserve choice lists as JSON arrays after filtering or reordering.
- Require Guzzle 7.19.1 or 8.8.1 and later in each supported branch to prevent unintended proxy selection.

## [3.2.0] - 2026-12-11

### Added

- Manage teams that decide who sees each document and envelope through `teams()`: list, create, update, delete, add or remove members, and move everything a team holds.
- File documents and envelopes under a team with `documents()->moveToTeam()`, `envelopes()->moveToTeam()` and the optional team argument of `documents()->upload()`.
- Read and save the workspace's identity (CPF or CNPJ, legal name, address and contact) with `accounts()->identity()` and `accounts()->updateIdentity()`.
- Let a signer choose the signing-page language with `signerSession()->setLanguage()`.
- Keep a document that already has an assignment with `documents()->delete($documentId, unassignedOnly: true)`.
- Webhook event constants for e-mail delivery and opening (`signature_request_delivered`, `signature_request_opened`) and the `teams:read` and `teams:write` OAuth scopes.

### Fixed

- Accept the documented `event` and `-event` activity orderings for documents and envelopes.
- Accept Unix-second, zero and empty expirations on assignment creation, and collect assignments that leave signers to their placed fields.
- Send `copy_receiver_ids` as a JSON list.
- Keep a query string written directly into a request path.
- Ignore `Retry-After` values that are neither seconds nor an HTTP date.
- Keep signer access codes and response headers out of exception traces.

## [3.1.0] - 2026-12-08

### Added

- Let a signer stop automatic request or envelope reminders through `signerSession()->stopReminders()`.

## [3.0.1] - 2026-12-02

### Added

- Read and download a signer's document, original PDF, thumbnail and page images with a signer access code.

### Fixed

- Keep workspace API keys and OAuth Bearer tokens out of signer-authenticated document and field-validation requests.
- Accept Brazilian local phone formats for signer create, update and upload workflows while retaining strict E.164 validation for international `+` inputs.
- Enforce the API's JSON media headers and reject injected HTTP clients whose destination and default authentication cannot be inspected.

### Changed

- Use PHP 8.6 in the maintained Docker development image while retaining PHP 8.2–8.6 library support.

## [3.0.0] - 2026-11-30

### Added

- Cancel a document out for signature and keep it, with its files and history, through `documents()->cancel()`.
- Read the API's machine-readable refusal code with `ApiException::getErrorCode()`.
- Webhook event constants for signing deadlines (`document_expiring`, `document_expired`), reminders (`signature_reminder_sent`) and WhatsApp delivery failures (`signature_request_delivery_failed`).
- Upload Word (`.doc`, `.docx`) and OpenDocument (`.odt`) files as documents and templates; the API converts them to PDF.
- `OAuthResource::SANDBOX_ISSUER`, used by default on sandbox clients.

### Fixed

- Return every workspace tag from `tags()->list()` rather than only the first page.
- Default the OAuth issuer and authorization endpoint to the sandbox authorization server on sandbox clients, matching the base URL host case-insensitively.
- Accept an empty event list when updating a webhook endpoint, and empty strings when clearing signer contact fields.
- Check tag name length after whitespace normalization, as the API does.
- Mask access codes in `/verify/` signer links in logs and exception messages.

### Changed

- `DocumentResource::STATUS_READY` is deprecated: `ready` is not a document status, and `document_ready` is sent once a document is `certificated`.

### Removed

- `auth()` and `AuthResource`: login, two-factor login, social login and its URL builders, password change and reset, and API-key creation, reading and revocation. Integrations authenticate with an API key created in the Assinafy app or with a marketplace OAuth access token.
- The `users()` two-factor methods `mfaMethods()`, `startTotpEnrollment()`, `confirmTotpEnrollment()`, `regenerateRecoveryCodes()` and `removeMfaMethod()`; users manage two-factor authentication in the Assinafy app.

## [2.10.0] - 2026-11-24

### Added

- Schedule assignment and envelope sends, list their states, cancel pending requests and send them immediately.
- Set signer capacity on assignment creation and read capacities and notification delivery history.
- Manage document observers and estimate envelope reminder costs.
- Support PHP 8.6 while retaining PHP 8.2 compatibility.

### Fixed

- Preserve signer capacity through estimates and the upload-and-sign workflow.
- Allow null to clear signer email, phone and government ID fields.
- Correct signer verification order, contact confirmation and collect-image requirements in integration examples.

### Changed

- Require Guzzle 7.17+ or 8.6+ for current transport fixes and PHP 8.6 compatibility.

## [2.9.2] - 2026-11-11

### Fixed

- Keep permission failures visible in envelope integration tests; skip only confirmed optional plan restrictions.
- Verify complete document membership and PDF contents in envelope artifact archives and bundles.

## [2.9.1] - 2026-11-11

### Fixed

- Select another assigned envelope document and expand envelope identity from signer sessions.
- Filter signer document searches by envelope with signer-code or workspace authentication.
- Request signed document thumbnails and page images with `artifact=certificated`.
- Navigate document activity pages and retain pagination metadata through `activitiesPage()` while preserving `activities()` array returns.
- Honor optional plan features in envelope integration tests and use returned notification prices.

## [2.9.0] - 2026-11-11

### Added

- Manage multi-document envelopes, including cost estimates, idempotent creation, activities, artifacts, reminders and cancellation.
- Create embedded signing sessions, manage allowed origins and preserve embedded signer settings.
- Read signing-page branding and request or download certified copies through dedicated signer links.
- Read workspace usage and signing features, manage workspace notification policy and personal push preferences.
- Send webhook test deliveries and rotate signing secrets with an optional 24-hour overlap.
- Bind template signers by email and name when an existing signer ID is unavailable.
- Expand related contract documents and envelope membership, and send idempotency keys when creating documents from templates.

### Fixed

- Redact embedded-session and certified-copy tokens from transport diagnostics and exception argument traces.

## [2.8.1] - 2026-11-02

### Changed

- Document CPF and CNPJ eligibility for ICP-Brasil digital-certificate signers.

### Fixed

- Accept documented assignment expirations without an explicit UTC offset and date-only expirations at 23:59 UTC.

## [2.8.0] - 2026-10-28

### Added

- Track document contracts with `contracts()->list()`, `get()`, `update()`, `related()`, `renew()` and `terminate()`.
- Add constants for contract lifecycle and amendment webhook events.
- Add the four contract lifecycle notification preference codes.
- Publish versioned ZIP and tar.gz packages with SHA-256 checksums on GitHub releases.

### Changed

- Require HTTPS when registering, creating, or changing webhook URLs while preserving existing HTTP URLs for lookup, deletion, and reactivation.
- Allow OAuth applications with `webhooks:write` to rotate endpoint signing secrets; secret reads still require an API key or user token.
- Allow `DigitalCertificate` in template requests; the API accepts templates without placed signer fields and rejects `collect` templates.

### Fixed

- Reject incomplete stored OAuth transactions that omit the original issuer or resource instead of deriving replacement values during callback validation or code exchange.
- Document the valid-CPF requirement for `DigitalCertificate` signers and the current document, assignment, webhook endpoint, dispatch, and delivery payloads.

## [2.7.1] - 2026-10-19

### Fixed

- Require `virtual` assignments for `DigitalCertificate` signers before cost estimation or assignment creation. Template certificate requests are rejected because templates with placed fields resolve to `collect`; validation failures expose the stable code `digital_certificate_requires_virtual_assignment`.

## [2.7.0] - 2026-10-16

### Fixed

- Compare OAuth callback issuers exactly, including trailing slashes, and preserve the configured issuer identifier in authorization transactions.
- Validate OAuth scope tokens against RFC 6749 syntax while accepting new server-defined scopes.
- Send webhook endpoint event updates as JSON arrays when PHP keys are sparse.
- Recognize `pending_identity_review` as prepared and fully signed while certification awaits review.

### Added

- `IdDocumentFaceMatchBasic` verification for assignments, templates, cost estimates and the upload workflow, with Email or WhatsApp notifications.
- Signer identity-verification status and explicit-consent capture sessions through `identityVerification()` and `startIdentityVerification()`.
- Workspace identity-review status, evidence downloads and approval/rejection through assignment resource methods.
- Exact-URL webhook lookup with `listEndpoints($url)` and deletion with `deleteEndpointByUrl($url)`.
- Constants for the five identity-verification and identity-review webhook events; biometric capture-link tokens are redacted from diagnostics.

## [2.6.2] - 2026-10-11

### Changed

- `signerDocuments()->list()` and `search()` require a signer access code again, as in 2.6.0; passing `null` is a type error instead of switching to the workspace credentials. Use the new `listAsWorkspace()` and `searchAsWorkspace()` to list or search a workspace signer's documents with the API key or Bearer token.

## [2.6.1] - 2026-10-11

### Added

- Read rate-limit information from `ApiException`: `isRateLimited()` detects `429 Too Many Requests`, `getRetryAfter()` returns the `Retry-After` wait in seconds, and `getRateLimit()` returns the `X-Rate-Limit-Limit`, `-Remaining` and `-Reset` values.
- List and search a signer's documents with the workspace API key or Bearer token by passing `null` as the access code to `signerDocuments()->list()` and `signerDocuments()->search()`; the signer must belong to the workspace.

## 2.6.0 - 2026-10-10

- Register a signer's `government_id` (CPF or CNPJ) directly at creation with the optional fourth argument of `signers()->create()`, so digital-certificate signers no longer need a separate update call.
- Remove an assignment's expiration by passing `null` to `assignments()->resetExpiration()`.
- Correct the digital-certificate pricing in the documentation: 0.5 credits per signer, on top of the notification cost.
- Correct request/response documentation across resources: the send-token schema (`recipient` plus `channel: email`), compact document and signer search results, webhook dispatch filters and OAuth scopes, webhook retry errors, MFA challenge error codes, and the token endpoint's `429` rate-limit response with `Retry-After`.
- Expand unit and integration coverage for validation branches, signer `government_id` round trips and expiration clearing.
- Set the SDK User-Agent version to `2.6.0`.

## 2.5.0 - 2026-10-07

- Manage multiple webhook endpoints (1, or up to 3 on paid plans) with `webhooks()->listEndpoints()`, `createEndpoint()`, `getEndpoint()`, `updateEndpoint()` and `deleteEndpoint()`.
- Read and rotate an endpoint's signing secret with `endpointSecret()` and `rotateEndpointSecret()`.
- Verify Standard Webhooks signatures on incoming deliveries with `webhookEvents()->verifySignature()`.
- Complete two-factor logins with `auth()->verifyMfa()`, and manage authenticator methods and recovery codes through `users()->mfaMethods()`, `startTotpEnrollment()`, `confirmTotpEnrollment()`, `regenerateRecoveryCodes()` and `removeMfaMethod()`.
- The webhook subscription methods continue to work and act on the account's oldest endpoint.
- Set the SDK User-Agent version to `2.5.0`.

## 2.4.4 - 2026-10-05

- Enforce TLS 1.2 or newer when Guzzle 7 uses PHP streams without ext-curl.
- Return a template that becomes ready during the final readiness poll and report its processing failure when that poll fails.
- Document sandbox OAuth availability, environment-specific authorization, and the scopes required for userinfo.
- Document API-key and OAuth document workflows, including the PAdES artifact for preserving ICP-Brasil signatures.
- Set the SDK User-Agent version to `2.4.4`.

## 2.4.3 - 2026-09-28

- Reject a `Configuration` that mixes the public placeholder with a real credential, so the reserved `__public__` value can never be transmitted as `X-Api-Key`.
- `waitUntilReady()` honors a document that reaches a ready or failed status during the final poll before the deadline, instead of reporting a timeout while holding that document.
- Status checks in `waitUntilReady()`, `isFullySigned()` and `getSigningProgress()` are case-insensitive, matching the documented status contract.
- `decline()` and `declineMultiple()` reject a decline reason over 2000 characters locally, the documented API limit.
- Document that marketplace OAuth is deployed to sandbox with issuer `https://auth-sandbox.assinafy.com.br`; the live discovery test validates the configured environment's own authorization server.
- Complete docblock `@throws` lists, request/response examples and OAuth discovery examples; remove dead code and redundant pagination validation.
- Set the SDK User-Agent version to `2.4.3`.

## 2.4.2 - 2026-09-25

- OAuth docs describe the current refresh-token lifetime: every refresh returns a new refresh token valid for a fresh 30 days, and a connection only expires after 30 days without a refresh.
- After an ambiguous token failure (timeout, reset) the docs say never to resend the same refresh token: re-read what you stored and ask the user to reconnect if it is unchanged.
- `documents()->verify()` documents `agreement_code`, which may be null or absent.
- The README refresh example saves the new refresh token and revokes the most recently stored one.

## 2.4.1 - 2026-09-25

- The SDK's own HTTPS client now requires TLS 1.2 or newer; TLS 1.0 and 1.1 connections are refused. Caller-supplied clients are unchanged.

## 2.4.0 - 2026-09-23

- `OAuthResource::SCOPE_WEBHOOKS_WRITE` requests permission to configure and deactivate a workspace webhook subscription.
- The SDK User-Agent reports version `2.4.0`.

## 2.3.0 - 2026-09-21

- Require at least one signer for **every** cost estimate, not just `virtual` ones. The published
  contract marks `signers` as required only for `virtual`, but the API prices per signer in both
  modes and answers a signer-less estimate with
  `400 "Pelo menos um signatários precisa ser informado."` A `collect` estimate built without
  signers could never be priced, so `estimateCost()` now raises `ValidationException` locally
  instead of letting the call fail upstream.
- Set the SDK User-Agent version to `2.3.0`.

## 2.2.0 - 2026-09-20

- Add `AssinafyClient::oauth()` and `OAuthResource`, covering the marketplace authorization-code
  flow end to end: PKCE material, the authorization URL, callback validation, token exchange,
  refresh, revocation, OpenID Connect userinfo, and both discovery documents.
- Mint a fresh PKCE verifier and `state` per connection attempt, and verify the callback's `state`
  and `iss` before an authorization code is used.
- Return OAuth and OpenID Connect bodies as flat JSON; token and revocation errors expose the RFC
  error code as the exception message and `error_description` in the response data.
- Document the verification and notification matrix, including ICP-Brasil A1 and A3 certificates
  under `DigitalCertificate`, with per-signer credit costs.
- Set the SDK User-Agent version to `2.2.0`.

## 2.1.4 - 2026-09-18

- Prevent transport exception chains from retaining Guzzle requests when PHP records exception arguments.
- Reject injected Guzzle clients with default HTTP authentication, keeping public and signer requests credential-scoped.
- Keep workspace credentials off OAuth token and revocation requests; redact authorization codes and PKCE verifiers.
- Expand request/response examples and the complete document workflow, including marketplace OAuth integration.
- Document current sandbox statistics, notification preferences, public document responses, and template prerequisites.
- Use `has_sufficient_credits` and the notification-cost breakdown in resend examples.
- Exclude local agent configuration, environment files, and installed dependencies from source archives and Docker build contexts.

## 2.1.3 - 2026-08-27

- Publish `assinafy/php-sdk` on Packagist for standard Composer installation.
- Set the SDK User-Agent version to `2.1.3`.

## 2.1.2 - 2026-08-27

- Expand public method documentation with request and response examples.
- Document template signing-role setup, webhook payloads, and environment-specific availability.
- Preserve exception types and messages for assignment expiration validation.

## 2.1.1 - 2026-08-21

- Enforce the versioned SDK User-Agent on every request.
- Validate injected Guzzle base URIs and reject default credential headers.
- Restrict transport paths to the configured API base URI.
- Reject malformed JSON envelopes and pagination headers.
- Validate PDF headers, end markers, readability, and the 25 MB upload limit.
- Redact credentials in diagnostic object dumps and transport logs.

## 2.1.0 - 2026-08-14

- Add authenticated-user notification preferences.
- Accept DigitalCertificate verification in assignment and template requests and estimates.
- Add the `pades` download artifact and digital-certificate statistics.
- Allow signer `government_id` updates and terms confirmation.
- Validate ordinary assignment notification coupling and sequential signing steps.

## 2.0.0 - 2026-08-06

- Require PHP 8.2 or later and support Guzzle 7 and 8 as runtime dependencies.
- Add account discovery, workspace management, branding, and account/user statistics.
- Add global Bearer authentication with `Configuration::forBearer()` and `AssinafyClient::forBearer()`.
- Add signer document search and template readiness polling.
- Add pagination metadata from `X-Pagination-*` response headers.
- Allow assignment estimates without signer IDs and include account context in assignment listing.
- Require explicit international phone prefixes and validate timeouts and HTTPS base URLs.
- Keep credentials off public and signer routes, disable redirects, and redact transport diagnostics.
- Replace `WebhookVerifier` with `WebhookEventParser` for unsigned webhook delivery payloads.
- Remove the `webhookSecret` constructor argument; legacy configuration-array keys remain ignored.
- Add PATCH support and nullable request bodies to the transport interface.
- Preserve template management, explicit empty notification lists, and public send-token request shapes.

## 1.4.1 - 2026-06-05

- Add template upload, update, deletion, and rendered-page download.
- Share PDF upload validation between document and template uploads.

## 1.4.0 - 2026-05-27

- Add workspace tags, field definitions, field validation, and field-type discovery.
- Add document tag list, append, replace, and detach methods.
- Add signer document listing, downloads, and bulk sign/decline operations.
- Add sequential signing steps and WhatsApp notification history.
- Add signer current-document, sign, and decline methods.
- Add webhook event discovery, delivery history, and retry.
- Use the dedicated webhook inactivation endpoint while preserving subscription settings.
- Add query parameters to transport DELETE requests.

## 1.3.0 - 2026-05-12

- Add public clients through `Configuration::forPublic()` and `AssinafyClient::forAuth()`.
- Add webhook activation/deactivation and optional initial activation state.
- Include the required `is_active` subscription field.
- Replace `webhooks()->delete()` with `deactivate()`.
- Validate the email channel for public document access-token delivery.
- Add query parameters to POST and PUT transport requests.

## 1.2.0 - 2026-05-11

- Add password/social authentication, API-key management, and password reset/change methods.
- Add signer identity, terms, verification, confirmation, and signature-image methods.
- Add document deletion, thumbnails, page downloads, activities, statuses, and public access methods.
- Add artifact, status, verification, and assignment-method constants.
- Send assignment signers as objects and pagination using `per-page`.
- Apply the 25 MB upload limit and poll the API's document lifecycle states.
- Resolve paths beneath `/v1/` and preserve multipart boundaries.
- Add raw-body uploads to the transport interface.
- Reuse signers by email in the upload-and-request-signatures workflow.
- Replace unsupported assignment cancellation/resend routes with supported lifecycle methods.
- Return native API identifiers through `id`.

## 1.1.1 - 2026-05-06

- Send signer phone numbers in `whatsapp_phone_number` and read the same response field.

## 1.1.0 - 2026-05-06

- Add template listing/detail, document creation from templates, and template cost estimation.
- Add public document verification, assignment cost estimates, resend, and expiration reset.
- Add signer update and deletion.

## 1.0.0 - 2024-12-22

- Introduce the framework-independent SDK with PSR-4 autoloading, PSR-3 logging, and an injectable transport.
- Provide document upload/download, signer management, assignment workflows, exceptions, and webhook helpers.
- Include Composer installation, examples, and a Docker development environment.
