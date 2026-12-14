<?php

declare(strict_types=1);

namespace App\Message;

/**
 * Demande de réinitialisation de mot de passe, traitée hors requête (anti-énumération par le temps de réponse, ADR 0008).
 * Scalaires uniquement : l'email est déjà normalisé (minuscules, sans espaces), la langue bornée à `Locales::SUPPORTED`.
 */
final readonly class PasswordResetRequested
{
    public function __construct(
        public string $email,
        public string $locale,
    ) {
    }
}
