<?php

declare(strict_types=1);

namespace Instafind\Sdk\Exception;

/**
 * The operation is for the other kind of key (403 `wrong_key_environment`):
 * ensuring, listing, refreshing or deleting development indexes needs a
 * development key (`ifd_…`), and creating a production index or sending
 * orders needs a production key. Check {@see \Instafind\Sdk\Integration\KeyInfo::environment()}.
 *
 * A key never sees an index of the other environment: there the answer is
 * {@see IndexNotFoundException}.
 */
class WrongKeyEnvironmentException extends ApiException {}
