<?php

declare(strict_types=1);

namespace App\Log;

/**
 * Copie journalisable d'une exception dont le message contenait un jeton de réinitialisation (ADR 0008, révision 3) :
 * classe d'origine, message masqué, code, fichier et ligne conservés ; exceptions précédentes masquées de même.
 * Seulement pour les journaux : l'exception d'origine continue d'être traitée normalement par Symfony.
 */
final class MaskedException extends \RuntimeException
{
    private function __construct(
        public readonly string $originalClass,
        string $message,
        int $code,
        string $file,
        int $line,
        ?\Throwable $previous,
    ) {
        parent::__construct($originalClass.': '.$message, $code, $previous);
        $this->file = $file;
        $this->line = $line;
    }

    public static function fromThrowable(\Throwable $e): self
    {
        $previous = $e->getPrevious();

        return new self(
            $e::class,
            ResetPasswordTokenProcessor::maskString($e->getMessage()),
            (int) $e->getCode(),
            $e->getFile(),
            $e->getLine(),
            null === $previous ? null : self::fromThrowable($previous),
        );
    }
}
