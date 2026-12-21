<?php

namespace Ryra\Core\Hashing\Hasher;

class Argon2IdHasher extends ArgonHasher
{
    protected const string ALGORITHM = PASSWORD_ARGON2ID;
}
