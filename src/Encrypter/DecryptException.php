<?php

namespace Ryra\Core\Encrypter;

use RuntimeException;

/**
 * The payload was not made by this encrypter's keys, or has been changed since.
 */
class DecryptException extends RuntimeException
{
}
