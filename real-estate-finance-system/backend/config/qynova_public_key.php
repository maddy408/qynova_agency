<?php

declare(strict_types=1);

/**
 * The Qynova offline license generator's Ed25519 PUBLIC verification key
 * (see ../../qynova-license-generator/keys/public.key, and
 * ../../chit-fund/backend/app/Config/License.php for the sibling app that
 * uses the exact same tool and key). Safe to commit, safe to ship inside
 * the installed application - only the PRIVATE key (which never leaves
 * the generator tool, kept at qynova-license-generator/keys/private.key)
 * can produce a valid signature.
 *
 * This is a SEPARATE trust root from license_public_key.php (the License
 * Server's own signing key, used by the network-activation path in
 * LicenseClientService/LicenseGuardService). The two activation methods
 * are independent and both remain supported - see
 * LicenseFileImportService's class docblock for why.
 */
return 'e9ea43668bedaf73cfa7214744f9d4342f7c759ea2de4612a8f917a7eff60041';
