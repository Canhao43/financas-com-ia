<?php

namespace App\Assistente;

use RuntimeException;

/**
 * A API não respondeu. A mensagem já vem escrita para a pessoa ler (o que aconteceu e o que fazer).
 */
class FalhaDoModelo extends RuntimeException {}
