<?php

namespace App\Support\Ai;

use RuntimeException;

/** IA sem chave, fora do ar, recusou ou estourou limite: a conversa vai para o corretor. */
class AiUnavailableException extends RuntimeException {}
