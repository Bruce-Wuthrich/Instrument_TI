<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Forme canonique d'une adresse email (minuscules, sans espaces autour) : source unique de l'inscription,
 * de la modification du profil, de la réinitialisation du mot de passe et du back-office.
 */
final class EmailNormalizer
{
    public function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
