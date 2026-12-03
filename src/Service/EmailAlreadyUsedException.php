<?php

declare(strict_types=1);

namespace App\Service;

/** Un compte existe déjà avec cet email (contrainte d'unicité violée à l'écriture). */
final class EmailAlreadyUsedException extends \RuntimeException
{
}
