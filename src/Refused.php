<?php

namespace GlpiPlugin\Tecnicomovel;

use RuntimeException;

/**
 * Ação recusada por um motivo que o técnico pode resolver. A mensagem vai para a tela.
 */
final class Refused extends RuntimeException {}
