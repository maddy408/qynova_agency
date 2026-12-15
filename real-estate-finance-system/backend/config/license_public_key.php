<?php

declare(strict_types=1);

/**
 * The License Server's Ed25519 PUBLIC verification key (Part 9) - safe to
 * commit, safe to ship inside the installed application. The matching
 * PRIVATE signing key lives only on the license server
 * (license-server/backend/data/signing_key.hex, gitignored, never shipped)
 * and was used to produce this value via
 * license-server/backend/bin/generate_signing_keys.php.
 *
 * This value must stay in sync with whatever signing key the License
 * Server you point this app at is actually using - if you ever rotate
 * that server's signing key, every previously-activated install's cached
 * signature stops verifying until it re-activates AND this file is
 * updated to match the new public key.
 */
return '69e4e54adf99bb22d20ce3b99dfef19c6971439cf8d0be43d704eddc7efb1aa8';
