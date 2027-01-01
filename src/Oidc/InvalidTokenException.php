<?php

namespace Pixalink\SocialitePixalink\Oidc;

use RuntimeException;

/**
 * A token or discovery document failed a check. The message names the check
 * and never holds the token.
 */
class InvalidTokenException extends RuntimeException {}
