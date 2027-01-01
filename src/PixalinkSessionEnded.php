<?php

namespace Pixalink\SocialitePixalink;

/**
 * Dispatched when EnsurePixalinkSession signs a person out, for the app's
 * own audit log. It holds no token and no email address.
 */
class PixalinkSessionEnded
{
    /** The session has no Pixalink sign-in record, such as a sign-in from before this check. */
    public const NO_RECORD = 'no_record';

    /** The sign-in is older than the maximum age. */
    public const TOO_OLD = 'too_old';

    /** Pixalink refused the token, or the account is deleted or a service account. */
    public const REFUSED = 'refused';

    /** Pixalink answered for another person or organisation, or the record belongs to another local user. */
    public const OTHER_ACCOUNT = 'other_account';

    /** Pixalink could not confirm the sign-in for longer than the grace time. */
    public const UNREACHABLE = 'unreachable';

    /** Pixalink sent a back-channel logout token for the person. */
    public const BACK_CHANNEL_LOGOUT = 'back_channel_logout';

    public function __construct(
        public readonly string $reason,
        public readonly string $guard,
        public readonly int|string|null $userId,
        public readonly ?string $pixalinkId,
        public readonly ?string $sid = null,
    ) {}
}
