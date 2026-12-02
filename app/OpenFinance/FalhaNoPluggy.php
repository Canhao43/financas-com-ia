<?php

namespace App\OpenFinance;

use RuntimeException;

/**
 * A API do Pluggy não respondeu como devia. A mensagem diz o que fazer e vai direto para o terminal.
 */
class FalhaNoPluggy extends RuntimeException {}
