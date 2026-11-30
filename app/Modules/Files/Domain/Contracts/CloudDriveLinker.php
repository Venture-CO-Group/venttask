<?php

declare(strict_types=1);

namespace App\Modules\Files\Domain\Contracts;

use App\Modules\Files\Domain\CloudDrive\CloudDriveAccess;
use App\Modules\Files\Domain\CloudDrive\CloudDriveGrant;
use App\Modules\Files\Domain\CloudDrive\CloudDriveItem;
use App\Modules\Files\Domain\CloudDriveRefused;
use App\Modules\Platform\Domain\Secret;

/**
 * M6.8 G1 (spec 23.8): a cloud drive the member links files and folders from — Google Drive now,
 * OneDrive / Dropbox later behind the same contract. The member's own account (OAuth 2.0 authorization
 * code with PKCE, a minimal scope: for Google only drive.file — the app sees only what the member picks).
 * Content is never downloaded or proxied: the linker answers what an item is and where it opens.
 *
 * The Null driver (default, GOOGLE_DRIVE_LIVE=false) is unavailable: no connect, no picker, no new link —
 * links already made stay plain links. HUMAN-QUEUE H38 lists what the owner creates at Google.
 */
interface CloudDriveLinker
{
    /** 'google' (stored on the connection and the link). */
    public function provider(): string;

    /** Live and fully configured (client, secret, picker key, project number). */
    public function available(): bool;

    /**
     * What the browser needs to open the picker: never the client secret.
     *
     * @return array{client_id: string, api_key: string, app_id: string}
     */
    public function pickerConfig(): array;

    /** Where to send the member to grant access: the state and the PKCE S256 challenge are ours. */
    public function authorizationUrl(string $state, string $codeChallenge, ?string $loginHint): string;

    /**
     * Trades the authorization code (with the PKCE verifier) for a refresh token and the account it belongs to.
     *
     * @throws CloudDriveRefused
     */
    public function exchange(string $code, Secret $verifier): CloudDriveGrant;

    /**
     * A short-lived access token from the refresh token (for the picker and for describing a picked item).
     *
     * @throws CloudDriveRefused
     */
    public function accessToken(Secret $refreshToken): CloudDriveAccess;

    /**
     * What the drive says about an item the member picked (null: not visible to this token).
     *
     * @throws CloudDriveRefused
     */
    public function item(CloudDriveAccess $access, string $id): ?CloudDriveItem;

    /** Revokes the grant at the provider (best effort: a failure is logged by id, never thrown). */
    public function revoke(Secret $token): void;
}
