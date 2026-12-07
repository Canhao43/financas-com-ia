<?php

namespace App\Models;

use Laravel\Passkeys\Passkey as PasskeyDoPacote;

/**
 * A passkey do pacote, no banco central: ela é usada para entrar, antes de existir banco aberto.
 */
class Passkey extends PasskeyDoPacote
{
    protected $connection = 'central';
}
